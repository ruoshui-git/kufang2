"""Read-only observations and independent reconciliation of the canonical schema."""

import hashlib
import ipaddress
from collections import Counter, defaultdict
from contextlib import contextmanager
from decimal import Decimal
from urllib.parse import urlsplit

import psycopg
from psycopg.conninfo import conninfo_to_dict
from psycopg.rows import dict_row

from .oracle import MICRO, Event, Interval, Key, Loan, Obligation, Recovery, Stock, Use, at_scale, fold, minor, require
from .wire import SITE

BUSINESS = (
    "account", "auth_session", "member", "donor", "place", "capability", "unit", "item", "item_code", "conversion", "lot",
    "lot_revision", "tracked_unit", "event", "event_place", "event_line", "allocation", "holding",
    "stock_delta", "damage_use", "loan", "loan_allocation", "loan_delta", "custody_recovery",
    "serial_presence", "count_session", "count_scope", "count_row", "opening_revision", "audit",
    "request_receipt", "draft", "approval", "report", "blob", "staged_upload", "attachment",
    "derivative", "outbox", "outbox_effect",
)


def loopback(value):
    if value == "localhost":
        return True
    try:
        return ipaddress.ip_address(value or "").is_loopback
    except ValueError:
        return False


def validate_url(url):
    parsed = urlsplit(url)
    if (parsed.scheme not in ("http", "https") or not loopback(parsed.hostname)
            or parsed.path not in ("", "/") or parsed.query or parsed.fragment or parsed.username is not None):
        raise ValueError("the service origin must be an HTTP(S) loopback origin")
    return url.rstrip("/")


def connect(dsn, *, row_factory=None):
    options = conninfo_to_dict(dsn)
    if ("service" in options or not loopback(options.get("host"))
            or ("hostaddr" in options and not loopback(options["hostaddr"]))):
        raise ValueError("use an explicit PostgreSQL loopback host in the fixture DSN")
    # Supplying host and hostaddr prevents libpq defaults from redirecting the connection.
    host = options["host"]
    hostaddr = options.get("hostaddr", "127.0.0.1" if host == "localhost" else host)
    return psycopg.connect(dsn, hostaddr=hostaddr, row_factory=row_factory,
                           autocommit=True, connect_timeout=5)


class Reader:
    def __init__(self, dsn):
        self.conn = connect(dsn, row_factory=dict_row)
        try:
            version = self.one("SHOW server_version_num")["server_version_num"]
            require(version == "180007", f"expected PostgreSQL 18.7; found {version}")
            effective = self.one("""
                SELECT current_user AS role,
                       (SELECT rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication
                        FROM pg_roles WHERE rolname=current_user) AS privileged,
                       EXISTS (SELECT FROM pg_class WHERE relnamespace='kufang'::regnamespace
                         AND relkind='r' AND
                         (has_table_privilege(oid,'INSERT, UPDATE, DELETE, TRUNCATE, TRIGGER')
                          OR has_any_column_privilege(oid, 'INSERT, UPDATE'))) AS writable
            """)
            require(not effective["privileged"] and not effective["writable"],
                    "reconciliation requires a dedicated SELECT-only database role")
            self.version = version
        except Exception:
            self.conn.close()
            raise

    @contextmanager
    def snapshot(self):
        with self.conn.transaction():
            self.conn.execute("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY")
            self.conn.execute("SET LOCAL search_path TO kufang, public")
            self.conn.execute("SET LOCAL timezone TO 'UTC'")
            self.conn.execute("SET LOCAL statement_timeout TO '20s'")
            yield self

    def rows(self, sql, values=()):
        return self.conn.execute(sql, values).fetchall()

    def one(self, sql, values=()):
        return self.conn.execute(sql, values).fetchone()

    def state_hash(self, *, exclude=()):
        with self.snapshot():
            # Sequence values are deliberately excluded because PostgreSQL sequences do not roll back.
            parts = []
            for table in BUSINESS:
                if table in exclude:
                    continue
                result = self.one(f"""
                    SELECT count(*) AS n, md5(coalesce(string_agg(h, '' ORDER BY h),'')) AS hash
                    FROM (SELECT md5(to_jsonb(row_item)::text) AS h FROM {table} row_item) rows
                """)
                parts.append((table, result["n"], result["hash"]))
            return hashlib.sha256(repr(parts).encode()).hexdigest()

    def item_rows(self, place, item):
        with self.snapshot():
            return self.rows("SELECT id, qty FROM holding WHERE place_id=%s AND item_id=%s ORDER BY id",
                             (place, item))

    def event_scope(self, event):
        with self.snapshot():
            return [str(row["place_id"]) for row in self.rows(
                "SELECT place_id FROM event_place WHERE event_id=%s ORDER BY place_id", (event,)
            )]

    def event_counts(self, event):
        with self.snapshot():
            return self.one("""
                SELECT (SELECT count(*) FROM stock_delta WHERE event_id=%s) AS stock,
                       (SELECT count(*) FROM loan_delta WHERE event_id=%s) AS loan,
                       (SELECT count(*) FROM audit WHERE event_id=%s AND action='post') AS audit,
                       (SELECT count(*) FROM event_line WHERE event_id=%s) AS lines
            """, (event,) * 4)

    def receipt(self, actor, key, command):
        with self.snapshot():
            return self.one("SELECT * FROM request_receipt WHERE actor_id=%s AND request_key=%s AND command=%s",
                            (actor, key, command))

    def effect(self, event):
        with self.snapshot():
            return self.rows("""
                SELECT d.*, h.place_id, h.item_id, h.lot_id, h.tracked_unit_id, h.condition
                  FROM stock_delta d JOIN holding h ON h.id=d.holding_id
                 WHERE event_id=%s ORDER BY d.id
            """, (event,))

    def core(self):
        with self.snapshot():
            return read_ledger(self)


