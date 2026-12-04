import json
from datetime import datetime
from decimal import Decimal

from . import db, inventory, ledger
from .access import Access, Scope, version
from .ledger import ZERO, Key, Posting
from .wire import MAX_VERSION, Error, applied_time, decimal, digest, instant


def room_scope(access: Access, room: str) -> Scope:
    access.visible_places({room})
    return Scope(
        {
            place
            for place in access.descendants(room)
            if access.places[place]["storable"] and access.active(place)
        }
    )


def opening_guards(access: Access, scope: Scope, room: str, body: dict) -> dict[Key, Decimal]:
    access.lock_places(access.touched(scope.places) | {room})
    before = ledger.stock_at(scope.places)
    # Target references outside the room are visibility-checked but never touched.
    scope.items.update(key.item for key in before)
    inventory.master_guards(body, scope, set(before))
    return before


def opening_replace(
    access: Access,
    scope: Scope,
    body: dict,
    before: dict[Key, Decimal],
    now: datetime,
    submitted_indices: tuple[int, ...],
) -> dict:
    room = body["roomId"]
    row = access.places[room]
    endpoints = scope.places | {room}
    version(body["expectedRevision"], row["revision"], revision=True)
    access.require("commission", endpoints)
    if row["kind"] != "room" or not access.active(room):
        raise Error("PLACE_INELIGIBLE")
    if row["phase"] != "commissioning":
        raise Error("ROOM_PHASE")
    places = sorted(endpoints)
    if db.value(
        """
        SELECT EXISTS (SELECT 1 FROM event_place p JOIN event e ON e.id = p.event_id
                       WHERE p.place_id = ANY(%s::uuid[]) AND e.kind <> 'opening')
            OR EXISTS (SELECT 1 FROM loan_allocation WHERE source_place_id = ANY(%s::uuid[]))
            OR EXISTS (SELECT 1 FROM count_scope s JOIN count_session c ON c.id = s.count_id
                       WHERE s.place_id = ANY(%s::uuid[]) AND c.event_id IS NOT NULL)
            OR EXISTS (SELECT 1 FROM holding h WHERE h.place_id = ANY(%s::uuid[]) AND h.qty <>
                       (SELECT coalesce(sum(d.qty),0) FROM stock_delta d JOIN opening_revision o ON o.event_id = d.event_id
                        WHERE d.holding_id = h.id AND o.room_id = %s))
        """,
        (places, places, places, places, room),
    ):
        raise Error("ROOM_PHASE")
    targets = {}
    units = set()
    for index, item in zip(submitted_indices, body["targets"], strict=True):
        path = f"/targets/{index}"
        key = Key.wire(item["key"])
        if key.place not in scope.places:
            raise Error("PLACE_INELIGIBLE", path + "/key/placeId")
        qty = Decimal(item["qty"])
        catalog = ledger.master_item(key.item)
        ledger.qty_valid(qty, catalog["quantity_scale"], path + "/qty")
        if qty < 0 or catalog["retired"]:
            raise Error("INVALID_FIELD", path + "/qty")
        ledger.trace(catalog, key.lot, key.unit, qty, path, zero_allowed=True)
        if not qty:
            continue
        if key.unit:
            if key.unit in units or db.value(
                """
                SELECT EXISTS (
                    SELECT 1 FROM allocation a JOIN event e ON e.id = a.event_id
                    LEFT JOIN opening_revision o ON o.event_id = e.id
                    WHERE a.tracked_unit_id = %s AND (e.kind <> 'opening' OR o.room_id IS DISTINCT FROM %s::uuid)
                )
                """,
                (key.unit, room),
            ):
                raise Error("DEPENDENCY", path)
            units.add(key.unit)
        targets[key] = qty

    post = Posting("opening", now, now, scope.places or {room})
    for key in sorted(before.keys() | targets.keys(), key=Key.order):
        change = targets.get(key, ZERO) - before.get(key, ZERO)
        if change:
            post.lines.append(
                ledger.adjustment_line(
                    key,
                    change,
                    "opening",
                    "/targets",
                    [],
                    automatic=key.condition == "damaged" and change < 0,
                )
            )
    event = ledger.post_event(access, post)

    def positive_rows(holdings: dict[Key, Decimal]) -> list[dict]:
        return [
            {"key": key.as_wire(), "qty": decimal(holdings[key])} for key in sorted(holdings, key=Key.order)
        ]

    db.insert(
        "opening_revision",
        {
            "event_id": event,
            "room_id": room,
            "basis_revision": row["revision"],
            "before_rows": db.jsonb(positive_rows(before)),
            "target_rows": db.jsonb(positive_rows(targets)),
        },
    )
    return {
        "roomId": room,
        "revision": row["revision"] + 1,
        "eventId": str(event),
        "effectiveAt": instant(now),
    }


