import json
from collections import defaultdict
from datetime import datetime
from decimal import Decimal

from . import db, ledger
from .access import Access, Scope, event_places
from .ledger import Allocation, Key, Leg, Line, Obligation, Portion, Posting
from .wire import Error, applied_time

MOVEMENTS = {
    "POST /receipts": "receipt",
    "POST /issues": "issue",
    "POST /transfers": "transfer",
    "POST /loans": "checkout",
    "POST /settlements": "settle",
    "POST /damage": "damage",
    "POST /repairs": "repair",
    "POST /custody-recoveries": "custody_recovery",
    "POST /events/{E}/corrections": "correction",
}
ACTIONS = {
    "receipt": "receipt",
    "transfer": "transfer",
    "checkout": "lend",
    "settle": "settle",
    "damage": "damage",
    "repair": "repair",
    "custody_recovery": "recover_custody",
    "opening": "commission",
}
ISSUE_ACTIONS = {"distribution": "issue", "dispose": "dispose", "loss": "adjust"}
REPLACEMENTS = {"receipt", "issue", "transfer", "checkout", "settle", "damage", "repair"}


def references(body: dict, scope: Scope) -> tuple[set[str], set[str]]:
    """Collect immutable identities declared in a normalized inventory body."""
    lots: set[str] = set()
    units: set[str] = set()
    for item in [
        body,
        *body.get("lines", []),
        *body.get("observations", []),
        *body.get("targets", []),
        *body.get("adjustments", []),
    ]:
        for row in [item, item.get("key", {}), *item.get("allocations", [])]:
            scope.places.update(row[k] for k in ("from", "to", "placeId") if row.get(k))
            if row.get("itemId"):
                scope.items.add(row["itemId"])
            if row.get("lotId"):
                lots.add(row["lotId"])
            if row.get("unitId"):
                units.add(row["unitId"])
    return lots, units


def trace_visibility(access: Access, scope: Scope, lots: set[str], units: set[str]) -> None:
    for table, keys in (("lot", lots), ("tracked_unit", units)):
        found = db.rows(f"SELECT id, item_id FROM {table} WHERE id = ANY(%s::uuid[])", (sorted(keys),))
        if len(found) != len(keys):
            raise Error("NOT_FOUND")
        scope.items.update(r["item_id"] for r in found)
    access.check_scope(scope)


def damage_source_ids(body: dict) -> set[int]:
    rows = [*body.get("observations", []), *body.get("adjustments", [])]
    rows.extend(allocation for line in body.get("lines", []) for allocation in line.get("allocations", []))
    return {int(source["deltaId"]) for row in rows for source in row.get("damageFrom", [])}


def damage_scope(scope: Scope, sources: set[int]) -> None:
    if not sources:
        return
    positions = db.rows(
        "SELECT h.place_id,h.item_id FROM stock_delta d JOIN holding h ON h.id = d.holding_id "
        "WHERE d.id = ANY(%s::bigint[])",
        (sorted(sources),),
    )
    if len(positions) != len(sources):
        raise Error("NOT_FOUND")
    scope.places.update(row["place_id"] for row in positions)
    scope.items.update(row["item_id"] for row in positions)


def inherit_event(scope: Scope, event: str | int) -> None:
    ledger.event_row(event)
    scope.places.update(event_places(event))
    scope.items.update(
        row["item_id"] for row in db.rows("SELECT item_id FROM event_line WHERE event_id = %s", (event,))
    )


def physical_recovery_origin(source: db.Row, unit: str) -> str | None:
    if source["kind"] == "reverse":
        return db.value(
            "SELECT origin_id FROM custody_recovery WHERE event_id = %s AND tracked_unit_id = %s",
            (source["original_id"], unit),
        )
    if source["kind"] == "issue":
        return db.value(
            "SELECT h.place_id FROM stock_delta d JOIN event_line l USING(event_id,line_no) "
            "JOIN holding h ON h.id = d.holding_id WHERE d.event_id = %s AND l.purpose = 'loss' "
            "AND h.tracked_unit_id = %s AND d.qty = -1",
            (source["id"], unit),
        )
    return None