def optional_id(value):
    return str(value) if value is not None else None


def key(row):
    return Key(str(row["place_id"]), str(row["item_id"]), row["condition"],
               optional_id(row["lot_id"]), optional_id(row["tracked_unit_id"]))


def read_ledger(reader):
    places = {str(row["id"]): row for row in reader.rows("SELECT * FROM place")}
    items = {str(row["id"]): row for row in reader.rows("""
        SELECT i.*, quantity_scale FROM item i JOIN unit u ON code=base_unit
    """)}
    lots = {str(row["id"]): str(row["item_id"]) for row in reader.rows("SELECT * FROM lot")}
    units = {str(row["id"]): str(row["item_id"]) for row in reader.rows("SELECT * FROM tracked_unit")}

    def check_key(k):
        place = places[k.place]
        seen = {k.place}
        room = str(place["room_id"])
        require(place["storable"] and room in places, f"invalid storage ancestry: {k}")
        while place["parent_id"] is not None:
            id_ = str(place["parent_id"])
            require(id_ not in seen and id_ in places, f"invalid place path: {k}")
            seen.add(id_)
            place = places[id_]
        require(room in seen and places[room]["kind"] == "room" and place["kind"] == "temple",
                f"invalid room chain: {k}")
        tracking = items[k.item]["tracking"]
        require((tracking == "lot" and lots.get(k.lot) == k.item and k.unit is None)
                or (tracking == "serial" and units.get(k.unit) == k.item and k.lot is None)
                or (tracking == "none" and k.lot is None and k.unit is None),
                f"tracking identity mismatch: {k}")

    holdings = {}
    for row in reader.rows("SELECT * FROM holding"):
        k = key(row)
        check_key(k)
        qty = minor(row["qty"])
        require(at_scale(qty, items[k.item]["quantity_scale"]), f"holding scale mismatch: {k}")
        holdings[row["id"]] = k, qty

    charges = defaultdict(list)
    losses = defaultdict(list)
    allocated_charges = defaultdict(list)
    ids = {}
    for row in reader.rows("""
        SELECT d.*, a.item_id, a.lot_id, a.tracked_unit_id, l.purpose
        FROM stock_delta d JOIN allocation a USING (event_id,line_no,allocation_no)
        JOIN event_line l USING (event_id,line_no)
    """):
        k, _ = holdings[row["holding_id"]]
        qty = minor(row["qty"])
        require((k.item, k.lot, k.unit) == tuple(map(optional_id,
                (row["item_id"], row["lot_id"], row["tracked_unit_id"]))),
                f"delta {row['id']} disagrees with its allocation")
        require(at_scale(qty, items[k.item]["quantity_scale"]), f"delta scale mismatch: {row['id']}")
        leg = Stock(k, qty, row["id"])
        charges[row["event_id"]].append(leg)
        if k.unit is not None and row["purpose"] == "loss" and qty == -MICRO:
            losses[row["event_id"]].append(k)
        allocated_charges[row["event_id"], row["line_no"], row["allocation_no"]].append(leg)
        ids[row["id"]] = row["event_id"]

    loan_rows = reader.rows("""
        SELECT l.*, l.source_place_id AS place_id, a.item_id, a.lot_id, a.tracked_unit_id, a.qty AS allocation_qty,
               'fit' AS condition
        FROM loan_allocation l JOIN allocation a
          ON (l.checkout_id,l.line_no,l.allocation_no)=(a.event_id,a.line_no,a.allocation_no)
    """)
    definitions = [Loan(str(row["id"]), key(row), minor(row["lent"]), row["checkout_id"]) for row in loan_rows]
    for loan, row in zip(definitions, loan_rows):
        check_key(loan.key)
        require(loan.lent == minor(row["allocation_qty"]), f"loan {loan.id} has incorrect original quantity")
    obligations = defaultdict(list)
    by_loan = {loan.id: loan for loan in definitions}
    for row in reader.rows("""
        SELECT d.*, a.item_id, a.lot_id, a.tracked_unit_id
        FROM loan_delta d JOIN allocation a USING(event_id,line_no,allocation_no)
    """):
        loan = by_loan[str(row["loan_allocation_id"])]
        qty = minor(row["qty"])
        require((loan.key.item, loan.key.lot, loan.key.unit) == tuple(map(optional_id,
                (row["item_id"], row["lot_id"], row["tracked_unit_id"]))),
                f"loan delta {row['event_id']} disagrees with its original allocation")
        require(at_scale(qty, items[loan.key.item]["quantity_scale"]), "loan delta scale mismatch")
        physical = allocated_charges[row["event_id"], row["line_no"], row["allocation_no"]]
        outcome = row["outcome"]
        obligations[row["event_id"]].append(Obligation(loan.id, qty, outcome))
        if outcome == "checkout":
            require(len(physical) == 1 and physical[0].key == loan.key and physical[0].qty == -qty,
                    "checkout did not debit the exact original holding")
        elif outcome == "lost":
            require(not physical, "loan loss created physical stock")
        elif outcome in ("returned", "damaged", "recovered_by_staff"):
            condition = {"returned": "fit", "damaged": "damaged"}.get(outcome)
            require(len(physical) == 1 and physical[0].qty == -qty
                    and (condition is None or condition == physical[0].key.condition), "settlement stock mismatch")

    uses = defaultdict(list)
    for row in reader.rows("SELECT * FROM damage_use"):
        uses[ids[row["effect_id"]]].append(Use(row["effect_id"], row["arrival_id"], minor(row["qty"]),
                                               row["reverses_debit_id"]))
    opening_rooms = {row["event_id"]: str(row["room_id"])
                     for row in reader.rows("SELECT event_id,room_id FROM opening_revision")}
    room_places = defaultdict(set)
    for id_, row in places.items():
        if row["storable"]:
            room_places[str(row["room_id"])].add(id_)
    recoveries = {row["event_id"]: Recovery(str(row["tracked_unit_id"]), row["source_event_id"],
                                           optional_id(row["loan_allocation_id"]), str(row["origin_id"]),
                                           str(row["destination_id"]), row["from_state"])
                  for row in reader.rows("SELECT * FROM custody_recovery")}
    event_places = defaultdict(set)
    for row in reader.rows("SELECT event_id,place_id FROM event_place JOIN custody_recovery USING (event_id)"):
        event_places[row["event_id"]].add(str(row["place_id"]))
    events = []
    for row in reader.rows("SELECT * FROM event"):
        id_ = row["id"]
        require(row["effective_at"] <= row["recorded_at"]
                and row["business_date"] == row["effective_at"].astimezone(SITE).date(),
                f"effective/recorded date mismatch at event {id_}")
        opening = opening_rooms.get(id_)
        events.append(Event(id_, row["effective_at"], tuple(charges[id_]), tuple(obligations[id_]),
                            tuple(uses[id_]), row["kind"], row["original_id"], opening_room=opening,
                            opening_places=frozenset(room_places.get(opening, ())), loss_keys=tuple(losses.get(id_, ())),
                            recovery=recoveries.get(id_), places=frozenset(event_places.get(id_, ()))))
    by_event = {event.id: event for event in events}

    rebuilt = fold(events, definitions)
    stored_stock = Counter({k: qty for k, qty in holdings.values()})
    stored_loans = Counter({str(row["id"]): minor(row["remaining"]) for row in loan_rows})
    require(rebuilt.stock == stored_stock, "physical projection differs from independent fold")
    require(rebuilt.loans == stored_loans, "loan projection differs from independent fold")

    intervals = set()
    for row in reader.rows("""
        SELECT *, lower(ord_span) AS start_ord, upper(ord_span) AS end_ord FROM serial_presence
    """):
        position = (holdings[row["holding_id"]][0] if row["holding_id"] is not None
                    else str(row["loan_allocation_id"]))
        intervals.add(Interval(str(row["tracked_unit_id"]), position, row["from_event_id"], row["to_event_id"],
                               row["start_ord"], row["end_ord"]))
    require(set(rebuilt.intervals) == intervals, "serial intervals differ from independent fold")
    check_evidence(reader, by_event)
    return events, definitions, rebuilt