def go_live(access: Access, scope: Scope, room: str, expected: int, now: datetime) -> dict:
    row = access.places[room]
    version(expected, row["revision"], revision=True)
    access.require("commission", scope.places | {room})
    if row["kind"] != "room" or not access.active(room):
        raise Error("PLACE_INELIGIBLE")
    if row["phase"] != "commissioning":
        raise Error("ROOM_PHASE")
    if not db.value("SELECT EXISTS (SELECT 1 FROM opening_revision WHERE room_id = %s)", (room,)):
        raise Error("ROOM_PHASE")
    db.run(
        "UPDATE place SET phase = 'live', live_at = %s, revision = revision + 1 WHERE id = %s", (now, room)
    )
    access.increment(access.touched(scope.places) - {room})
    db.insert(
        "audit",
        {
            "actor_id": access.actor,
            "at": now,
            "object_type": "place",
            "object_key": room,
            "action": "go_live",
            "evidence": db.jsonb({"from": "commissioning", "to": "live"}),
        },
    )
    return {"id": room, "revision": expected + 1, "phase": "live", "liveAt": instant(now)}


def count_scope(access: Access, count_id: str) -> tuple[Scope, db.Row, list[db.Row]]:
    count = db.one("SELECT * FROM count_session WHERE id = %s", (count_id,))
    if count is None:
        raise Error("NOT_FOUND")
    scope = Scope(
        {r["place_id"] for r in db.rows("SELECT place_id FROM count_scope WHERE count_id = %s", (count_id,))}
    )
    records = db.rows("SELECT *, damage_from::text AS uses FROM count_row WHERE count_id = %s", (count_id,))
    scope.items.update(row["item_id"] for row in records)
    access.check_scope(scope)
    source_scope = Scope()
    inventory.damage_scope(
        source_scope, {int(use["deltaId"]) for row in records for use in json.loads(row["uses"])}
    )
    access.check_scope(source_scope)
    return scope, count, records


def _count_observation(key: Key, qty: Decimal, path: str, *, custody_field: str | None) -> None:
    item = ledger.master_item(key.item)
    ledger.qty_valid(qty, item["quantity_scale"], path + "/qty")
    if qty < 0 or item["retired"]:
        raise Error("INVALID_FIELD", path + "/qty")
    ledger.trace(item, key.lot, key.unit, qty, path, zero_allowed=True)
    if qty and key.unit:
        physical = db.one(
            "SELECT place_id, condition FROM holding WHERE tracked_unit_id = %s AND qty > 0", (key.unit,)
        )
        previously_active = db.value(
            "SELECT EXISTS (SELECT 1 FROM serial_presence WHERE tracked_unit_id = %s)",
            (key.unit,),
        )
        if physical is None and previously_active:
            raise Error("DEPENDENCY", custody_field)
        if physical is not None and (physical["place_id"], physical["condition"]) != (
            key.place,
            key.condition,
        ):
            raise Error("DEPENDENCY", custody_field)


