from collections import defaultdict
from dataclasses import dataclass, field
from datetime import date, datetime
from decimal import Decimal
from zoneinfo import ZoneInfo

from . import db
from .access import Access
from .wire import Error, instant

SITE = ZoneInfo("America/New_York")
ZERO = Decimal(0)
CAP = Decimal(10**15)


@dataclass(frozen=True)
class Key:
    place: str
    item: str
    condition: str
    lot: str | None = None
    unit: str | None = None

    @classmethod
    def wire(cls, key: dict) -> "Key":
        return cls(key["placeId"], key["itemId"], key["condition"], key["lotId"], key["unitId"])

    @classmethod
    def row(cls, row: db.Row) -> "Key":
        return cls(row["place_id"], row["item_id"], row["condition"], row["lot_id"], row["tracked_unit_id"])

    def as_wire(self) -> dict:
        return {
            "placeId": self.place,
            "itemId": self.item,
            "condition": self.condition,
            "lotId": self.lot,
            "unitId": self.unit,
        }

    def order(self) -> tuple:
        return self.place, self.item, self.condition, self.lot or "", self.unit or ""

    def params(self) -> tuple:
        return self.place, self.item, self.condition, self.lot, self.unit


@dataclass
class Portion:
    arrival: int
    qty: Decimal
    undo: int | None = None
    field: str | None = None


@dataclass
class Leg:
    key: Key
    qty: Decimal
    damage: list[Portion] = field(default_factory=list)
    automatic: bool = False
    holding_id: int = 0


@dataclass
class Obligation:
    id: str
    qty: Decimal
    outcome: str
    origin: str
    create: bool = False


@dataclass
class Allocation:
    qty: Decimal
    lot: str | None
    lot_revision: int | None
    unit: str | None
    path: str
    legs: list[Leg] = field(default_factory=list)
    loan: Obligation | None = None


@dataclass
class Line:
    item: str
    entry_unit: str
    qty: Decimal
    factor: Decimal
    base: Decimal
    purpose: str
    allocations: list[Allocation]
    path: str
    expiry_confirmed: bool = False


@dataclass
class Posting:
    kind: str
    effective: datetime
    now: datetime
    places: set[str]
    lines: list[Line] = field(default_factory=list)
    original: int | None = None
    reason: str | None = None
    note: str | None = None
    donor: str | None = None
    declared: dict | None = None
    checkout: dict | None = None
    recovery: dict | None = None
    context: dict = field(default_factory=dict)
    expired: set[str] = field(default_factory=set)

    def allocations(self):
        for line_no, line in enumerate(self.lines, 1):
            for number, allocation in enumerate(line.allocations, 1):
                yield line_no, number, allocation

    def legs(self):
        for line_no, number, allocation in self.allocations():
            for leg in allocation.legs:
                yield line_no, number, allocation, leg


def master_item(item: str) -> db.Row:
    result = db.one(
        "SELECT i.*, u.quantity_scale FROM item i JOIN unit u ON u.code = i.base_unit WHERE i.id = %s",
        (item,),
    )
    if result is None:
        raise Error("NOT_FOUND")
    return result


def qty_valid(qty: Decimal, scale: int, field: str | None, *, positive: bool = False) -> None:
    if (positive and qty <= 0) or abs(qty) >= CAP or qty != qty.quantize(Decimal(1).scaleb(-scale)):
        raise Error("UNREPRESENTABLE_QTY", field)


def lot_latest(lot: str) -> db.Row:
    result = db.one(
        "SELECT l.item_id, r.* FROM lot l JOIN lot_revision r ON r.lot_id = l.id "
        "WHERE l.id = %s ORDER BY r.revision DESC LIMIT 1",
        (lot,),
    )
    if result is None:
        raise Error("NOT_FOUND")
    return result


def site_date(at: datetime) -> date:
    return at.astimezone(SITE).date()