def scope_for(access: Access, kind: str, target: dict, body: dict) -> Scope:
    scope = Scope()
    lots, units = references(body, scope)
    damage_scope(scope, damage_source_ids(body))
    scope.uploads.update(row["uploadId"] for row in body.get("evidence", []))
    if body.get("donorId") and not db.value("SELECT id FROM donor WHERE id = %s", (body["donorId"],)):
        raise Error("NOT_FOUND")
    members = {line["memberId"] for line in body.get("lines", []) if "memberId" in line}
    if body.get("memberId"):
        members.add(body["memberId"])
    if members and db.value(
        "SELECT count(*) FROM member WHERE id = ANY(%s::uuid[])", (sorted(members),)
    ) != len(members):
        raise Error("NOT_FOUND")
    for loan_id in existing_loans(kind, body, target):
        loan = ledger.loan_row(loan_id)
        scope.places.add(loan["source_place_id"])
        scope.items.add(loan["item_id"])
    if kind == "correction":
        inherit_event(scope, target["E"])
    if kind == "custody_recovery":
        access.visible_unit(body["unitId"])
        units.discard(body["unitId"])
        source = ledger.event_row(body["sourceEventId"])
        access.visible_places(event_places(source["id"]))
        origin = physical_recovery_origin(source, body["unitId"])
        if origin is not None:
            scope.places.add(origin)
    if body.get("replacesCorrectionId"):
        correction = ledger.event_row(body["replacesCorrectionId"])
        inherit_event(scope, correction["id"])
        if correction["original_id"]:
            inherit_event(scope, correction["original_id"])
    access.visible_places(scope.places)
    trace_visibility(access, scope, lots, units)
    return scope


def existing_loans(kind: str, body: dict, target: dict) -> set[str]:
    if kind == "settle":
        return {line["loanAllocationId"] for line in body["lines"]}
    if kind == "custody_recovery" and body["loanAllocationId"]:
        return {body["loanAllocationId"]}
    if kind == "correction":
        return {
            row["loan_allocation_id"]
            for row in db.rows(
                "SELECT loan_allocation_id FROM loan_delta WHERE event_id = %s", (target["E"],)
            )
        }
    return set()


def master_guards(
    body: dict, scope: Scope, keys: set[Key] | None = None, original: int | None = None
) -> None:
    discovered = Scope()
    lots, units = references(body, discovered)
    if original is not None:
        for row in db.rows("SELECT lot_id,tracked_unit_id FROM allocation WHERE event_id = %s", (original,)):
            if row["lot_id"]:
                lots.add(row["lot_id"])
            if row["tracked_unit_id"]:
                units.add(row["tracked_unit_id"])
    if keys:
        lots.update(key.lot for key in keys if key.lot)
        units.update(key.unit for key in keys if key.unit)
    entry_units = {row["entryUnit"] for row in body.get("lines", []) if "entryUnit" in row}
    members = {line["memberId"] for line in body.get("lines", []) if "memberId" in line}
    if body.get("memberId"):
        members.add(body["memberId"])
    items = scope.items
    if body.get("sourceEventId"):
        recovered_item = db.value("SELECT item_id FROM tracked_unit WHERE id = %s", (body["unitId"],))
        if recovered_item is not None:
            items = items | {recovered_item}
    for name, keys_to_lock in (
        ("unit", entry_units),
        ("item", items),
        ("lot", lots),
        ("tracked_unit", units),
        ("member", members),
        ("donor", {body["donorId"]} if body.get("donorId") else set()),
    ):
        for key in sorted(keys_to_lock):
            db.advisory(name, key, shared=name != "tracked_unit")


def lock_dependencies(kind: str, target: dict, body: dict) -> None:
    events = {int(body[key]) for key in ("sourceEventId", "replacesCorrectionId") if body.get(key)}
    if kind == "correction":
        events.add(int(target["E"]))
    for event in sorted(events):
        db.advisory("event", str(event))
    loans = existing_loans(kind, body, target)
    if kind == "checkout":
        for loan in sorted({loan for row in body["lines"] for loan in row["loanAllocationIds"]}):
            db.advisory("loan", loan)
    db.run(
        "SELECT id FROM loan_allocation WHERE id = ANY(%s::uuid[]) ORDER BY id FOR UPDATE", (sorted(loans),)
    )