def count_preview(
    access: Access, scope: Scope, body: dict, now: datetime, observation_indices: tuple[int, ...]
) -> dict:
    if db.value("SELECT id FROM count_session WHERE id = %s", (body["id"],)):
        raise Error("IDENTITY_CONFLICT")
    places = set(body["placeIds"])
    access.require("count", places)
    access.require_live(places)
    effective, historical = applied_time(body["observedAt"], now)
    if historical:
        access.require("backdate", places)
    cutoff = ledger.boundary(places)
    if cutoff and effective < cutoff[0]:
        raise Error("COUNT_BOUNDARY")
    if not body["observations"]:
        raise Error("INVALID_FIELD", "/observations")
    baseline = ledger.stock_at(places, effective)
    scope.items.update(key.item for key in baseline)
    observations = {}
    for index, row in zip(observation_indices, body["observations"], strict=True):
        key = Key.wire(row["key"])
        path = f"/observations/{index}"
        _count_observation(key, Decimal(row["qty"]), path, custody_field=path)
        observations[key] = row
    scopes = [{"placeId": p, "revision": access.places[p]["revision"]} for p in sorted(places)]
    if any(entry["revision"] > MAX_VERSION for entry in scopes):
        raise Error("INVALID_FIELD")
    keys = sorted(baseline.keys() | observations.keys(), key=Key.order)
    rows = [
        {
            "key": key.as_wire(),
            "baseline": decimal(baseline.get(key, ZERO)),
            "observed": observations.get(key, {}).get("qty"),
            "reason": observations.get(key, {}).get("reason"),
            "damageFrom": observations.get(key, {}).get("damageFrom", []),
        }
        for key in keys
    ]
    basis = {
        "id": body["id"],
        "observedAt": instant(effective),
        "explicitBackdate": historical,
        "scope": scopes,
        "rows": rows,
    }
    hashed = digest(basis)
    db.run(
        "INSERT INTO count_session (id, actor_id, observed_at, reviewed_at, review_snapshot, explicit_backdate, review_digest) "
        "VALUES (%s,%s,%s,%s,pg_current_snapshot(),%s,%s)",
        (body["id"], access.actor, effective, now, historical, hashed),
    )
    db.many(
        "INSERT INTO count_scope (count_id,place_id,place_revision) VALUES (%s,%s,%s)",
        ((body["id"], entry["placeId"], entry["revision"]) for entry in scopes),
    )
    db.many(
        "INSERT INTO count_row (count_id,place_id,row_no,item_id,condition,lot_id,tracked_unit_id,baseline,observed,reason,damage_from) "
        "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
        (
            (
                body["id"],
                key.place,
                index,
                key.item,
                key.condition,
                key.lot,
                key.unit,
                Decimal(row["baseline"]),
                Decimal(row["observed"]) if row["observed"] is not None else None,
                row["reason"],
                db.jsonb(row["damageFrom"]),
            )
            for index, (key, row) in enumerate(zip(keys, rows, strict=True), 1)
        ),
    )
    return {"id": body["id"], "reviewDigest": hashed, "observedAt": instant(effective), "rows": rows}


def count_confirm(
    access: Access, scope: Scope, count: db.Row, records: list[db.Row], supplied: str, now: datetime
) -> dict:
    if count["event_id"] is not None:
        raise Error("STALE_VERSION")
    if supplied != count["review_digest"]:
        raise Error("REVIEW_REQUIRED")
    revisions = db.rows("SELECT place_id,place_revision FROM count_scope WHERE count_id = %s", (count["id"],))
    if any(access.places[row["place_id"]]["revision"] != row["place_revision"] for row in revisions):
        raise Error("STALE_VERSION")
    changed = [r for r in records if r["observed"] is not None and r["observed"] != r["baseline"]]
    access.require("count", scope.places)
    if changed:
        access.require("adjust", scope.places)
    access.require_live(scope.places)
    effective = count["observed_at"]
    if effective > now:
        raise Error("INVALID_TIME")
    if count["explicit_backdate"]:
        access.require("backdate", scope.places)
    cutoff = ledger.boundary(scope.places)
    if cutoff and effective < cutoff[0]:
        raise Error("COUNT_BOUNDARY")
    post = Posting("count", effective, now, scope.places)
    for row in sorted(records, key=lambda row: Key.row(row).order()):
        if row["observed"] is None:
            continue
        key = Key.row(row)
        path = f"/observations/{row['row_no'] - 1}"
        _count_observation(key, row["observed"], path, custody_field=None)
        change = row["observed"] - row["baseline"]
        uses = ledger.portions(json.loads(row["uses"]))
        if change:
            post.lines.append(ledger.adjustment_line(key, change, "count", path, uses))
        elif uses:
            raise Error("ALLOCATION_MISMATCH", path + "/damageFrom")
    event = ledger.post_event(access, post)
    db.run("UPDATE count_session SET event_id = %s WHERE id = %s", (event, count["id"]))
    return ledger.posted(event)