def expiry(lot: db.Row | None, when: date) -> str:
    if lot is None:
        return "none"
    if lot["precision"] == "unknown":
        return "unknown"
    if when > lot["expiry_last"]:
        return "expired"
    if lot["expiry_first"] < when <= lot["expiry_last"]:
        return "uncertain"
    return "valid"


def trace(
    item: db.Row, lot: str | None, unit: str | None, qty: Decimal, path: str, *, zero_allowed: bool = False
) -> db.Row | None:
    if item["tracking"] == "none" and lot is None and unit is None:
        return None
    if item["tracking"] == "lot" and lot is not None and unit is None:
        latest = lot_latest(lot)
        if latest["item_id"] == item["id"]:
            return latest
    if item["tracking"] == "serial" and lot is None and unit is not None:
        if abs(qty) == 1 or (zero_allowed and qty == 0):
            if db.value("SELECT item_id FROM tracked_unit WHERE id = %s", (unit,)) == item["id"]:
                return None
    raise Error("ALLOCATION_MISMATCH", path)


def portions(values: list[dict], fields: dict[int, str] | None = None) -> list[Portion]:
    result = []
    fields = fields or {}
    for value in values:
        arrival = int(value["deltaId"])
        result.append(Portion(arrival, Decimal(value["qty"]), field=fields.get(arrival)))
    return result


def stock_at(places: set[str], at: datetime | None = None) -> dict[Key, Decimal]:
    if at is None:
        statement = "SELECT place_id, item_id, lot_id, tracked_unit_id, condition, qty FROM holding WHERE place_id = ANY(%s::uuid[]) AND qty > 0"
        args: tuple = (sorted(places),)
    else:
        statement = """
            SELECT h.place_id,h.item_id,h.lot_id,h.tracked_unit_id,h.condition,sum(d.qty) AS qty
            FROM holding h JOIN stock_delta d ON d.holding_id = h.id
            WHERE h.place_id = ANY(%s::uuid[]) AND d.effective_at <= %s
            GROUP BY h.id
        """
        args = (sorted(places), at)
    return {Key.row(row): row["qty"] for row in db.rows(statement, args)}


def boundary(places: set[str]) -> tuple[datetime, int] | None:
    row = db.one(
        "SELECT e.effective_at, e.id FROM count_scope s JOIN count_session c ON c.id = s.count_id "
        "JOIN event e ON e.id = c.event_id WHERE s.place_id = ANY(%s::uuid[]) "
        "ORDER BY e.effective_at DESC, e.id DESC LIMIT 1",
        (sorted(places),),
    )
    return (row["effective_at"], row["id"]) if row else None


def loan_row(allocation: str) -> db.Row:
    row = db.one(
        "SELECT x.*, a.item_id, a.lot_id, a.lot_revision, a.tracked_unit_id, l.member_id, "
        "e.effective_at FROM loan_allocation x JOIN loan l USING (checkout_id) "
        "JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no) = (x.checkout_id,x.line_no,x.allocation_no) "
        "JOIN event e ON e.id = x.checkout_id WHERE x.id = %s",
        (allocation,),
    )
    if row is None:
        raise Error("NOT_FOUND")
    return row


def event_row(event: int | str) -> db.Row:
    row = db.one("SELECT *, context::text AS context_text FROM event WHERE id = %s", (event,))
    if row is None:
        raise Error("NOT_FOUND")
    return row


def _holding(leg: Leg) -> db.Row | None:
    return db.one(
        "SELECT id, qty FROM holding WHERE place_id = %s AND item_id = %s AND condition = %s "
        "AND lot_id IS NOT DISTINCT FROM %s::uuid AND tracked_unit_id IS NOT DISTINCT FROM %s::uuid FOR UPDATE",
        leg.key.params(),
    )


