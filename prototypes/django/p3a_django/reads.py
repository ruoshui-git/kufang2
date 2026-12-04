import hashlib
import hmac
import json
import os
import re
from datetime import datetime

from . import catalog, db, ledger
from .access import Access, b64, event_places, unb64
from .ledger import Key
from .wire import CONDITION, Error, canonical, decimal, digest, event_id, parse_instant

FILTER_KEYS = ("placeId", "itemId", "lotId", "unitId", "condition", "expiry", "q", "asOf")


def _cursor_secret() -> bytes:
    key = os.environ.get("KUFANG_CURSOR_KEY_HEX", "")
    if not re.fullmatch(r"[0-9a-f]{64}", key):
        raise RuntimeError("KUFANG_CURSOR_KEY_HEX must be a lowercase SHA-256-sized hex key")
    return bytes.fromhex(key)


def encode_cursor(actor: str, filters: dict, key: list) -> str:
    payload = canonical({"actor": actor, "filter": digest(filters), "key": key, "v": 1})
    return f"{b64(payload)}.{b64(hmac.digest(_cursor_secret(), payload, 'sha256'))}"


def decode_cursor(actor: str, filters: dict, token: str) -> tuple:
    from .wire import UUID_PATTERN

    try:
        left, right = token.split(".")
        raw, signature = unb64(left), unb64(right)
        if not hmac.compare_digest(hmac.digest(_cursor_secret(), raw, hashlib.sha256), signature):
            raise ValueError
        value = json.loads(raw)
        if (
            not isinstance(value, dict)
            or set(value) != {"actor", "filter", "key", "v"}
            or type(value["v"]) is not int
            or value["v"] != 1
            or value["actor"] != actor
            or value["filter"] != digest(filters)
            or canonical(value) != raw
        ):
            raise ValueError
        place, item, condition, lot, serial, holding = value["key"]
        if (
            not isinstance(value["key"], list)
            or not UUID_PATTERN.fullmatch(place)
            or not UUID_PATTERN.fullmatch(item)
            or condition not in CONDITION
            or (lot is not None and not UUID_PATTERN.fullmatch(lot))
            or (serial is not None and not UUID_PATTERN.fullmatch(serial))
        ):
            raise ValueError
        return place, item, condition, lot or "", serial or "", int(event_id(holding))
    except (ValueError, TypeError, UnicodeError, RecursionError):
        raise Error("INVALID_FIELD", "/cursor") from None