def _iso_order(row: db.Row) -> tuple:
    return row["effective_at"], row["id"]


def _normal_lines(kind: str, body: dict, post: Posting, damage_fields: dict[str, dict[int, str]]) -> None:
    converted = []
    for index, raw in enumerate(body["lines"]):
        path = f"/lines/{index}"
        item = ledger.master_item(raw["itemId"])
        entered = Decimal(raw["qty"])
        if raw["entryUnit"] == item["base_unit"]:
            factor, entry_scale = Decimal(1), item["quantity_scale"]
        else:
            conversion = db.one(
                "SELECT c.factor, u.quantity_scale FROM conversion c JOIN unit u ON u.code = c.entry_unit "
                "WHERE c.item_id = %s AND c.entry_unit = %s",
                (item["id"], raw["entryUnit"]),
            )
            if conversion is None:
                raise Error("UNREPRESENTABLE_QTY", path + "/entryUnit")
            factor, entry_scale = conversion["factor"], conversion["quantity_scale"]
        ledger.qty_valid(entered, entry_scale, path + "/qty", positive=True)
        base = entered * factor
        ledger.qty_valid(base, item["quantity_scale"], path + "/qty", positive=True)
        converted.append((raw, path, item, entered, factor, base))

    for _, path, item, *_ in converted:
        if item["retired"]:
            raise Error("DEPENDENCY", path + "/itemId")

    expiry_errors = []
    ids: set[str] = set()
    for raw, path, item, entered, factor, base in converted:
        purpose = body["purpose"] if kind == "issue" else kind
        line = Line(
            item["id"],
            raw["entryUnit"],
            entered,
            factor,
            base,
            purpose,
            [],
            path,
            raw.get("confirmExpired", False),
        )
        if kind == "checkout" and len(raw["loanAllocationIds"]) != len(raw["allocations"]):
            raise Error("ALLOCATION_MISMATCH", path + "/loanAllocationIds")
        if purpose == "distribution" and raw["condition"] != "fit":
            raise Error("ALLOCATION_MISMATCH", path + "/condition")
        covered = set()
        for offset, source in enumerate(raw["allocations"]):
            field = f"{path}/allocations/{offset}"
            qty = Decimal(source["qty"])
            ledger.qty_valid(qty, item["quantity_scale"], field + "/qty", positive=True)
            lot, unit = source["lotId"], source["unitId"]
            key = (lot, unit)
            if key in covered:
                raise Error("ALLOCATION_MISMATCH", field)
            covered.add(key)
            latest = ledger.trace(item, lot, unit, qty, field)
            allocation = Allocation(qty, lot, latest["revision"] if latest else None, unit, field)
            condition = raw.get("condition", "damaged" if kind == "repair" else "fit")
            received = {"repair": "fit", "damage": "damaged"}.get(kind, condition)
            damage = ledger.portions(source["damageFrom"], damage_fields.get(field))
            damaged_withdrawal = qty if "from" in raw and condition == "damaged" else ledger.ZERO
            ledger.validate_damage_allocation(damage, damaged_withdrawal, field)
            if "from" in raw:
                allocation.legs.append(Leg(Key(raw["from"], item["id"], condition, lot, unit), -qty, damage))
            if "to" in raw:
                allocation.legs.append(Leg(Key(raw["to"], item["id"], received, lot, unit), qty))
            if kind == "checkout":
                loan_id = raw["loanAllocationIds"][offset]
                if loan_id in ids or db.value("SELECT id FROM loan_allocation WHERE id = %s", (loan_id,)):
                    raise Error("IDENTITY_CONFLICT", path + f"/loanAllocationIds/{offset}")
                ids.add(loan_id)
                allocation.loan = Obligation(loan_id, qty, "checkout", raw["from"], create=True)
            if latest and ledger.expiry(latest, ledger.site_date(post.effective)) == "expired":
                if kind == "receipt":
                    post.expired.add(lot)
                if purpose == "distribution" and not line.expiry_confirmed:
                    expiry_errors.append(path + "/confirmExpired")
            line.allocations.append(allocation)
        if sum(a.qty for a in line.allocations) != base:
            raise Error("ALLOCATION_MISMATCH", path + "/allocations")
        post.lines.append(line)
    if expiry_errors:
        raise Error("EXPIRED_CONFIRMATION_REQUIRED", expiry_errors[0])