def _damage_arrivals(leg: Leg, event: int, at: datetime, used: dict[int, Decimal]) -> list[Portion]:
    rows = db.rows(
        """
        SELECT d.id, d.qty - coalesce((SELECT sum(u.qty) FROM damage_use u WHERE u.arrival_id = d.id), 0) AS left
        FROM stock_delta d
        WHERE d.holding_id = %s AND d.qty > 0 AND (d.effective_at, d.event_id) < (%s, %s)
          AND NOT EXISTS (SELECT 1 FROM damage_use u WHERE u.effect_id = d.id AND u.qty < 0)
        ORDER BY d.effective_at, d.event_id, d.id
        """,
        (leg.holding_id, at, event),
    )
    needed = -leg.qty
    allocations = []
    for row in rows:
        allowed = min(needed, row["left"] - used[row["id"]])
        if allowed > 0:
            allocations.append(Portion(row["id"], allowed))
            needed -= allowed
    if needed:
        raise Error("DEPENDENCY")
    return allocations


def validate_damage_allocation(portions: list[Portion], required: Decimal, path: str) -> None:
    if (not required and portions) or sum((portion.qty for portion in portions), ZERO) != required:
        raise Error("ALLOCATION_MISMATCH", path + "/damageFrom")


def _validate_damage(post: Posting, event: int) -> set[int]:
    arrivals = set()
    used: dict[int, Decimal] = defaultdict(Decimal)
    for _, _, allocation, leg in post.legs():
        if leg.automatic:
            leg.damage = _damage_arrivals(leg, event, post.effective, used)
        if post.kind == "reverse":
            # These portions come from the original ledger, not from the request.
            reversing_damage = leg.key.condition == "damaged" and (leg.qty < 0 or leg.damage)
            validate_damage_allocation(leg.damage, -leg.qty if reversing_damage else ZERO, allocation.path)
        for portion in leg.damage:
            source = db.one(
                """
                SELECT d.*, EXISTS (SELECT 1 FROM damage_use x WHERE x.effect_id = d.id AND x.qty < 0) AS restoration,
                  (SELECT coalesce(sum(u.qty),0) FROM damage_use u JOIN stock_delta e ON e.id = u.effect_id
                   WHERE u.arrival_id = d.id AND (e.effective_at,e.event_id) < (%s,%s)) AS prior_use
                FROM stock_delta d WHERE d.id = %s
                """,
                (post.effective, event, portion.arrival),
            )
            if (
                source is None
                or source["qty"] <= 0
                or source["restoration"]
                or source["holding_id"] != leg.holding_id
                or (source["effective_at"], source["event_id"]) >= (post.effective, event)
                or portion.qty == 0
                or (portion.qty < 0) != (portion.undo is not None)
            ):
                raise Error("DEPENDENCY", portion.field)
            if portion.qty > 0 and source["prior_use"] + used[portion.arrival] + portion.qty > source["qty"]:
                raise Error("DEPENDENCY", portion.field)
            used[portion.arrival] += portion.qty
            arrivals.add(portion.arrival)
    return arrivals


def _damage_prefixes(arrivals: set[int]) -> None:
    if arrivals and db.value(
        """
        WITH moves AS (
            SELECT u.arrival_id, d.effective_at, d.event_id, sum(u.qty) AS qty
            FROM damage_use u JOIN stock_delta d ON d.id = u.effect_id
            WHERE u.arrival_id = ANY(%s::bigint[]) GROUP BY u.arrival_id, d.effective_at, d.event_id
        ), prefixes AS (
            SELECT arrival_id, sum(qty) OVER (PARTITION BY arrival_id ORDER BY effective_at, event_id) AS qty
            FROM moves
        )
        SELECT EXISTS (SELECT 1 FROM prefixes p JOIN stock_delta d ON d.id = p.arrival_id
                       WHERE p.qty < 0 OR p.qty > d.qty)
        """,
        (sorted(arrivals),),
    ):
        raise Error("DEPENDENCY")


def _stock_prefixes(ids: list[int], *, reverse: bool) -> None:
    if ids and db.value(
        """
        WITH grouped AS (
          SELECT holding_id, effective_at, event_id, sum(qty) qty FROM stock_delta
          WHERE holding_id = ANY(%s::bigint[]) GROUP BY holding_id, effective_at, event_id
        ), prefixes AS (
          SELECT sum(qty) OVER (PARTITION BY holding_id ORDER BY effective_at, event_id) running FROM grouped
        )
        SELECT EXISTS (SELECT 1 FROM prefixes WHERE running < 0)
        """,
        (ids,),
    ):
        raise Error("DEPENDENCY" if reverse else "NEGATIVE_PREFIX")