def check_evidence(reader, by_event):
    bad_lines = reader.rows("""
        SELECT l.event_id, l.line_no FROM event_line l
        JOIN unit e ON e.code=l.entry_unit JOIN item i ON i.id=l.item_id
        JOIN unit b ON b.code=i.base_unit
        LEFT JOIN allocation a USING (event_id,line_no,item_id)
        GROUP BY l.event_id,l.line_no,e.quantity_scale,b.quantity_scale
        HAVING sum(a.qty) IS DISTINCT FROM l.base_qty
          OR l.entered_qty<>trunc(l.entered_qty,e.quantity_scale)
          OR l.base_qty<>trunc(l.base_qty,b.quantity_scale)
          OR bool_or(a.qty<>trunc(a.qty,b.quantity_scale))
    """)
    require(not bad_lines, f"line scale or allocation total mismatch: {bad_lines[:3]}")
    violations = reader.rows("""
        SELECT ep.event_id, ep.place_id FROM event_place ep
        JOIN event e ON e.id=ep.event_id
        JOIN count_scope cs ON cs.place_id=ep.place_id
        JOIN count_session s ON s.id=cs.count_id JOIN event c ON c.id=s.event_id
        LEFT JOIN event orig ON e.kind='reverse' AND orig.id=e.original_id
        WHERE c.id<e.id AND ((e.effective_at,e.id)<(c.effective_at,c.id)
          OR (orig.id<c.id AND (orig.effective_at,orig.id)<(c.effective_at,c.id)))
    """)
    require(not violations, f"event crossed a confirmed count: {violations[:3]}")
    count_effects = defaultdict(Counter)
    discrepancies = reader.rows("""
        SELECT s.event_id,r.*,
          coalesce((SELECT sum(d.qty) FROM holding h JOIN stock_delta d ON d.holding_id=h.id
            JOIN event e ON e.id=d.event_id
            WHERE (h.place_id,h.item_id,h.condition)=(r.place_id,r.item_id,r.condition)
              AND h.lot_id IS NOT DISTINCT FROM r.lot_id
              AND h.tracked_unit_id IS NOT DISTINCT FROM r.tracked_unit_id
              AND e.effective_at<=s.observed_at
              AND pg_visible_in_snapshot(e.record_tx,s.review_snapshot)),0) AS rebuilt_baseline
          FROM count_row r JOIN count_session s ON s.id=r.count_id WHERE s.event_id IS NOT NULL
    """)
    for row in discrepancies:
        require(row["baseline"] == row["rebuilt_baseline"], f"incorrect count baseline {row['count_id']}")
        expected = Decimal(0) if row["observed"] is None else row["observed"] - row["baseline"]
        count_effects[row["event_id"]][key(row)] = minor(expected)
    for event in by_event.values():
        if event.kind == "count":
            actual = Counter()
            for leg in event.stock:
                actual[leg.key] += leg.qty
            require(actual == count_effects[event.id], f"effects differ from reviewed count {event.id}")
    bad_scope = reader.rows("""
        SELECT d.id FROM stock_delta d JOIN holding h ON h.id=d.holding_id
          WHERE NOT EXISTS (SELECT FROM event_place p WHERE (p.event_id,p.place_id)=(d.event_id,h.place_id))
    """)
    require(not bad_scope, f"physical legs omitted from event scope: {bad_scope[:3]}")
    expired = reader.rows("""
        SELECT l.event_id,l.line_no FROM event_line l JOIN allocation a USING(event_id,line_no,item_id)
          JOIN lot_revision r ON (r.lot_id,r.revision)=(a.lot_id,a.lot_revision)
          JOIN event e ON e.id=l.event_id
          WHERE e.kind='issue' AND l.purpose='distribution'
            AND e.business_date>r.expiry_last AND NOT l.expiry_confirmed
    """)
    require(not expired, f"distribution from an expired lot lacked confirmation: {expired[:3]}")
    no_audit = reader.rows("""
        SELECT id FROM event e WHERE NOT EXISTS
          (SELECT FROM audit a WHERE a.event_id=e.id AND a.action='post')
    """)
    require(not no_audit, f"event missing post audit: {no_audit[:3]}")