def _settlement_lines(body: dict, post: Posting) -> None:
    pending = []
    for index, raw in enumerate(body["lines"]):
        path = f"/lines/{index}"
        loan = ledger.loan_row(raw["loanAllocationId"])
        item = ledger.master_item(loan["item_id"])
        qty = Decimal(raw["qty"])
        ledger.qty_valid(qty, item["quantity_scale"], path + "/qty", positive=True)
        if (raw["memberId"], raw["lotId"], raw["unitId"]) != (
            loan["member_id"],
            loan["lot_id"],
            loan["tracked_unit_id"],
        ):
            raise Error("DEPENDENCY", path)
        lost = raw["outcome"] == "lost"
        if lost != (raw["to"] is None):
            raise Error("ALLOCATION_MISMATCH", path + "/to")
        lot = ledger.trace(item, raw["lotId"], raw["unitId"], qty, path)
        allocation = Allocation(qty, raw["lotId"], lot["revision"] if lot else None, raw["unitId"], path)
        allocation.loan = Obligation(loan["id"], -qty, raw["outcome"], loan["source_place_id"])
        if not lost:
            key = Key(
                raw["to"],
                item["id"],
                "fit" if raw["outcome"] == "returned" else "damaged",
                raw["lotId"],
                raw["unitId"],
            )
            allocation.legs.append(Leg(key, qty))
        post.lines.append(
            Line(item["id"], item["base_unit"], qty, Decimal(1), qty, raw["outcome"], [allocation], path)
        )
        pending.append((path, loan, qty))
    seen: dict[str, Decimal] = defaultdict(Decimal)
    for path, loan, qty in pending:
        if post.effective < loan["effective_at"]:
            raise Error("LOAN_CHRONOLOGY", path)
        seen[loan["id"]] += qty
        if seen[loan["id"]] > loan["remaining"]:
            raise Error("LOAN_REMAINDER", path)


def _reverse(post: Posting, original: db.Row) -> None:
    loan_deltas = db.rows(
        "SELECT d.*, a.source_place_id FROM loan_delta d JOIN loan_allocation a ON a.id = d.loan_allocation_id "
        "WHERE d.event_id = %s ORDER BY d.line_no,d.allocation_no",
        (original["id"],),
    )
    loans = {(r["line_no"], r["allocation_no"]): r for r in loan_deltas}
    for loan in loan_deltas:
        state = ledger.loan_row(loan["loan_allocation_id"])
        new = state["remaining"] - loan["qty"]
        if not 0 <= new <= state["lent"]:
            raise Error("DEPENDENCY")
    for line in db.rows("SELECT * FROM event_line WHERE event_id = %s ORDER BY line_no", (original["id"],)):
        number = line["line_no"]
        current = Line(
            line["item_id"],
            line["entry_unit"],
            line["entered_qty"],
            line["factor"],
            line["base_qty"],
            line["purpose"],
            [],
            "",
            line["expiry_confirmed"],
        )
        for row in db.rows(
            "SELECT * FROM allocation WHERE event_id = %s AND line_no = %s ORDER BY allocation_no",
            (original["id"], number),
        ):
            n = row["allocation_no"]
            allocation = Allocation(
                row["qty"], row["lot_id"], row["lot_revision"], row["tracked_unit_id"], ""
            )
            if original_loan := loans.get((number, n)):
                allocation.loan = Obligation(
                    original_loan["loan_allocation_id"],
                    -original_loan["qty"],
                    "reverse",
                    original_loan["source_place_id"],
                )
            for effect in db.rows(
                "SELECT d.*, h.place_id, h.item_id,h.lot_id,h.tracked_unit_id,h.condition FROM stock_delta d "
                "JOIN holding h ON h.id = d.holding_id WHERE d.event_id = %s AND d.line_no = %s "
                "AND d.allocation_no = %s ORDER BY d.id",
                (original["id"], number, n),
            ):
                key = Key.row(effect)
                damage = []
                if key.condition == "damaged":
                    if effect["qty"] > 0:
                        damage.append(Portion(effect["id"], effect["qty"]))
                    else:
                        damage.extend(
                            Portion(use["arrival_id"], -use["qty"], effect["id"])
                            for use in db.rows(
                                "SELECT arrival_id,qty FROM damage_use WHERE effect_id = %s ORDER BY arrival_id",
                                (effect["id"],),
                            )
                        )
                allocation.legs.append(Leg(key, -effect["qty"], damage))
            current.allocations.append(allocation)
        post.lines.append(current)
    post.expired.update(json.loads(original["context_text"]).get("expiredLotIds", []))