def _loan_prefixes(ids: list[str], *, reverse: bool) -> None:
    if ids and db.value(
        """
        WITH grouped AS (
          SELECT d.loan_allocation_id, e.effective_at, e.id, sum(d.qty) qty
          FROM loan_delta d JOIN event e ON e.id = d.event_id
          WHERE d.loan_allocation_id = ANY(%s::uuid[]) GROUP BY d.loan_allocation_id, e.effective_at, e.id
        ), prefixes AS (
          SELECT loan_allocation_id, sum(qty) OVER (PARTITION BY loan_allocation_id ORDER BY effective_at, id) running
          FROM grouped
        )
        SELECT EXISTS (SELECT 1 FROM prefixes p JOIN loan_allocation a ON a.id = p.loan_allocation_id
                       WHERE running < 0 OR running > a.lent)
        """,
        (ids,),
    ):
        raise Error("DEPENDENCY" if reverse else "NEGATIVE_PREFIX")


def _serials(ids: set[str]) -> None:
    for unit in sorted(ids):
        history = db.rows(
            """
            WITH effects AS (
              SELECT d.event_id, d.holding_id, NULL::uuid AS loan_id, d.qty
              FROM stock_delta d JOIN holding h ON h.id = d.holding_id WHERE h.tracked_unit_id = %s
              UNION ALL
              SELECT d.event_id, NULL, d.loan_allocation_id, d.qty FROM loan_delta d
              JOIN loan_allocation x ON x.id = d.loan_allocation_id
              JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no) = (x.checkout_id,x.line_no,x.allocation_no)
              WHERE a.tracked_unit_id = %s
            )
            SELECT e.id, e.kind, e.context->>'replacesCorrectionId' AS replacement, (extract(epoch FROM e.effective_at) * 1000000 * 10000000000000000000 + e.id) AS ord,
              f.holding_id, f.loan_id, f.qty
            FROM effects f JOIN event e ON e.id = f.event_id
            ORDER BY e.effective_at, e.id
            """,
            (unit, unit),
        )
        state: dict[tuple, Decimal] = defaultdict(Decimal)
        intervals: list[tuple] = []
        start: db.Row | None = None
        active: tuple | None = None
        offset = 0
        while offset < len(history):
            current = history[offset]
            while offset < len(history) and history[offset]["id"] == current["id"]:
                row = history[offset]
                key = row["holding_id"], row["loan_id"]
                state[key] += row["qty"]
                if state[key] == 0:
                    del state[key]
                offset += 1
            if len(state) > 1 or any(qty != 1 for qty in state.values()):
                raise Error("DEPENDENCY")
            new_active = next(iter(state), None)
            if active == new_active:
                continue
            if active is not None and start is not None:
                intervals.append((unit, start["id"], current["id"], start["ord"], current["ord"], *active))
            if (
                active is None
                and new_active is not None
                and start is not None
                and current["kind"] not in {"custody_recovery", "reverse"}
                and not (start["kind"] == current["kind"] == "opening")
                and not (
                    start["kind"] == "reverse"
                    and current["kind"] == "receipt"
                    and current["replacement"] == str(start["id"])
                )
            ):
                raise Error("DEPENDENCY")
            active, start = new_active, current
        if active is not None and start is not None:
            intervals.append((unit, start["id"], None, start["ord"], None, *active))
        db.run("DELETE FROM serial_presence WHERE tracked_unit_id = %s", (unit,))
        db.many(
            "INSERT INTO serial_presence (tracked_unit_id,from_event_id,to_event_id,ord_span,holding_id,loan_allocation_id) "
            "VALUES (%s,%s,%s,numrange(%s,%s,'[)'),%s,%s)",
            intervals,
        )