def _rows(
    places: list[str],
    filters: dict,
    cutoff: datetime,
    *,
    historical: bool,
    seek: tuple | None = None,
    limit: int | None = None,
    fefo: bool = False,
) -> list[db.Row]:
    conditions = ["h.place_id = ANY(%s::uuid[])"]
    args: list = [places]
    for field, column in (
        ("itemId", "item_id"),
        ("lotId", "lot_id"),
        ("unitId", "tracked_unit_id"),
        ("condition", "condition"),
    ):
        if filters.get(field) is not None:
            conditions.append(f"h.{column} = %s")
            args.append(filters[field])
    if filters.get("q") is not None:
        query = filters["q"].replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_")
        conditions.append(
            '(h.item_id IN (SELECT id FROM item WHERE lower(name COLLATE "C") LIKE %s '
            "UNION SELECT item_id FROM item_code WHERE lower(code) LIKE %s))"
        )
        args.extend((f"%{query}%", f"%{query}%"))
    if seek:
        conditions.append(
            "(h.place_id,h.item_id,h.condition COLLATE \"C\",coalesce(h.lot_id::text,''),"
            " coalesce(h.tracked_unit_id::text,''),h.id) > (%s,%s,%s,%s,%s,%s)"
        )
        args.extend(seek)
    stock = "h.qty"
    join = ""
    if historical:
        join = (
            "CROSS JOIN LATERAL (SELECT coalesce(sum(qty),0) qty FROM stock_delta "
            "WHERE holding_id = h.id AND effective_at <= %s) AS history"
        )
        stock = "history.qty"
        args.insert(0, cutoff)
    conditions.append(f"{stock} > 0")
    when = ledger.site_date(cutoff)
    sql = f"""
        SELECT h.id,h.place_id,h.item_id,h.lot_id,h.tracked_unit_id,h.condition,{stock} AS qty,
          i.name, i.base_unit, c.code, l.expiry_first, l.expiry_last, exp.state AS expiry
        FROM holding h {join}
        JOIN item i ON i.id = h.item_id
        JOIN item_code c ON c.item_id = h.item_id AND c.canonical
        LEFT JOIN LATERAL (
          SELECT precision,expiry_first,expiry_last FROM lot_revision
          WHERE lot_id = h.lot_id ORDER BY revision DESC LIMIT 1
        ) l ON true
        CROSS JOIN LATERAL (
          SELECT CASE WHEN l.precision IS NULL THEN 'none' WHEN l.precision = 'unknown' THEN 'unknown'
            WHEN %s::date > l.expiry_last THEN 'expired'
            WHEN %s::date > l.expiry_first AND l.expiry_first < l.expiry_last THEN 'uncertain'
            ELSE 'valid' END AS state
        ) exp
        WHERE {" AND ".join(conditions)}
    """
    at_offset = 1 if historical else 0
    args[at_offset:at_offset] = [when, when]
    if filters.get("expiry"):
        sql += " AND exp.state = %s"
        args.append(filters["expiry"])
    if fefo:
        sql += (
            " AND h.lot_id IS NOT NULL AND exp.state <> 'expired' "
            "ORDER BY l.expiry_last NULLS LAST, l.expiry_first NULLS LAST, h.lot_id,h.place_id,h.id"
        )
    else:
        sql += (
            ' ORDER BY h.place_id,h.item_id,h.condition COLLATE "C",'
            "h.lot_id NULLS FIRST,h.tracked_unit_id NULLS FIRST,h.id"
        )
    if limit is not None:
        sql += " LIMIT %s"
        args.append(limit)
    return db.rows(sql, args)


def format_holding(row: db.Row) -> dict:
    return Key.row(row).as_wire() | {
        "holdingId": str(row["id"]),
        "qty": decimal(row["qty"]),
        "baseUnit": row["base_unit"],
        "itemCode": row["code"],
        "itemName": row["name"],
        "expiry": row["expiry"],
    }


def holdings(access: Access, raw: dict, now: datetime) -> dict:
    filters = {key: raw[key] for key in FILTER_KEYS}
    seek = decode_cursor(access.actor, filters, raw["cursor"]) if raw["cursor"] else None
    places = access.scoped_leaves(filters["placeId"])
    limit = raw["limit"]
    cutoff = parse_instant(filters["asOf"]) if filters["asOf"] else now
    results = _rows(places, filters, cutoff, historical=bool(filters["asOf"]), seek=seek, limit=limit + 1)
    cursor = None
    if len(results) > limit:
        row = results[limit - 1]
        key = [
            row["place_id"],
            row["item_id"],
            row["condition"],
            row["lot_id"],
            row["tracked_unit_id"],
            str(row["id"]),
        ]
        cursor = encode_cursor(access.actor, filters, key)
    return {"rows": [format_holding(r) for r in results[:limit]], "nextCursor": cursor}


def _item(access: Access, identity: str) -> db.Row:
    if not access.catalog_visible(identity):
        raise Error("NOT_FOUND")
    return ledger.master_item(identity)