def _recovery(body: dict, post: Posting) -> None:
    source = ledger.event_row(body["sourceEventId"])
    unit = body["unitId"]
    latest = db.one(
        "SELECT e.id FROM event e WHERE EXISTS (SELECT 1 FROM allocation a "
        "WHERE a.event_id = e.id AND a.tracked_unit_id = %s) "
        "ORDER BY e.effective_at DESC,e.id DESC LIMIT 1",
        (unit,),
    )
    if (
        latest is None
        or latest["id"] != source["id"]
        or post.effective < source["effective_at"]
        or db.value("SELECT id FROM holding WHERE tracked_unit_id = %s AND qty > 0", (unit,))
    ):
        raise Error("DEPENDENCY")

    origin = None
    loan_id = body["loanAllocationId"]
    loan = ledger.loan_row(loan_id) if loan_id else None
    original = source
    if source["kind"] == "reverse":
        recovered = db.one("SELECT * FROM custody_recovery WHERE event_id = %s", (source["original_id"],))
        if recovered is None or recovered["tracked_unit_id"] != unit:
            raise Error("DEPENDENCY")
        original = ledger.event_row(recovered["source_event_id"])
        if original["kind"] == "reverse":
            # Follow each prior recovery inverse back to the underlying checkout or loss.
            while original["kind"] == "reverse":
                prior = db.one(
                    "SELECT source_event_id FROM custody_recovery WHERE event_id = %s",
                    (original["original_id"],),
                )
                if prior is None:
                    raise Error("DEPENDENCY")
                original = ledger.event_row(prior["source_event_id"])
    on_loan = body["fromState"] == "on_loan"
    if loan:
        origin = loan["source_place_id"]
        matches = loan["tracked_unit_id"] == unit
        if on_loan:
            matches = matches and loan["checkout_id"] == original["id"] and loan["remaining"] == 1
        else:
            matches = (
                matches
                and loan["remaining"] == 0
                and db.value(
                    "SELECT EXISTS (SELECT 1 FROM loan_delta WHERE event_id = %s AND loan_allocation_id = %s AND outcome = 'lost')",
                    (original["id"], loan_id),
                )
            )
        if not matches:
            raise Error("DEPENDENCY")
    elif not on_loan and original["kind"] == "issue":
        origin = physical_recovery_origin(original, unit)
    if origin is None or post.places != {origin, body["to"]}:
        raise Error("DEPENDENCY")
    item = db.value("SELECT item_id FROM tracked_unit WHERE id = %s", (unit,))
    key = Key(body["to"], item, body["condition"], unit=unit)
    line = ledger.adjustment_line(key, Decimal(1), "custody_recovery", "", [])
    if on_loan:
        line.allocations[0].loan = Obligation(loan_id, Decimal(-1), "recovered_by_staff", origin)
    post.lines.append(line)
    post.original = source["id"]
    post.recovery = {
        "tracked_unit_id": unit,
        "source_event_id": source["id"],
        "loan_allocation_id": loan_id,
        "origin_id": origin,
        "destination_id": body["to"],
        "from_state": body["fromState"],
    }