def post_event(access: Access, post: Posting) -> int:
    site_date(post.effective)
    declared = post.declared
    context = post.context | {"expiredLotIds": sorted(post.expired)}
    event = db.insert(
        "event",
        {
            "kind": post.kind,
            "effective_at": post.effective,
            "recorded_at": post.now,
            "actor_id": access.actor,
            "original_id": post.original,
            "reason": post.reason,
            "note": post.note,
            "context": db.jsonb(context),
            "donor_id": post.donor,
            "declared_value": Decimal(declared["amount"]) if declared else None,
            "currency": declared["currency"] if declared else None,
        },
        "id",
    )
    db.many(
        "INSERT INTO event_place (event_id, place_id, path_at_post) VALUES (%s,%s,%s)",
        (
            (
                event,
                p,
                db.jsonb(
                    [
                        {
                            "id": node,
                            "code": access.places[node]["code"],
                            "label": access.places[node]["label"],
                        }
                        for node in reversed(access.ancestors(p))
                    ]
                ),
            )
            for p in sorted(post.places)
        ),
    )
    db.many(
        "INSERT INTO event_line (event_id,line_no,item_id,entry_unit,entered_qty,factor,base_qty,purpose,expiry_confirmed) "
        "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)",
        (
            (
                event,
                number,
                line.item,
                line.entry_unit,
                line.qty,
                line.factor,
                line.base,
                line.purpose,
                line.expiry_confirmed,
            )
            for number, line in enumerate(post.lines, 1)
        ),
    )
    db.many(
        "INSERT INTO allocation (event_id,line_no,allocation_no,item_id,lot_id,lot_revision,tracked_unit_id,qty) "
        "VALUES (%s,%s,%s,%s,%s,%s,%s,%s)",
        (
            (event, ln, n, post.lines[ln - 1].item, a.lot, a.lot_revision, a.unit, a.qty)
            for ln, n, a in post.allocations()
        ),
    )
    if post.checkout:
        db.insert(
            "loan",
            {"checkout_id": event, "member_id": post.checkout["memberId"], "due_on": post.checkout["dueOn"]},
        )
    stock: dict[Key, db.Row] = {}
    keys = {leg.key: leg for _, _, _, leg in post.legs()}
    for key in sorted(keys, key=Key.order):
        current = _holding(keys[key])
        if current is None:
            current = {
                "qty": ZERO,
                "id": db.insert(
                    "holding",
                    {
                        "place_id": key.place,
                        "item_id": key.item,
                        "condition": key.condition,
                        "lot_id": key.lot,
                        "tracked_unit_id": key.unit,
                    },
                    "id",
                ),
            }
        stock[key] = current

    for _, _, _, leg in post.legs():
        leg.holding_id = stock[leg.key]["id"]
    arrivals = _validate_damage(post, event)

    withdrawn: dict[Key, Decimal] = defaultdict(Decimal)
    net: dict[Key, Decimal] = defaultdict(Decimal)
    for ln, n, allocation, leg in post.legs():
        initial = stock[leg.key]["qty"]
        if leg.qty < 0:
            withdrawn[leg.key] -= leg.qty
            if withdrawn[leg.key] > initial:
                raise Error(
                    "DEPENDENCY" if post.kind == "reverse" else "INSUFFICIENT_STOCK",
                    None if post.kind == "reverse" else post.lines[ln - 1].path,
                )
        net[leg.key] += leg.qty
        effect = db.insert(
            "stock_delta",
            {
                "event_id": event,
                "line_no": ln,
                "allocation_no": n,
                "effective_at": post.effective,
                "holding_id": leg.holding_id,
                "qty": leg.qty,
            },
            "id",
        )
        db.many(
            "INSERT INTO damage_use (effect_id,arrival_id,qty,reverses_debit_id) VALUES (%s,%s,%s,%s)",
            ((effect, use.arrival, use.qty, use.undo) for use in leg.damage),
        )
    _stock_prefixes(sorted(row["id"] for row in stock.values()), reverse=post.kind == "reverse")
    _damage_prefixes(arrivals)
    updates = []
    for key, change in net.items():
        new_qty = stock[key]["qty"] + change
        qty_valid(new_qty, 6, None)
        updates.append((new_qty, stock[key]["id"]))
    db.many("UPDATE holding SET qty = %s WHERE id = %s", sorted(updates))

    remaining: dict[str, Decimal] = {}
    for ln, n, allocation in post.allocations():
        loan = allocation.loan
        if loan is None:
            continue
        if loan.create:
            db.insert(
                "loan_allocation",
                {
                    "id": loan.id,
                    "checkout_id": event,
                    "line_no": ln,
                    "allocation_no": n,
                    "source_place_id": loan.origin,
                    "lent": loan.qty,
                    "remaining": ZERO,
                },
            )
            remaining[loan.id] = ZERO
        if loan.id not in remaining:
            remaining[loan.id] = loan_row(loan.id)["remaining"]
        remaining[loan.id] += loan.qty
        db.insert(
            "loan_delta",
            {
                "event_id": event,
                "line_no": ln,
                "allocation_no": n,
                "loan_allocation_id": loan.id,
                "qty": loan.qty,
                "outcome": loan.outcome,
            },
        )
    _loan_prefixes(sorted(remaining), reverse=post.kind == "reverse")
    db.many(
        "UPDATE loan_allocation SET remaining = %s WHERE id = %s",
        ((qty, key) for key, qty in sorted(remaining.items())),
    )
    _serials({a.unit for _, _, a in post.allocations() if a.unit})
    if post.recovery:
        db.insert("custody_recovery", {"event_id": event, **post.recovery})
    access.increment(access.touched(post.places))
    db.insert(
        "audit",
        {
            "actor_id": access.actor,
            "at": post.now,
            "object_type": "event",
            "object_key": str(event),
            "action": "post",
            "event_id": event,
            "evidence": db.jsonb({"kind": post.kind}),
        },
    )
    return event