def balances(access: Access, raw: dict, now: datetime) -> dict:
    item = _item(access, raw["itemId"])
    places = access.scoped_leaves(raw["placeId"])
    at, historical = _cutoff(raw, now)
    if historical:
        stock_sql = (
            "SELECT h.condition,sum(d.qty) AS qty FROM holding h JOIN stock_delta d ON d.holding_id = h.id "
            "WHERE h.item_id = %s AND h.place_id = ANY(%s::uuid[]) AND d.effective_at <= %s GROUP BY h.condition"
        )
        loan_sql = (
            "SELECT coalesce(sum(d.qty),0) FROM loan_allocation x "
            "JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no) = (x.checkout_id,x.line_no,x.allocation_no) "
            "JOIN loan_delta d ON d.loan_allocation_id = x.id JOIN event e ON e.id = d.event_id "
            "WHERE a.item_id = %s AND x.source_place_id = ANY(%s::uuid[]) AND e.effective_at <= %s"
        )
        args: tuple = (item["id"], places, at)
    else:
        stock_sql = (
            "SELECT condition,sum(qty) AS qty FROM holding WHERE item_id = %s "
            "AND place_id = ANY(%s::uuid[]) GROUP BY condition"
        )
        loan_sql = (
            "SELECT coalesce(sum(x.remaining),0) FROM loan_allocation x "
            "JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no) = (x.checkout_id,x.line_no,x.allocation_no) "
            "WHERE a.item_id = %s AND x.source_place_id = ANY(%s::uuid[])"
        )
        args = (item["id"], places)
    by_condition = {r["condition"]: r["qty"] for r in db.rows(stock_sql, args)}
    fit = by_condition.get("fit", ledger.ZERO)
    damaged = by_condition.get("damaged", ledger.ZERO)
    on_hand = fit + damaged
    outstanding = db.value(loan_sql, args)
    return {
        "itemId": item["id"],
        "baseUnit": item["base_unit"],
        "fit": decimal(fit),
        "damaged": decimal(damaged),
        "onHand": decimal(on_hand),
        "outstanding": decimal(outstanding),
        "accounted": decimal(on_hand + outstanding),
    }


def _cutoff(raw: dict, now: datetime) -> tuple[datetime, bool]:
    at = raw["asOf"]
    return (parse_instant(at), True) if at is not None else (now, False)


def fefo(access: Access, raw: dict, now: datetime) -> dict:
    item = _item(access, raw["itemId"])
    scoped = access.scoped_leaves(raw["placeId"])
    at, historical = _cutoff(raw, now)
    rows = _rows(scoped, {"itemId": item["id"], "condition": "fit"}, at, historical=historical, fefo=True)
    return {"rows": [format_holding(r) for r in rows]}


def losses(access: Access, raw: dict, now: datetime) -> dict:
    scoped = access.scoped_leaves(raw["placeId"])
    at, _ = _cutoff(raw, now)
    results = db.rows(
        """
        WITH effects AS (
          SELECT d.event_id,d.line_no,d.allocation_no,x.source_place_id AS origin,
                 -d.qty AS qty,'loan' AS kind
          FROM loan_delta d JOIN loan_allocation x ON x.id = d.loan_allocation_id WHERE d.outcome = 'lost'
            AND x.source_place_id = ANY(%s::uuid[])
          UNION ALL
          SELECT d.event_id,d.line_no,d.allocation_no,h.place_id,-d.qty,'physical'
          FROM stock_delta d JOIN holding h ON h.id = d.holding_id
          JOIN event_line l USING (event_id,line_no) JOIN event e ON e.id = d.event_id
          WHERE e.kind = 'issue' AND l.purpose = 'loss' AND d.qty < 0
            AND h.place_id = ANY(%s::uuid[])
        )
        SELECT f.*,a.item_id,a.lot_id,a.tracked_unit_id FROM effects f
        JOIN event e ON e.id = f.event_id JOIN allocation a USING (event_id,line_no,allocation_no)
        WHERE e.effective_at <= %s
          AND NOT EXISTS (SELECT 1 FROM event r WHERE r.original_id = e.id
                          AND r.kind = 'reverse' AND r.effective_at <= %s)
        ORDER BY e.effective_at,e.id,f.line_no,f.allocation_no
        """,
        (scoped, scoped, at, at),
    )
    return {
        "rows": [
            {
                "eventId": str(row["event_id"]),
                "lineNo": row["line_no"],
                "allocationNo": row["allocation_no"],
                "origin": row["origin"],
                "itemId": row["item_id"],
                "lotId": row["lot_id"],
                "unitId": row["tracked_unit_id"],
                "qty": decimal(row["qty"]),
                "kind": row["kind"],
            }
            for row in results
        ]
    }