def prepare(
    access: Access,
    scope: Scope,
    kind: str,
    target: dict,
    body: dict,
    now: datetime,
    submitted_indices: tuple[int, ...],
    damage_fields: dict[str, dict[int, str]],
) -> Posting:
    original = ledger.event_row(target["E"]) if kind == "correction" else None
    actual_places = Scope()
    references(body, actual_places)
    for loan_id in existing_loans(kind, body, target):
        actual_places.places.add(ledger.loan_row(loan_id)["source_place_id"])
    if kind == "custody_recovery":
        actual_places.places.update(scope.places)
    original_places = event_places(original["id"]) if original else set()
    places = original_places if original else actual_places.places
    if original:
        if not original_places:
            raise Error("NOT_FOUND")
        if body["mode"] != "provenance" and db.value(
            "SELECT EXISTS (SELECT 1 FROM event WHERE original_id = %s AND kind IN ('reverse','correction'))",
            (original["id"],),
        ):
            raise Error("ALREADY_COMPENSATED")
        access.require("correct", original_places)
        mode = body["mode"]
        if original["kind"] == "count":
            access.require("count", original_places)
        elif mode == "adjust":
            access.require("adjust", original_places)
        elif mode == "reverse":
            purpose = db.value(
                "SELECT purpose FROM event_line WHERE event_id = %s LIMIT 1", (original["id"],)
            )
            required = (
                ISSUE_ACTIONS.get(purpose) if original["kind"] == "issue" else ACTIONS.get(original["kind"])
            )
            if required and original["kind"] != "opening":
                access.require(required, original_places)
            if db.value("SELECT EXISTS (SELECT 1 FROM stock_delta WHERE event_id = %s)", (original["id"],)):
                access.require("adjust", original_places)
    else:
        action = ISSUE_ACTIONS[body["purpose"]] if kind == "issue" else ACTIONS[kind]
        access.require(action, places)
    access.require_live(places, allow_group_room=body.get("mode") == "provenance")
    when, historical = applied_time(body["effectiveAt"], now)
    if historical:
        access.require("backdate", places)
    cutoff = ledger.boundary(places)
    if cutoff is not None and when < cutoff[0]:
        raise Error("COUNT_BOUNDARY")
    if original and original["kind"] == "count":
        raise Error("DEPENDENCY")
    if kind == "checkout" and not db.value("SELECT active FROM member WHERE id = %s", (body["memberId"],)):
        raise Error("DEPENDENCY", "/memberId")
    if (
        kind == "receipt"
        and body["donorId"]
        and not db.value("SELECT active FROM donor WHERE id = %s", (body["donorId"],))
    ):
        raise Error("DEPENDENCY", "/donorId")
    post = Posting(kind, when, now, places, reason=body.get("reason"), note=body.get("note"))
    if correction_id := body["replacesCorrectionId"]:
        replacement = ledger.event_row(correction_id)
        if kind not in REPLACEMENTS or replacement["kind"] not in {"reverse", "correction", "provenance"}:
            raise Error("DEPENDENCY")
        post.context["replacesCorrectionId"] = correction_id
    if original:
        post.original = original["id"]
        mode = body["mode"]
        if when < original["effective_at"]:
            raise Error("DEPENDENCY")
        if mode != "adjust" and body["adjustments"]:
            raise Error("INVALID_FIELD", "/adjustments")
        if mode == "provenance":
            post.kind = "provenance"
        elif original["kind"] in {
            "reverse",
            "correction",
            "provenance",
            "opening",
        }:
            raise Error("DEPENDENCY")
        elif mode == "reverse":
            if cutoff and _iso_order(original) <= cutoff:
                raise Error("COUNT_BOUNDARY")
            post.kind = "reverse"
            _reverse(post, original)
        else:
            if not body["adjustments"]:
                raise Error("INVALID_FIELD", "/adjustments")
            for i, row in zip(submitted_indices, body["adjustments"], strict=True):
                key = Key.wire(row["key"])
                path = f"/adjustments/{i}"
                if key.place not in original_places:
                    raise Error("DEPENDENCY", path)
                post.lines.append(
                    ledger.adjustment_line(
                        key,
                        Decimal(row["delta"]),
                        "correction",
                        path,
                        ledger.portions(row["damageFrom"], damage_fields.get(path)),
                    )
                )
    elif kind == "settle":
        _settlement_lines(body, post)
    elif kind == "custody_recovery":
        _recovery(body, post)
    else:
        if kind == "receipt":
            post.donor = body["donorId"]
            post.declared = body["declared"]
            if post.declared and Decimal(post.declared["amount"]) < 0:
                raise Error("INVALID_FIELD", "/declared/amount")
        if kind == "checkout":
            post.checkout = body
        _normal_lines(kind, body, post, damage_fields)
    return post