def posted(event: int | str) -> dict:
    import json

    row = event_row(event)
    places = db.rows("SELECT place_id FROM event_place WHERE event_id = %s ORDER BY place_id", (event,))
    loans = db.rows(
        "SELECT loan_allocation_id FROM loan_delta WHERE event_id = %s ORDER BY line_no, allocation_no",
        (event,),
    )
    attachments = db.rows("SELECT id FROM attachment WHERE event_id = %s ORDER BY id", (event,))
    return {
        "eventId": str(row["id"]),
        "kind": row["kind"],
        "effectiveAt": instant(row["effective_at"]),
        "recordedAt": instant(row["recorded_at"]),
        "businessDate": row["business_date"].isoformat(),
        "lineCount": db.value("SELECT count(*) FROM event_line WHERE event_id = %s", (event,)),
        "placeIds": [r["place_id"] for r in places],
        "originalId": str(row["original_id"]) if row["original_id"] else None,
        "loanAllocationIds": [r["loan_allocation_id"] for r in loans],
        "attachmentIds": [r["id"] for r in attachments],
        "expiredLotIds": json.loads(row["context_text"]).get("expiredLotIds", []),
    }


def adjustment_line(
    key: Key, delta: Decimal, purpose: str, path: str, damage: list[Portion], *, automatic: bool = False
) -> Line:
    item = master_item(key.item)
    qty_valid(delta, item["quantity_scale"], path)
    lot = trace(item, key.lot, key.unit, delta, path, zero_allowed=True)
    if not delta or (item["retired"] and purpose in {"count", "opening"}):
        raise Error("INVALID_FIELD", path)
    if not automatic:
        damaged_withdrawal = -delta if key.condition == "damaged" and delta < 0 else ZERO
        validate_damage_allocation(damage, damaged_withdrawal, path)
    allocation = Allocation(abs(delta), key.lot, lot["revision"] if lot else None, key.unit, path)
    allocation.legs.append(Leg(key, delta, damage, automatic))
    return Line(key.item, item["base_unit"], abs(delta), Decimal(1), abs(delta), purpose, [allocation], path)