def loan(access: Access, event: str) -> dict:
    checkout = db.one("SELECT * FROM loan WHERE checkout_id = %s", (event,))
    if checkout is None:
        raise Error("NOT_FOUND")
    access.visible_places(event_places(event))
    allocations = db.rows(
        "SELECT x.*,a.item_id,a.lot_id,a.tracked_unit_id FROM loan_allocation x JOIN allocation a "
        "ON (a.event_id,a.line_no,a.allocation_no) = (x.checkout_id,x.line_no,x.allocation_no) "
        "WHERE x.checkout_id = %s ORDER BY x.line_no,x.allocation_no",
        (event,),
    )
    return {
        "checkoutId": event,
        "memberId": checkout["member_id"],
        "dueOn": checkout["due_on"].isoformat() if checkout["due_on"] else None,
        "allocations": [
            {
                "id": x["id"],
                "origin": x["source_place_id"],
                "itemId": x["item_id"],
                "lotId": x["lot_id"],
                "unitId": x["tracked_unit_id"],
                "lent": decimal(x["lent"]),
                "remaining": decimal(x["remaining"]),
            }
            for x in allocations
        ],
    }


def scan(access: Access, code: str) -> dict:
    matches = []
    item = db.value("SELECT item_id FROM item_code WHERE code = %s", (code,))
    if item and access.catalog_visible(item):
        matches.append({"type": "item", "id": item, "itemId": item})
    for unit in db.rows(
        "SELECT id,item_id FROM tracked_unit WHERE asset_tag = %s OR manufacturer_serial = %s ORDER BY id",
        (code, code),
    ):
        # A tagged unit can be looked up within its active custody scope. For inactive units,
        # retained intervals provide the last known scope without exposing other histories.
        place = db.value(
            """
            SELECT coalesce(h.place_id, x.source_place_id) FROM serial_presence s
            JOIN event e ON e.id = s.from_event_id LEFT JOIN holding h ON h.id = s.holding_id
            LEFT JOIN loan_allocation x ON x.id = s.loan_allocation_id
            WHERE s.tracked_unit_id = %s ORDER BY e.effective_at DESC, e.id DESC LIMIT 1
            """,
            (unit["id"],),
        )
        if (place is not None and access.mode("read", place) == "direct") or (
            place is None and access.catalog_visible(unit["item_id"])
        ):
            matches.append({"type": "unit", "id": unit["id"], "itemId": unit["item_id"]})
    if len(matches) > 1:
        raise Error("IDENTITY_CONFLICT")
    if not matches:
        raise Error("NOT_FOUND")
    return matches[0]


def get(access: Access, route: str, target: dict, filters: dict, now: datetime) -> dict:
    match route:
        case "GET /holdings":
            return holdings(access, filters, now)
        case "GET /balances":
            return balances(access, filters, now)
        case "GET /fefo":
            return fefo(access, filters, now)
        case "GET /losses":
            return losses(access, filters, now)
        case "GET /scan":
            return scan(access, filters["code"])
        case "GET /items/{id}":
            _item(access, target["id"])
            return catalog.item_result(target["id"])
        case "GET /places/{id}":
            return catalog.place_result(access, target["id"])
        case "GET /events/{E}":
            access.visible_places(event_places(target["E"]))
            return ledger.posted(target["E"])
        case "GET /loans/{E}":
            return loan(access, target["E"])
        case _:
            raise Error("NOT_FOUND")
