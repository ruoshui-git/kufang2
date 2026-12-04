"""Synthetic HTTP and PostgreSQL checks for the Laravel Rust prototype."""

import base64
from concurrent.futures import ThreadPoolExecutor
from contextlib import closing, contextmanager
import hashlib
from html import unescape
import http.client
import json
import os
import resource
import time
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, urlopen
from uuid import uuid4

from pg8000 import dbapi

URL = os.environ["KUFANG_TEST_URL"] + "/api/v1"
DSN = os.environ["KUFANG_TEST_DSN"]
NOW = "2026-10-15T16:00:00.000000Z"
COUNTS = {"assertions": 0, "allowed": 0, "denied": 0}


def query(db, sql, args=()):
    with closing(db.cursor()) as cursor:
        cursor.execute(sql, args)
        if cursor.description:
            row = cursor.fetchone()
            return tuple(row) if row is not None else None
        return None


def eq(actual, expected):
    COUNTS["assertions"] += 1
    assert actual == expected, (actual, expected)


def uid(n):
    return f"00000000-0000-4000-8000-{n:012}"


def token(byte):
    return base64.urlsafe_b64encode(bytes([byte]) * 32).decode().rstrip("=")


def call(path, body=None, *, key=None, actor=10, extra=None, method=None, raw=None):
    headers = {"Accept": "application/json"}
    if actor is not None:
        headers.update(
            {
                "Cookie": f"kufang_session={token(actor)}",
                "X-CSRF-Token": token(actor + 32),
            }
        )
    if body is not None or raw is not None:
        headers.update(
            {"Content-Type": "application/json", "Idempotency-Key": key or str(uuid4())}
        )
        raw = json.dumps(body).encode() if raw is None else raw
    headers.update(extra or {})
    request = Request(URL + path, data=raw, headers=headers, method=method)
    try:
        with urlopen(request, timeout=20) as response:
            return response.status, json.load(response), response.headers
    except HTTPError as error:
        return error.code, json.load(error), error.headers


def allow(result, status=201):
    COUNTS["allowed"] += 1
    code, body, _ = result
    eq(code, status)
    eq(set(body), {"data"})
    return body["data"]


def deny(result, status, code, field=None):
    COUNTS["denied"] += 1
    eq(result[:2], (status, {"error": {"code": code, "field": field}}))


def at(**changes):
    return {"effectiveAt": None, **changes}


def key(place, item=3, condition="fit", lot=None, unit=None):
    return {
        "placeId": uid(place),
        "itemId": uid(item),
        "condition": condition,
        "lotId": uid(lot) if lot is not None else None,
        "unitId": uid(unit) if unit is not None else None,
    }


def line(
    qty="1",
    *,
    item=3,
    entry="ea",
    base=None,
    lot=None,
    unit=None,
    sources=None,
    **extra,
):
    allocation = {"qty": base or qty}
    if lot is not None:
        allocation["lotId"] = uid(lot)
    if unit is not None:
        allocation["unitId"] = uid(unit)
    if sources is not None:
        allocation["damageFrom"] = sources
    return {
        "itemId": uid(item),
        "qty": qty,
        "entryUnit": entry,
        "allocations": [allocation],
        **extra,
    }


def receipt(qty="1", place=1, **changes):
    return at(lines=[line(qty, to=uid(place), **changes)])


def issue(qty="1", place=1, *, purpose="distribution", condition="fit", **changes):
    return at(
        purpose=purpose,
        lines=[line(qty, **{"from": uid(place), "condition": condition, **changes})],
    )


def transfer(qty="1", source=1, dest=2, **changes):
    return at(
        lines=[
            line(
                qty,
                **{"from": uid(source), "to": uid(dest), "condition": "fit", **changes},
            )
        ]
    )


def as_of(path, **params):
    return path + "?" + urlencode(params)


def balance(place, item=3, **params):
    return allow(
        call(as_of("/balances", placeId=uid(place), itemId=uid(item), **params)), 200
    )


def state(db):
    return query(
        db,
        """
        SELECT (SELECT count(*) FROM event), (SELECT count(*) FROM stock_delta),
               (SELECT count(*) FROM request_receipt), (SELECT count(*) FROM audit),
               (SELECT sum(revision) FROM place), (SELECT sum(qty) FROM holding),
               (SELECT count(*) FROM count_session), (SELECT count(*) FROM loan_delta)
    """,
    )


def counts_and_wire(db):
    observed = {
        "id": uid(7),
        "placeIds": [uid(2), uid(1)],
        "observedAt": "2026-10-15T12:00:00-04:00",
        "observations": [
            {"key": key(2), "qty": "2.000", "reason": "Found"},
            {"key": key(1), "qty": "-0.000"},
        ],
    }
    before = state(db)
    preview = allow(call("/counts", observed))
    eq(
        preview["reviewDigest"],
        "30ca1e34774c376007778ec590efb48ba49a63b5a0e8774605e8193ecaf642ec",
    )
    eq(preview["observedAt"], NOW)
    eq([r["baseline"] for r in preview["rows"]], ["0", "2"])
    deny(
        call("/counts/" + uid(7) + "/confirm", {"reviewDigest": "a" * 64}),
        409,
        "REVIEW_REQUIRED",
        "/reviewDigest",
    )
    confirmed = allow(
        call(
            "/counts/" + uid(7) + "/confirm", {"reviewDigest": preview["reviewDigest"]}
        )
    )
    eq(confirmed["lineCount"], 0)
    eq(confirmed["placeIds"], [uid(1), uid(2)])
    eq(state(db)[1], before[1])
    historical = receipt()
    historical["effectiveAt"] = "2026-10-15T15:59:59.999999Z"
    deny(call("/receipts", historical), 409, "COUNT_BOUNDARY")
    wire_key = str(uuid4())
    historical["effectiveAt"] = "2026-10-15T16:05:00.000001Z"
    deny(call("/receipts", historical, key=wire_key), 422, "INVALID_TIME")
    historical["effectiveAt"] = "2026-10-15T16:05:00Z"
    eq(allow(call("/receipts", historical, key=wire_key))["effectiveAt"], NOW)

    before = state(db)
    failed_key = str(uuid4())
    deny(
        call("/receipts", {**receipt(), "note": "before\0after"}, key=failed_key),
        422,
        "INVALID_FIELD",
        "/note",
    )
    deny(
        call("/receipts", receipt(entry="e\0a"), key=failed_key),
        422,
        "INVALID_FIELD",
        "/lines/0/entryUnit",
    )
    deny(
        call("/receipts", {**receipt(), "a\0/~": "text"}, key=failed_key),
        422,
        "INVALID_FIELD",
        "/a\0~1~0",
    )
    deny(
        call("/receipts", {**receipt(entry="e\0a"), "note": "\0"}, key=failed_key),
        422,
        "INVALID_FIELD",
        "/lines/0/entryUnit",
    )
    deny(call("/holdings?q=%00"), 422, "INVALID_FIELD", "/q")
    deny(call("/holdings?q=%00&asOf=invalid"), 422, "INVALID_FIELD", "/asOf")
    deny(call("/holdings?q=%FF"), 422, "INVALID_FIELD", "/q")
    deny(call("/scan?code=F%00"), 422, "INVALID_FIELD", "/code")
    deny(
        call("/transfers", transfer(dest=1), key=failed_key),
        422,
        "INVALID_FIELD",
        "/lines/0/to",
    )
    deny(
        call(
            "/receipts",
            raw=b'{"effectiveAt":null,"note":"a","note":"b","lines":[]}',
            key=failed_key,
        ),
        400,
        "BAD_JSON",
    )
    deny(call("/receipts", raw=b'{"note":"\\ud800"}', key=failed_key), 400, "BAD_JSON")
    deny(
        call("/receipts", receipt("01", item=80), key=failed_key),
        422,
        "INVALID_FIELD",
        "/lines/0/allocations/0/qty",
    )
    deny(call("/receipts", receipt(), actor=None), 401, "UNAUTHENTICATED")
    deny(call("/receipts", receipt(), extra={"X-CSRF-Token": token(97)}), 403, "CSRF")
    deny(
        call("/receipts", receipt(), extra={"Content-Type": "text/plain"}),
        415,
        "UNSUPPORTED_MEDIA",
    )
    eq(state(db), before)
    retained = allow(
        call("/receipts", {**receipt("3"), "note": "C0:\x01\t\n"}, key=failed_key)
    )
    eq(
        query(db, "SELECT note FROM event WHERE id=%s", [retained["eventId"]])[0],
        "C0:\x01\t\n",
    )
    # Confirm with a blank B row and an explicit observation at A, then verify
    # a same-time, net-zero transfer still invalidates the next review.
    review = allow(
        call(
            "/counts",
            {
                "id": uid(8),
                "placeIds": [uid(1), uid(2)],
                "observations": [{"key": key(1), "qty": "4"}],
            },
        )
    )
    eq([r["observed"] for r in review["rows"]], ["4", None])
    both = transfer()
    both["lines"] += transfer(source=2, dest=1)["lines"]
    allow(call("/transfers", both))
    deny(
        call(
            "/counts/" + uid(8) + "/confirm", {"reviewDigest": review["reviewDigest"]}
        ),
        409,
        "REVIEW_REQUIRED",
    )
    allow(call("/receipts", receipt(item=6, entry="lb")))
    allow(call("/issues", issue(item=6, entry="lb")))
    retained = allow(
        call(
            "/counts",
            {
                "id": uid(9),
                "placeIds": [uid(1)],
                "observations": [{"key": key(1), "qty": "4"}],
            },
        )
    )
    eq(
        [row for row in retained["rows"] if row["key"]["itemId"] == uid(6)],
        [
            {
                "key": key(1, item=6),
                "baseline": "0",
                "observed": None,
                "reason": None,
                "damageFrom": [],
            }
        ],
    )


def body_limit(db):
    target = urlsplit(URL)
    before = state(db)
    with closing(
        http.client.HTTPConnection(target.hostname, target.port, timeout=5)
    ) as conn:
        conn.putrequest("POST", target.path + "/receipts")
        conn.putheader("Content-Type", "application/json")
        conn.putheader("Content-Length", str(16 * 1024 * 1024 + 1))
        conn.putheader("Expect", "100-continue")
        conn.endheaders()
        with conn.getresponse() as response:
            deny((response.status, json.load(response), response.headers), 413, "LIMIT")
    eq(state(db), before)


def count_wire_scope(db):
    before = state(db)
    request_key = str(uuid4())
    selected = {
        "id": uid(19),
        "placeIds": [uid(1)],
        "observedAt": None,
        "observations": [{"key": key(1), "qty": "4"}, {"key": key(2), "qty": "2"}],
    }
    deny(
        call("/counts", selected, actor=11, key=request_key),
        422,
        "INVALID_FIELD",
        "/observations/1/key/placeId",
    )
    selected["observations"][1]["key"]["placeId"] = uid(98)
    deny(
        call("/counts", selected, actor=11, key=request_key),
        422,
        "INVALID_FIELD",
        "/observations/1/key/placeId",
    )
    mixed = {
        **selected,
        "placeIds": [uid(1), "malformed"],
        "observations": [{"key": key(2), "qty": "2"}, {"key": key(1), "qty": "4"}],
    }
    deny(
        call("/counts", mixed, actor=11, key=request_key),
        422,
        "INVALID_FIELD",
        "/observations/0/key/placeId",
    )
    mixed["observations"].reverse()
    deny(
        call("/counts", mixed, actor=11, key=request_key),
        422,
        "INVALID_FIELD",
        "/observations/1/key/placeId",
    )
    mixed["observations"].pop()
    deny(
        call("/counts", mixed, actor=11, key=request_key),
        422,
        "INVALID_FIELD",
        "/placeIds/1",
    )
    selected["placeIds"] = [uid(1), uid(2)]
    selected["observations"][1]["key"]["placeId"] = uid(2)
    deny(call("/counts", selected, actor=11, key=request_key), 404, "NOT_FOUND")
    eq(state(db), before)


def site_date_floor(db):
    floor = "0001-01-01T04:56:02.000000Z"
    earlier = "0001-01-01T04:56:01.999999Z"
    offset = "0001-01-01T00:00:00-04:56"
    retry = str(uuid4())
    incoming = receipt("2", 16, item=6, entry="lb")
    before = state(db)
    for time_in in (earlier, offset):
        deny(
            call("/receipts", {**incoming, "effectiveAt": time_in}, key=retry),
            422,
            "INVALID_TIME",
            "/effectiveAt",
        )
    deny(
        call(
            "/receipts",
            {**incoming, "effectiveAt": "0001-01-01T00:00:00+00:01"},
            key=retry,
        ),
        422,
        "INVALID_FIELD",
        "/effectiveAt",
    )
    deny(
        call(
            "/receipts", {**incoming, "effectiveAt": earlier, "note": "\0"}, key=retry
        ),
        422,
        "INVALID_TIME",
        "/effectiveAt",
    )
    deny(
        call("/receipts", {**incoming, "effectiveAt": earlier, "aaa": 0}, key=retry),
        422,
        "INVALID_FIELD",
        "/aaa",
    )
    deny(call(as_of("/holdings", asOf=earlier, q="\0")), 422, "INVALID_TIME", "/asOf")
    deny(
        call(as_of("/balances", itemId=uid(6), placeId=uid(16), asOf=offset)),
        422,
        "INVALID_TIME",
        "/asOf",
    )
    count = {
        "id": uid(18),
        "placeIds": [uid(16)],
        "observations": [{"key": key(16, item=6), "qty": "2"}],
    }
    deny(
        call("/counts", {**count, "observedAt": earlier}, key=retry),
        422,
        "INVALID_TIME",
        "/observedAt",
    )
    eq(state(db), before)

    result = allow(call("/receipts", {**incoming, "effectiveAt": floor}, key=retry))
    eq(result["businessDate"], "0001-01-01")
    eq(result["effectiveAt"], floor)
    eq(balance(16, 6, asOf=floor)["onHand"], "2")
    eq(balance(16, 6, asOf="9999-12-31T23:59:59.999999Z")["onHand"], "2")
    reviewed = allow(call("/counts", {**count, "observedAt": floor}, key=retry))
    eq(reviewed["observedAt"], floor)
    eq(reviewed["rows"][0]["baseline"], "2")


def holdings_and_permissions(db):
    first = str(uuid4())
    original = allow(call("/receipts", receipt("2"), key=first))
    again = call("/receipts", receipt("2.00000"), key=first)
    eq(allow(again), original)
    eq(again[2]["Idempotency-Replayed"], "true")
    deny(call("/receipts", receipt("3"), key=first), 409, "KEY_CONFLICT")
    deny(call("/transfers", transfer(), actor=12), 403, "FORBIDDEN")
    moved = allow(call("/transfers", transfer()))
    deny(call("/events/" + moved["eventId"], actor=11), 404, "NOT_FOUND")
    eq(allow(call("/events/" + moved["eventId"]), 200), moved)
    eq(balance(1)["fit"], "5")
    eq(balance(2)["fit"], "3")
    eq(balance(2, asOf="2026-10-01T00:00:00Z")["fit"], "2")
    page = allow(call("/holdings?limit=1"), 200)
    eq(len(page["rows"]), 1)
    eq(bool(page["nextCursor"]), True)
    page2 = allow(call(as_of("/holdings", limit=2, cursor=page["nextCursor"])), 200)
    eq(page2["rows"][0]["holdingId"] != page["rows"][0]["holdingId"], True)
    deny(
        call(as_of("/holdings", cursor=page["nextCursor"], q="fixture")),
        422,
        "INVALID_FIELD",
        "/cursor",
    )
    deny(
        call(as_of("/holdings", cursor=page["nextCursor"]), actor=11),
        422,
        "INVALID_FIELD",
        "/cursor",
    )
    eq(len(allow(call("/holdings?q=F%49XTURE"), 200)["rows"]), 2)
    eq(allow(call("/holdings?q=%25"), 200)["rows"], [])
    old_key = str(uuid4())
    saved = allow(call("/receipts", receipt(), actor=12, key=old_key))
    hidden = str(uuid4())
    allow(call("/receipts", receipt(place=2), actor=12, key=hidden))
    grants = {
        "accountId": uid(12),
        "grants": [{"name": "read", "placeId": uid(1), "mode": "direct"}],
    }
    allow(call("/admin/grants", grants, method="PUT"), 200)
    eq(allow(call("/receipts", receipt(), actor=12, key=old_key)), saved)
    deny(call("/receipts", receipt(), actor=12, key=hidden), 404, "NOT_FOUND")
    deny(call("/receipts", receipt(place=2), actor=12, key=old_key), 404, "NOT_FOUND")
    deny(call("/receipts", receipt(), actor=12), 403, "FORBIDDEN")
    grants["grants"].append({"name": "adjust", "placeId": uid(1), "mode": "approval"})
    allow(call("/admin/grants", grants, method="PUT"), 200)
    deny(call("/issues", issue(purpose="loss"), actor=12), 409, "APPROVAL_REQUIRED")
    invalid = {
        "accountId": uid(12),
        "grants": [{"name": "transfer", "placeId": uid(1), "mode": "approval"}],
    }
    deny(
        call("/admin/grants", invalid, method="PUT"),
        422,
        "INVALID_FIELD",
        "/grants/0/mode",
    )

    deny(
        call(
            "/places/" + uid(1) + "/retire", {"expectedRevision": balance_revision(1)}
        ),
        409,
        "REFERENCE_IN_USE",
    )
    eq(query(db, "SELECT current_setting('server_version')")[0].split()[0], "18.7")


def balance_revision(place):
    return allow(call("/places/" + uid(place)), 200)["revision"]


def damage_and_expiry(db):
    damaged = allow(
        call("/damage", at(lines=[line("2", **{"from": uid(1), "to": uid(1)})]))
    )
    origin = query(
        db,
        "SELECT id FROM stock_delta WHERE event_id=%s AND qty>0",
        [damaged["eventId"]],
    )[0]
    bad = at(
        lines=[
            line(
                "1",
                sources=[{"deltaId": str(origin), "qty": "2"}],
                **{"from": uid(1), "to": uid(1)},
            )
        ]
    )
    deny(
        call("/repairs", bad),
        422,
        "ALLOCATION_MISMATCH",
        "/lines/0/allocations/0/damageFrom",
    )
    repair = at(
        lines=[
            line(
                "1",
                sources=[{"deltaId": str(origin), "qty": "1.0"}],
                **{"from": uid(1), "to": uid(1)},
            )
        ]
    )
    repaired = allow(call("/repairs", repair))
    eq(balance(1)["damaged"], "1")
    reversed_repair = allow(
        call(
            "/events/" + repaired["eventId"] + "/corrections",
            at(mode="reverse", reason="Synthetic reversal"),
        )
    )
    eq(balance(1)["damaged"], "2")
    eq(
        query(
            db,
            """SELECT du.qty,du.reverses_debit_id IS NOT NULL FROM damage_use du
        JOIN stock_delta sd ON sd.id=du.effect_id WHERE sd.event_id=%s""",
            [reversed_repair["eventId"]],
        ),
        (-1, True),
    )
    deny(
        call(
            "/events/" + repaired["eventId"] + "/corrections",
            at(mode="reverse", reason="Again"),
        ),
        409,
        "ALREADY_COMPENSATED",
    )
    expired = allow(call("/receipts", receipt("2", item=5, lot=26)))
    eq(expired["expiredLotIds"], [uid(26)])
    before = state(db)
    deny(
        call(
            "/issues",
            issue("1", item=5, lot=26, sources=[{"deltaId": str(origin), "qty": "1"}]),
        ),
        422,
        "ALLOCATION_MISMATCH",
        "/lines/0/allocations/0/damageFrom",
    )
    eq(state(db), before)
    deny(
        call("/issues", issue("3", item=5, lot=26)),
        409,
        "EXPIRED_CONFIRMATION_REQUIRED",
        "/lines/0/confirmExpired",
    )
    deny(
        call("/issues", issue("3", item=5, lot=26, confirmExpired=True)),
        409,
        "INSUFFICIENT_STOCK",
        "/lines/0",
    )
    eq(allow(call(as_of("/fefo", placeId=uid(1), itemId=uid(5))), 200)["rows"], [])
    allow(call("/issues", issue("1", item=5, lot=26, confirmExpired=True)))
    fractional = receipt("2.000000", item=6, entry="box", base="2.500000")
    allow(call("/receipts", fractional))
    eq(balance(1, 6)["fit"], "2.5")


def entry_unit_scale(db):
    request_key = str(uuid4())
    before = state(db)
    deny(
        call("/receipts", receipt("1.5", 2, entry="box", base="3"), key=request_key),
        422,
        "UNREPRESENTABLE_QTY",
        "/lines/0/qty",
    )
    eq(state(db), before)
    received = allow(
        call("/receipts", receipt("2.000", 2, entry="box", base="4"), key=request_key)
    )
    eq(
        query(
            db,
            "SELECT entry_unit,entered_qty,factor,base_qty FROM event_line WHERE event_id=%s",
            [received["eventId"]],
        ),
        ("box", 2, 2, 4),
    )


def damage_source_fields(db):
    first = allow(
        call("/damage", at(lines=[line("2", **{"from": uid(1), "to": uid(1)})]))
    )
    qty = "SELECT id FROM stock_delta WHERE event_id=%s AND qty>0"
    first_id = str(query(db, qty, [first["eventId"]])[0])
    one = {"deltaId": first_id, "qty": "1"}
    allow(
        call(
            "/repairs",
            at(lines=[line(sources=[one], **{"from": uid(1), "to": uid(1)})]),
        )
    )
    second = allow(call("/damage", at(lines=[line(**{"from": uid(1), "to": uid(1)})])))
    second_id = str(query(db, qty, [second["eventId"]])[0])
    two = {"deltaId": second_id, "qty": "1"}
    pair = [{"deltaId": second_id, "qty": "1"}, {"deltaId": first_id, "qty": "2"}]
    before = state(db)
    request_key = str(uuid4())
    deny(
        call(
            "/repairs",
            at(lines=[line("3", sources=pair, **{"from": uid(1), "to": uid(1)})]),
            key=request_key,
        ),
        409,
        "DEPENDENCY",
        "/lines/0/allocations/0/damageFrom/1",
    )
    deny(
        call(
            "/repairs",
            at(
                lines=[
                    line(
                        sources=[{"deltaId": "9223372036854775806", "qty": "1"}],
                        **{"from": uid(1), "to": uid(1)},
                    )
                ]
            ),
            key=request_key,
        ),
        404,
        "NOT_FOUND",
    )
    deny(
        call("/issues", issue(sources=[one])),
        422,
        "ALLOCATION_MISMATCH",
        "/lines/0/allocations/0/damageFrom",
    )
    correction = at(
        mode="adjust",
        reason="Synthetic allocation",
        adjustments=[
            {"key": key(1, condition="damaged"), "delta": "-2", "damageFrom": [one]}
        ],
    )
    deny(
        call("/events/" + first["eventId"] + "/corrections", correction),
        422,
        "ALLOCATION_MISMATCH",
        "/adjustments/0/damageFrom",
    )
    eq(state(db), before)
    allow(
        call(
            "/repairs",
            at(lines=[line("2", sources=[two, one], **{"from": uid(1), "to": uid(1)})]),
            key=request_key,
        )
    )

    receive = receipt("2", place=16, item=6, entry="lb")
    allow(call("/receipts", receive | {"effectiveAt": "2026-10-15T15:00:00Z"}))
    loss = at(
        effectiveAt="2026-10-15T15:30:00Z",
        lines=[line("2", item=6, entry="lb", **{"from": uid(16), "to": uid(16)})],
    )
    damaged = allow(call("/damage", loss))
    source = str(query(db, qty, [damaged["eventId"]])[0])
    repair = at(
        effectiveAt="2026-10-15T15:40:00Z",
        lines=[
            line(
                item=6,
                entry="lb",
                sources=[{"deltaId": source, "qty": "1"}],
                **{"from": uid(16), "to": uid(16)},
            )
        ],
    )
    repaired = allow(call("/repairs", repair))
    allow(
        call(
            "/events/" + repaired["eventId"] + "/corrections",
            at(
                effectiveAt="2026-10-15T15:50:00Z",
                mode="reverse",
                reason="Synthetic reversal",
            ),
        )
    )
    backdated = at(
        effectiveAt="2026-10-15T15:35:00Z",
        lines=[
            line(
                "2",
                item=6,
                entry="lb",
                sources=[{"deltaId": source, "qty": "2"}],
                **{"from": uid(16), "to": uid(16)},
            )
        ],
    )
    before = state(db)
    deny(call("/repairs", backdated), 409, "DEPENDENCY")
    eq(state(db), before)


def custody(db):
    allow(call("/receipts", receipt(item=4, unit=24)))
    loan_id = uid(40)
    checkout = at(
        memberId=uid(30),
        dueOn="2026-11-01",
        lines=[
            line(item=4, unit=24, **{"from": uid(1), "loanAllocationIds": [loan_id]})
        ],
    )
    lent = allow(call("/loans", checkout))
    loan_path = "/loans/" + lent["eventId"]
    eq(allow(call(loan_path), 200)["dueOn"], "2026-11-01")
    eq(balance(1, 4)["outstanding"], "1")
    on_loan = {
        "id": uid(54),
        "placeIds": [uid(1)],
        "observedAt": None,
        "observations": [{"key": key(1, item=4, unit=24), "qty": "1"}],
    }
    before = state(db)
    deny(call("/counts", on_loan), 409, "DEPENDENCY", "/observations/0")
    eq(state(db), before)

    wrong = at(
        lines=[
            {
                "loanAllocationId": loan_id,
                "memberId": uid(31),
                "qty": "1",
                "unitId": uid(24),
                "outcome": "lost",
            }
        ]
    )
    deny(call("/settlements", wrong), 409, "DEPENDENCY", "/lines/0")
    wrong["lines"][0]["memberId"] = uid(30)
    lost = allow(call("/settlements", wrong))
    eq(allow(call(loan_path), 200)["allocations"][0]["remaining"], "0")
    before = state(db)
    deny(call("/counts", on_loan), 409, "DEPENDENCY", "/observations/0")
    eq(state(db), before)

    discovery = at(
        unitId=uid(24),
        sourceEventId=lost["eventId"],
        loanAllocationId=loan_id,
        fromState="lost",
        to=uid(2),
        condition="damaged",
        reason="Synthetic discovery",
    )
    before = state(db)
    recovery_key = str(uuid4())
    for bad_ref in (
        {"sourceEventId": "9223372036854775806"},
        {"loanAllocationId": uid(81)},
        {"unitId": uid(81)},
    ):
        deny(
            call("/custody-recoveries", discovery | bad_ref, key=recovery_key),
            404,
            "NOT_FOUND",
        )
    deny(
        call(
            "/custody-recoveries",
            discovery | {"fromState": "on_loan"},
            key=recovery_key,
        ),
        409,
        "DEPENDENCY",
    )
    eq(state(db), before)
    found = allow(call("/custody-recoveries", discovery, key=recovery_key))
    eq(found["originalId"], lost["eventId"])
    deny(call("/custody-recoveries", discovery), 409, "DEPENDENCY")
    reversal = allow(
        call(
            "/events/" + found["eventId"] + "/corrections",
            at(mode="reverse", reason="Wrong observation"),
        )
    )
    discovery["sourceEventId"] = reversal["eventId"]
    recovery = allow(call("/custody-recoveries", discovery))
    eq(recovery["originalId"], reversal["eventId"])
    eq(balance(2, 4)["damaged"], "1")
    losses = allow(call(as_of("/losses", placeId=uid(1))), 200)["rows"]
    eq(
        [(row["eventId"], row["kind"], row["qty"]) for row in losses],
        [(lost["eventId"], "loan", "1")],
    )
    eq(
        query(
            db,
            "SELECT count(*) FROM serial_presence WHERE tracked_unit_id=%s AND to_event_id IS NULL",
            [uid(24)],
        )[0],
        1,
    )


def prefixes_and_more_custody(db):
    # Current sufficient stock does not justify a negative earlier prefix.
    allow(call("/receipts", receipt("4", 16, item=5, lot=26)))
    too_early = issue("1", place=16, item=5, lot=26, confirmExpired=True)
    too_early["effectiveAt"] = "2026-10-15T15:00:00Z"
    snapshot = state(db)
    deny(call("/issues", too_early), 409, "NEGATIVE_PREFIX")
    eq(state(db), snapshot)

    for member, loan_id in ((30, 41), (31, 42)):
        checkout = at(
            memberId=uid(member),
            lines=[
                line(
                    "2",
                    item=5,
                    lot=26,
                    **{"from": uid(16), "loanAllocationIds": [uid(loan_id)]},
                )
            ],
        )
        allow(call("/loans", checkout))
    returned = {
        "loanAllocationId": uid(41),
        "memberId": uid(30),
        "qty": "1",
        "lotId": uid(26),
        "outcome": "returned",
        "to": uid(16),
    }
    lost = {
        "loanAllocationId": uid(42),
        "memberId": uid(31),
        "qty": "1",
        "lotId": uid(26),
        "outcome": "lost",
    }
    backdated = at(effectiveAt="2026-10-15T15:59:59.999999Z", lines=[returned])
    deny(call("/settlements", backdated), 409, "LOAN_CHRONOLOGY", "/lines/0")
    mixed = allow(call("/settlements", at(lines=[returned, lost])))
    eq(mixed["loanAllocationIds"], [uid(41), uid(42)])
    eq(balance(16, 5)["outstanding"], "2")
    deny(
        call("/settlements", at(lines=[{**lost, "qty": "2"}])),
        409,
        "LOAN_REMAINDER",
        "/lines/0",
    )
    before = state(db)
    deny(
        call("/settlements", at(lines=[lost, lost])), 409, "LOAN_REMAINDER", "/lines/1"
    )
    eq(state(db), before)
    allow(call("/settlements", at(lines=[{**returned, "outcome": "damaged"}])))
    eq(balance(16, 5)["damaged"], "1")

    allow(call("/receipts", receipt(place=16, item=4, unit=25)))
    physical = allow(call("/issues", issue(place=16, item=4, unit=25, purpose="loss")))
    discovery = at(
        unitId=uid(25),
        sourceEventId=physical["eventId"],
        fromState="lost",
        to=uid(1),
        condition="fit",
        reason="Synthetic physical recovery",
    )
    recovered = allow(call("/custody-recoveries", discovery))
    eq(recovered["placeIds"], [uid(1), uid(16)])
    eq(
        query(
            db,
            """SELECT h.place_id::text,h.tracked_unit_id::text,h.condition,d.qty
            FROM stock_delta d JOIN holding h ON h.id=d.holding_id
            WHERE d.event_id=%s""",
            [recovered["eventId"]],
        ),
        (uid(1), uid(25), "fit", 1),
    )
    losses = allow(call(as_of("/losses", placeId=uid(16))), 200)["rows"]
    eq(
        [(row["eventId"], row["kind"]) for row in losses],
        [(mixed["eventId"], "loan"), (physical["eventId"], "physical")],
    )
    original = allow(
        call("/issues", issue("1", place=16, item=6, entry="lb", purpose="loss"))
    )
    allow(
        call(
            "/events/" + original["eventId"] + "/corrections",
            at(mode="reverse", reason="Undo synthetic loss"),
        )
    )
    eq(
        [
            row["eventId"]
            for row in allow(call(as_of("/losses", placeId=uid(16))), 200)["rows"]
        ],
        [mixed["eventId"], physical["eventId"]],
    )


def rediscovery_after_reversal(db):
    a, b, c = 1, 2, 16
    item = {
        "id": uid(78),
        "code": "REDISCOVERY-ITEM",
        "aliases": [],
        "name": "Synthetic rediscovery item",
        "description": "",
        "baseUnit": "ea",
        "tracking": "serial",
        "isSet": False,
        "conversions": [],
    }
    allow(call("/items", item))
    allow(
        call(
            "/units/tracked",
            {"id": uid(79), "itemId": uid(78), "assetTag": "REDISCOVERY"},
        )
    )
    allow(call("/receipts", receipt(place=a, item=78, unit=79)))
    loss = allow(call("/issues", issue(place=a, item=78, unit=79, purpose="loss")))
    recovery = at(
        unitId=uid(79),
        sourceEventId=loss["eventId"],
        fromState="lost",
        to=uid(b),
        condition="fit",
        reason="Synthetic rediscovery",
    )
    found = allow(call("/custody-recoveries", recovery))
    reversal = allow(
        call(
            "/events/" + found["eventId"] + "/corrections",
            at(mode="reverse", reason="Synthetic reversal"),
        )
    )
    eq(allow(call("/scan?code=REDISCOVERY", actor=11), 200)["id"], uid(79))

    for place, clock in ((a, "16:01"), (b, "16:03")):
        identity = str(uuid4())
        hook = {"X-P3A-Clock": f"2026-10-15T{clock}:00.000000Z"}
        count = allow(
            call(
                "/counts",
                {
                    "id": identity,
                    "placeIds": [uid(place)],
                    "observations": [{"key": key(place, item=78, unit=79), "qty": "0"}],
                },
                extra=hook,
            )
        )
        allow(
            call(
                "/counts/" + identity + "/confirm",
                {"reviewDigest": count["reviewDigest"]},
                extra=hook,
            )
        )
    recovery.update(sourceEventId=reversal["eventId"], to=uid(c))
    request_key = str(uuid4())
    deny(call("/custody-recoveries", recovery, key=request_key), 409, "COUNT_BOUNDARY")
    query(
        db,
        "INSERT INTO capability VALUES (%s,'recover_custody',%s,'deny')",
        [uid(10), uid(b)],
    )
    query(db, "UPDATE item SET retired=true WHERE id=%s", [uid(78)])
    query(db, "BEGIN")
    try:
        query(db, "SELECT id FROM place WHERE id=%s FOR UPDATE", [uid(b)])
        posted = allow(
            call(
                "/custody-recoveries",
                recovery,
                key=request_key,
                extra={"X-P3A-Clock": "2026-10-15T16:02:00.000000Z"},
            )
        )
    finally:
        query(db, "ROLLBACK")
    eq(posted["placeIds"], [uid(a), uid(c)])
    eq(
        query(
            db,
            "SELECT array_agg(place_id::text ORDER BY place_id) FROM event_place WHERE event_id=%s",
            [posted["eventId"]],
        ),
        ([uid(a), uid(c)],),
    )
    deny(
        call("/receipts", receipt(place=c, item=78, unit=79, entry="unknown")),
        422,
        "UNREPRESENTABLE_QTY",
        "/lines/0/entryUnit",
    )
    deny(
        call("/receipts", receipt(place=c, item=78, unit=79)),
        409,
        "DEPENDENCY",
        "/lines/0/itemId",
    )


def serial_count_custody(db):
    for serial in (27, 28, 29, 32):
        allow(
            call(
                "/units/tracked",
                {
                    "id": uid(serial),
                    "itemId": uid(4),
                    "assetTag": f"SYN-ASSET-{serial}",
                },
            )
        )
    for serial in (27, 28):
        allow(call("/receipts", receipt(item=4, unit=serial)))
    body = {
        "id": uid(50),
        "placeIds": [uid(2), uid(1)],
        "observations": [
            {"key": key(2, item=4, unit=28), "qty": "1"},
            {"key": key(1, item=4, unit=27), "qty": "0"},
            {"key": key(2, item=4, unit=27), "qty": "1"},
        ],
    }
    request_key = str(uuid4())
    before = state(db)
    deny(call("/counts", body, key=request_key), 409, "DEPENDENCY", "/observations/2")
    eq(state(db), before)
    condition_mismatch = {
        **body,
        "observations": [
            {"key": key(1, item=4, unit=28), "qty": "0"},
            {"key": key(1, item=4, condition="damaged", unit=28), "qty": "1"},
        ],
    }
    deny(
        call("/counts", condition_mismatch, key=request_key),
        409,
        "DEPENDENCY",
        "/observations/1",
    )
    eq(state(db), before)
    body["observations"] = [
        {"key": key(1, item=4, unit=27), "qty": "0"},
        {"key": key(1, item=4, unit=28), "qty": "1"},
    ]
    reviewed = allow(call("/counts", body, key=request_key))
    counted = allow(
        call(
            "/counts/" + uid(50) + "/confirm",
            {"reviewDigest": reviewed["reviewDigest"]},
        )
    )
    eq(counted["lineCount"], 1)
    eq(balance(1, 4)["fit"], "2")

    new = {
        "id": uid(51),
        "placeIds": [uid(2)],
        "observedAt": None,
        "observations": [{"key": key(2, item=4, unit=29), "qty": "1"}],
    }
    reviewed = allow(call("/counts", new))
    eq(
        allow(
            call(
                "/counts/" + uid(51) + "/confirm",
                {"reviewDigest": reviewed["reviewDigest"]},
            )
        )["lineCount"],
        1,
    )
    concurrent = {
        "id": uid(52),
        "placeIds": [uid(2)],
        "observedAt": None,
        "observations": [{"key": key(2, item=4, unit=32), "qty": "1"}],
    }
    pending = allow(call("/counts", concurrent))
    allow(call("/receipts", receipt(place=1, item=4, unit=32)))
    before = state(db)
    deny(
        call(
            "/counts/" + uid(52) + "/confirm", {"reviewDigest": pending["reviewDigest"]}
        ),
        409,
        "DEPENDENCY",
    )
    eq(state(db), before)
    eq(query(db, "SELECT event_id FROM count_session WHERE id=%s", [uid(52)]), (None,))

    matched = {
        "id": uid(53),
        "placeIds": [uid(1)],
        "observations": [{"key": key(1, item=4, unit=28), "qty": "1"}],
    }
    pending = allow(call("/counts", matched))
    path = "/counts/" + uid(53) + "/confirm"
    confirm = {"reviewDigest": pending["reviewDigest"]}
    confirm_key = str(uuid4())
    before = state(db)
    flip_condition = (
        "UPDATE holding SET condition=%s WHERE tracked_unit_id=%s AND qty=1"
    )
    # Simulate a current-key mismatch that the selected-place revision cannot catch.
    query(db, flip_condition, ["damaged", uid(28)])
    try:
        deny(call(path, confirm, key=confirm_key), 409, "DEPENDENCY")
        eq(state(db), before)
        eq(
            query(db, "SELECT event_id FROM count_session WHERE id=%s", [uid(53)]),
            (None,),
        )
    finally:
        query(db, flip_condition, ["fit", uid(28)])
    eq(allow(call(path, confirm, key=confirm_key))["lineCount"], 0)


def opening_and_catalog(db):
    opened = {
        "roomId": uid(13),
        "expectedRevision": 0,
        "targets": [{"key": key(14), "qty": "7"}],
    }
    invalid = {
        **opened,
        "targets": [
            {"key": key(15), "qty": "1"},
            {"key": key(14), "qty": "1.1"},
        ],
    }
    before = state(db)
    deny(
        call("/openings/replace", invalid), 422, "UNREPRESENTABLE_QTY", "/targets/1/qty"
    )
    eq(state(db), before)
    token_key = str(uuid4())
    revision = allow(call("/openings/replace", opened, key=token_key))
    eq(revision["revision"], 1)
    deny(call("/issues", issue(place=14)), 409, "ROOM_PHASE")
    first_evidence = query(
        db,
        "SELECT before_rows,target_rows FROM opening_revision WHERE event_id=%s",
        [revision["eventId"]],
    )
    eq(first_evidence, ([], [{"key": key(14), "qty": "7"}]))
    replacement = {
        "roomId": uid(13),
        "expectedRevision": 1,
        "targets": [
            {"key": key(15, item=6, condition="damaged"), "qty": "1.2500"},
            {"key": key(14, item=6), "qty": "0.000"},
            {"key": key(15), "qty": "3.000"},
        ],
    }
    replacement_key = str(uuid4())
    second = allow(call("/openings/replace", replacement, key=replacement_key))
    eq(second["revision"], 2)
    replay = call(
        "/openings/replace",
        {**replacement, "targets": list(reversed(replacement["targets"]))},
        key=replacement_key,
    )
    eq(allow(replay), second)
    eq(replay[2]["Idempotency-Replayed"], "true")
    evidence = query(
        db,
        "SELECT before_rows,target_rows FROM opening_revision WHERE event_id=%s",
        [second["eventId"]],
    )
    eq(
        evidence,
        (
            [{"key": key(14), "qty": "7"}],
            [
                {"key": key(15), "qty": "3"},
                {"key": key(15, item=6, condition="damaged"), "qty": "1.25"},
            ],
        ),
    )
    target_json = json.dumps(evidence[1], sort_keys=True, separators=(",", ":"))
    eq(
        hashlib.sha256(target_json.encode()).hexdigest(),
        "38bd1de84b5ea263f5da2d289114b3624dc977dcad5037a67400dd981c05c1d2",
    )
    go = allow(call("/rooms/" + uid(13) + "/go-live", {"expectedRevision": 2}), 200)
    eq(go["phase"], "live")
    eq(balance(14)["fit"], "0")
    eq(balance(15)["fit"], "3")
    eq(allow(call("/openings/replace", opened, key=token_key)), revision)
    deny(call("/openings/replace", opened), 409, "STALE_VERSION")
    deny(
        call("/openings/replace", {**opened, "expectedRevision": go["revision"]}),
        409,
        "ROOM_PHASE",
    )
    ret = allow(
        call(
            "/places/" + uid(14) + "/retire", {"expectedRevision": balance_revision(14)}
        ),
        200,
    )
    eq(ret["retired"], True)
    deny(call("/receipts", receipt(place=14)), 409, "PLACE_INELIGIBLE")
    new = {
        "id": uid(33),
        "code": "OLD",
        "aliases": ["ZETA", "ALPHA"],
        "name": "Synthetic catalog",
        "description": "",
        "baseUnit": "ea",
        "tracking": "none",
        "isSet": False,
        "conversions": [],
    }
    eq(allow(call("/items", new))["aliases"], ["ALPHA", "ZETA"])
    update = {k: v for k, v in new.items() if k != "id"}
    del update["aliases"]
    update.update(code="NEW", retired=False, expectedVersion=1)
    item = allow(call("/items/" + uid(33), update, method="PUT"), 200)
    eq(item["aliases"], ["ALPHA", "OLD", "ZETA"])
    eq(allow(call("/scan?code=OLD"), 200)["id"], uid(33))
    deny(call("/items/" + uid(33), update, method="PUT"), 409, "STALE_VERSION")


def empty_opening_scope(db):
    opening = allow(
        call(
            "/openings/replace",
            {"roomId": uid(17), "expectedRevision": 0, "targets": []},
        )
    )
    original_path = "/events/" + opening["eventId"]
    correction_path = original_path + "/corrections"
    provenance = at(mode="provenance", reason="Synthetic empty opening evidence")
    eq(
        query(
            db,
            "SELECT place_id::text FROM event_place WHERE event_id=%s",
            [opening["eventId"]],
        ),
        (uid(17),),
    )
    eq(allow(call(original_path), 200)["placeIds"], [uid(17)])
    deny(call(original_path, actor=11), 404, "NOT_FOUND")
    deny(call(correction_path, provenance, actor=11), 404, "NOT_FOUND")

    room_read = {"name": "read", "placeId": uid(17), "mode": "direct"}
    room_correct = {"name": "correct", "placeId": uid(17), "mode": "direct"}
    global_deny = {"name": "correct", "placeId": None, "mode": "deny"}
    visible = [
        {"name": "read", "placeId": uid(1), "mode": "direct"},
        {"name": "read", "placeId": uid(2), "mode": "direct"},
    ]
    grants = {"accountId": uid(12), "grants": [*visible, room_read, global_deny]}
    allow(call("/admin/grants", grants, method="PUT"), 200)
    eq(allow(call(original_path, actor=12), 200)["eventId"], opening["eventId"])
    request_key = str(uuid4())
    before = state(db)
    deny(call(correction_path, provenance, actor=12, key=request_key), 403, "FORBIDDEN")
    eq(state(db), before)
    grants["grants"].append(room_correct)
    allow(call("/admin/grants", grants, method="PUT"), 200)
    deny(
        call(correction_path, provenance, actor=12, key=request_key), 409, "ROOM_PHASE"
    )
    live = allow(
        call(f"/rooms/{uid(17)}/go-live", {"expectedRevision": opening["revision"]}),
        200,
    )
    eq(live["phase"], "live")
    saved = allow(call(correction_path, provenance, actor=12, key=request_key))
    eq(saved["originalId"], opening["eventId"])
    eq(saved["placeIds"], [uid(17)])
    eq(
        query(
            db,
            "SELECT place_id::text FROM event_place WHERE event_id=%s",
            [saved["eventId"]],
        ),
        (uid(17),),
    )
    provenance_path = "/events/" + saved["eventId"]
    eq(allow(call(provenance_path, actor=12), 200), saved)
    deny(call(provenance_path, actor=11), 404, "NOT_FOUND")

    replacement = receipt() | {"replacesCorrectionId": saved["eventId"]}
    grants["grants"].append({"name": "receipt", "placeId": uid(1), "mode": "direct"})
    allow(call("/admin/grants", grants, method="PUT"), 200)
    deny(call("/receipts", replacement, actor=12), 409, "DEPENDENCY")
    grants["grants"].remove(room_read)
    allow(call("/admin/grants", grants, method="PUT"), 200)
    before = state(db)
    deny(call(provenance_path, actor=12), 404, "NOT_FOUND")
    deny(call(provenance_path + "/corrections", provenance, actor=12), 404, "NOT_FOUND")
    deny(call("/receipts", replacement, actor=12), 404, "NOT_FOUND")
    deny(
        call("/events/1/corrections", provenance, actor=12, key=request_key),
        404,
        "NOT_FOUND",
    )
    eq(state(db), before)


def scan_custody(db):
    grants = {
        "accountId": uid(12),
        "grants": [
            {"name": "read", "placeId": uid(1), "mode": "direct"},
            {"name": "catalog_read", "placeId": None, "mode": "direct"},
            {"name": "recover_custody", "placeId": None, "mode": "direct"},
        ],
    }
    allow(call("/admin/grants", grants, method="PUT"), 200)
    allow(call("/receipts", receipt(place=2, item=33)))
    eq(
        allow(call("/scan?code=OLD", actor=12), 200),
        {"type": "item", "id": uid(33), "itemId": uid(33)},
    )
    deny(call("/scan?code=OLD", actor=11), 404, "NOT_FOUND")

    for serial, manufacturer in ((55, "SYN-DUAL"), (56, "SYN-DUAL"), (57, None)):
        allow(
            call(
                "/units/tracked",
                {
                    "id": uid(serial),
                    "itemId": uid(4),
                    "assetTag": f"SYN-SCAN-{serial}",
                    "manufacturerSerial": manufacturer,
                },
            )
        )
    eq(allow(call("/scan?code=SYN-SCAN-57", actor=12), 200)["id"], uid(57))
    deny(call("/scan?code=SYN-SCAN-57", actor=11), 404, "NOT_FOUND")
    allow(call("/receipts", receipt(place=1, item=4, unit=55)))
    allow(call("/receipts", receipt(place=2, item=4, unit=56)))
    eq(allow(call("/scan?code=SYN-DUAL", actor=12), 200)["id"], uid(55))
    deny(call("/scan?code=SYN-DUAL"), 409, "IDENTITY_CONFLICT")
    deny(call("/scan?code=SYN-SCAN-56", actor=12), 404, "NOT_FOUND")
    loan_id = uid(58)
    allow(
        call(
            "/loans",
            at(
                memberId=uid(30),
                lines=[
                    line(
                        item=4,
                        unit=56,
                        **{"from": uid(2), "loanAllocationIds": [loan_id]},
                    )
                ],
            ),
        )
    )
    deny(call("/scan?code=SYN-SCAN-56", actor=12), 404, "NOT_FOUND")
    eq(allow(call("/scan?code=SYN-SCAN-56"), 200)["id"], uid(56))
    lost = allow(
        call(
            "/settlements",
            at(
                lines=[
                    {
                        "loanAllocationId": loan_id,
                        "memberId": uid(30),
                        "qty": "1",
                        "unitId": uid(56),
                        "outcome": "lost",
                    }
                ]
            ),
        )
    )
    deny(call("/scan?code=SYN-SCAN-56", actor=12), 404, "NOT_FOUND")
    discovery = at(
        unitId=uid(56),
        sourceEventId=lost["eventId"],
        loanAllocationId=loan_id,
        fromState="lost",
        to=uid(1),
        condition="fit",
        reason="Synthetic recovery",
    )
    before = state(db)
    request_key = str(uuid4())
    deny(
        call("/custody-recoveries", discovery, actor=12, key=request_key),
        404,
        "NOT_FOUND",
    )
    eq(state(db), before)
    grants["grants"].append({"name": "read", "placeId": uid(2), "mode": "direct"})
    allow(call("/admin/grants", grants, method="PUT"), 200)
    eq(allow(call("/scan?code=SYN-SCAN-56", actor=12), 200)["id"], uid(56))
    allow(call("/custody-recoveries", discovery, actor=12, key=request_key))
    eq(allow(call("/scan?code=SYN-SCAN-56", actor=11), 200)["id"], uid(56))


def borrowers_and_donors(db):
    receipt_key = str(uuid4())
    incoming = receipt(place=16, item=6, entry="lb")
    before = state(db)
    deny(
        call("/receipts", incoming | {"donorId": uid(62)}, key=receipt_key),
        404,
        "NOT_FOUND",
    )
    deny(
        call("/receipts", incoming | {"donorId": uid(61)}, key=receipt_key),
        409,
        "DEPENDENCY",
        "/donorId",
    )
    eq(state(db), before)
    received = allow(
        call("/receipts", incoming | {"donorId": uid(60)}, key=receipt_key)
    )
    eq(
        str(
            query(db, "SELECT donor_id FROM event WHERE id=%s", [received["eventId"]])[
                0
            ]
        ),
        uid(60),
    )

    loan_id = uid(59)
    checkout = at(
        memberId=uid(62),
        lines=[
            line(
                item=6, entry="lb", **{"from": uid(16), "loanAllocationIds": [loan_id]}
            )
        ],
    )
    loan_key = str(uuid4())
    before = state(db)
    deny(call("/loans", checkout, key=loan_key), 404, "NOT_FOUND")
    checkout["memberId"] = uid(60)
    checkout["lines"][0]["entryUnit"] = "unknown conversion"
    deny(call("/loans", checkout, key=loan_key), 409, "DEPENDENCY", "/memberId")
    eq(state(db), before)
    checkout["memberId"] = uid(31)
    checkout["lines"][0]["entryUnit"] = "lb"
    event = allow(call("/loans", checkout, key=loan_key))
    query(db, "UPDATE member SET active=false WHERE id=%s", [uid(31)])
    settlement = at(
        lines=[
            {
                "loanAllocationId": loan_id,
                "memberId": uid(62),
                "qty": "1",
                "outcome": "returned",
                "to": uid(16),
            }
        ]
    )
    settle_key = str(uuid4())
    before = state(db)
    deny(call("/settlements", settlement, key=settle_key), 404, "NOT_FOUND")
    eq(state(db), before)
    settlement["lines"][0]["memberId"] = uid(31)
    allow(call("/settlements", settlement, key=settle_key))
    details = allow(call("/loans/" + event["eventId"]), 200)
    eq(details["allocations"][0]["remaining"], "0")


def line_limits(db):
    lines = [line(to=uid(15)) for _ in range(1000)]
    invalid = {"effectiveAt": None, "lines": lines + [line(to=uid(15))]}
    before = state(db)
    request_key = str(uuid4())
    deny(call("/receipts", invalid, key=request_key), 413, "LIMIT")
    bad_tail = at(lines=[*lines[:-1], line("1", to=uid(15), base="2")])
    deny(
        call("/receipts", bad_tail, key=request_key),
        422,
        "ALLOCATION_MISMATCH",
        "/lines/999/allocations",
    )
    eq(state(db), before)
    posted = allow(call("/receipts", at(lines=lines), key=request_key))
    eq(posted["lineCount"], 1000)
    eq(balance(15)["fit"], "1003")


def eventually(predicate):
    end = time.monotonic() + 8
    while time.monotonic() < end:
        if result := predicate():
            return result
        time.sleep(0.02)
    raise AssertionError("PostgreSQL did not observe the expected lock wait")


@contextmanager
def gate(db, number):
    query(db, "SELECT pg_advisory_lock(1345536257,%s)", [number])
    try:
        yield
    finally:
        query(db, "SELECT pg_advisory_unlock(1345536257,%s)", [number])


def waiting_pid(db, number):
    row = query(
        db,
        """SELECT pid FROM pg_locks WHERE locktype='advisory' AND classid=1345536257
        AND objid=%s AND objsubid=2 AND NOT granted""",
        [number],
    )
    return row[0] if row else None


def failures_and_concurrency(db):
    before = state(db)
    retry = str(uuid4())
    request = receipt("5", place=16)
    deny(
        call(
            "/receipts",
            request,
            key=retry,
            extra={"X-P3A-Fault": "rollback-before-commit"},
        ),
        503,
        "RETRYABLE",
    )
    eq(state(db), before)
    allow(
        call(
            "/receipts",
            request,
            key=retry,
            extra={"X-P3A-Fault": "serialization-once-before-commit"},
        )
    )
    eq(balance(16)["fit"], "5")
    eq(state(db)[0] - before[0], 1)

    with ThreadPoolExecutor(max_workers=2) as writers:
        spend = issue("4", 16)
        with gate(db, 832001):
            one = writers.submit(
                call, "/issues", spend, extra={"X-P3A-Gate-After-Guards": "832001"}
            )
            pid = eventually(lambda: waiting_pid(db, 832001))
            two = writers.submit(call, "/issues", spend)
            blocker = eventually(
                lambda: query(
                    db,
                    "SELECT pid FROM pg_stat_activity WHERE %s=ANY(pg_blocking_pids(pid))",
                    [pid],
                )
            )
            eq(bool(blocker), True)
            eq(balance(16)["fit"], "5")
        allow(one.result())
        deny(two.result(), 409, "INSUFFICIENT_STOCK", "/lines/0")
        eq(balance(16)["fit"], "1")

        idem = str(uuid4())
        with gate(db, 832002):
            first = writers.submit(
                call,
                "/receipts",
                receipt("1", 16),
                key=idem,
                extra={"X-P3A-Gate-After-Commit": "832002"},
            )
            eventually(lambda: waiting_pid(db, 832002))
            replay = call("/receipts", receipt("1.0", 16), key=idem)
            saved = allow(replay)
            eq(replay[2]["Idempotency-Replayed"], "true")
            eq(first.done(), False)
        eq(allow(first.result()), saved)
        eq(balance(16)["fit"], "2")


def retry_and_read_snapshot(db):
    request = receipt(place=16)
    request_key = str(uuid4())
    before = state(db)
    seq = query(db, "SELECT last_value FROM event_id_seq")[0]
    deny(
        call(
            "/receipts",
            request,
            key=request_key,
            extra={"X-P3A-Fault": "serialization-always-before-commit"},
        ),
        503,
        "RETRYABLE",
    )
    eq(state(db), before)
    eq(query(db, "SELECT last_value FROM event_id_seq"), (seq + 3,))
    saved = allow(
        call(
            "/receipts",
            request,
            key=request_key,
            extra={"X-P3A-Fault": "deadlock-once-before-commit"},
        )
    )
    eq(query(db, "SELECT last_value FROM event_id_seq"), (seq + 5,))
    after = state(db)
    eq((after[0] - before[0], after[1] - before[1], after[2] - before[2]), (1, 1, 1))
    replay = call("/receipts", request, key=request_key)
    eq(allow(replay), saved)
    eq(replay[2]["Idempotency-Replayed"], "true")
    eq(state(db), after)

    path = as_of("/holdings", placeId=uid(16), itemId=uid(3))
    original = allow(call(path), 200)
    with ThreadPoolExecutor(max_workers=1) as readers:
        with gate(db, 832003):
            frozen = readers.submit(
                call, path, extra={"X-P3A-Gate-Read-Snapshot": "832003"}
            )
            eventually(lambda: waiting_pid(db, 832003))
            eq(frozen.done(), False)
            allow(call("/receipts", request))
            current = allow(call(path), 200)
            eq(original["rows"][0]["qty"], "3")
            eq(current["rows"][0]["qty"], "4")
        eq(allow(frozen.result(), 200), original)


def terminated_backend_and_database_deadlock_exhaustion(db):
    number = 832004
    request = receipt(place=16)
    request_key = str(uuid4())
    headers = {"X-P3A-Gate-Before-Commit": str(number)}
    before = state(db)
    query(db, "SET deadlock_timeout = '4s'; SET statement_timeout = '6s'")
    with ThreadPoolExecutor(max_workers=1) as writers:
        with gate(db, number):
            killed = writers.submit(
                call, "/receipts", request, key=request_key, extra=headers
            )
            pid = eventually(lambda: waiting_pid(db, number))
            eq(query(db, "SELECT pg_terminate_backend(%s, 3000)", [pid]), (True,))
            deny(killed.result(), 503, "RETRYABLE")
            eq(state(db), before)
            sequence = query(db, "SELECT last_value FROM event_id_seq")[0]
            writer = writers.submit(
                call, "/receipts", request, key=request_key, extra=headers
            )
            for attempt in range(1, 4):
                target = sequence + attempt
                eventually(
                    lambda: query(db, "SELECT last_value FROM event_id_seq")[0]
                    >= target
                    and waiting_pid(db, number)
                )
                # This row is held by the writer waiting for our advisory lock.
                query(db, "SELECT id FROM place WHERE id = %s FOR UPDATE", [uid(16)])
            deny(writer.result(), 503, "RETRYABLE")
            eq(query(db, "SELECT last_value FROM event_id_seq"), (sequence + 3,))
            eq(state(db), before)
    posted = allow(call("/receipts", request, key=request_key))
    eq(state(db)[0], before[0] + 1)
    eq(allow(call("/receipts", request, key=request_key)), posted)


def server_cutoff_for_current_reads(db):
    place, item, lot = 160, 5, 162
    loan = uid(163)
    allow(call("/receipts", receipt("3", place, item=item, lot=lot)))
    checkout = allow(
        call(
            "/loans",
            at(
                memberId=uid(30),
                lines=[
                    line(
                        item=item,
                        lot=lot,
                        **{"from": uid(place), "loanAllocationIds": [loan]},
                    ),
                ],
            ),
        )
    )
    loan_path = "/loans/" + checkout["eventId"]
    deny(
        call(loan_path, extra={"X-P3A-Clock": "2026-10-15T15:59:00.000000Z"}),
        404,
        "NOT_FOUND",
    )
    later = {"X-P3A-Clock": "2026-10-15T16:02:00.000000Z"}
    allow(call("/receipts", receipt("1", place, item=item, lot=lot), extra=later))
    loss = allow(
        call(
            "/settlements",
            at(
                lines=[
                    {
                        "loanAllocationId": loan,
                        "memberId": uid(30),
                        "lotId": uid(lot),
                        "qty": "1",
                        "outcome": "lost",
                    }
                ]
            ),
            extra=later,
        )
    )
    for route in ("/holdings", "/fefo"):
        path = as_of(route, placeId=uid(place), itemId=uid(item))
        eq(allow(call(path), 200)["rows"][0]["qty"], "2")
        eq(allow(call(path, extra=later), 200)["rows"][0]["qty"], "3")
    current = balance(place, item)
    eq((current["fit"], current["outstanding"]), ("2", "1"))
    eq(current, balance(place, item, asOf=NOW))
    eq(allow(call(loan_path), 200)["allocations"][0]["remaining"], "1")
    eq(allow(call(loan_path, extra=later), 200)["allocations"][0]["remaining"], "0")
    losses = as_of("/losses", placeId=uid(place))
    eq(allow(call(losses), 200)["rows"], [])
    eq(
        [row["eventId"] for row in allow(call(losses, extra=later), 200)["rows"]],
        [loss["eventId"]],
    )


def count_correction_policy_precedence(db):
    place, count = uid(161), uid(164)
    holding = key(161)
    review = allow(
        call(
            "/counts",
            {
                "id": count,
                "placeIds": [place],
                "observations": [{"key": holding, "qty": "0"}],
            },
        )
    )
    posted = allow(
        call(f"/counts/{count}/confirm", {"reviewDigest": review["reviewDigest"]})
    )
    eq(posted["lineCount"], 0)
    path = f"/events/{posted['eventId']}/corrections"
    before = state(db)
    for mode in ("reverse", "adjust", "provenance"):
        body = at(mode=mode, reason="Synthetic count correction")
        if mode == "adjust":
            body["adjustments"] = [{"key": holding, "delta": "1"}]
        for capability, status, error in (
            ("read", 404, "NOT_FOUND"),
            ("correct", 403, "FORBIDDEN"),
            ("count", 403, "FORBIDDEN"),
            ("adjust", 409, "DEPENDENCY"),
        ):
            scope = [uid(10), capability, place]
            query(db, "INSERT INTO capability VALUES (%s,%s,%s,'deny')", scope)
            try:
                deny(call(path, body), status, error)
            finally:
                query(
                    db,
                    "DELETE FROM capability WHERE account_id=%s AND name=%s AND place_id=%s",
                    scope,
                )
        deny(
            call(path, body | {"effectiveAt": "2026-10-15T16:06:00.000000Z"}),
            422,
            "INVALID_TIME",
        )
    eq(state(db), before)


def scoped_inertia_pages(db):
    host = urlsplit(URL)

    def visit(path, *, actor=None, headers=None):
        request = dict(headers or {})
        if actor is not None:
            request["Cookie"] = f"kufang_session={token(actor)}"
        with closing(
            http.client.HTTPConnection(host.hostname, host.port, timeout=15)
        ) as conn:
            conn.request("GET", path, headers=request)
            with conn.getresponse() as response:
                eq(response.getheader("Cache-Control"), "private, no-store")
                return response.status, response.headers, response.read()

    status, headers, _ = visit("/holdings")
    eq((status, headers.get("Location")), (302, "/login"))
    inertia = {"X-Inertia": "true", "X-Inertia-Version": "synthetic-stale-version"}
    status, headers, _ = visit("/holdings", headers=inertia)
    eq((status, headers.get("X-Inertia-Location")), (409, "/login"))
    deny(call("/holdings", actor=None), 401, "UNAUTHENTICATED")

    status, _, login = visit("/login")
    eq(status, 200)
    page_attr = login.decode().split('<div id="app" data-page="', 1)[1].split('"', 1)[0]
    eq(json.loads(unescape(page_attr))["component"], "Login")
    eq(b"/build/p3b.js" in login, True)

    status, headers, body = visit("/holdings", actor=10, headers=inertia)
    eq(status, 409)
    eq(headers.get("X-Inertia-Location").endswith("/holdings"), True)
    eq(body, b"")
    current = inertia | {"X-Inertia-Version": headers["X-Inertia-Version"]}
    status, headers, body = visit("/holdings?limit=1", actor=10, headers=current)
    eq((status, headers.get("X-Inertia")), (200, "true"))
    page = json.loads(body)
    eq(page["component"], "Holdings")
    eq(page["props"]["session"], allow(call("/session"), 200))
    eq(page["props"]["data"], allow(call("/holdings?limit=1"), 200))
    status, _, body = visit(
        "/holdings?limit=1",
        actor=10,
        headers=current
        | {"X-Inertia-Partial-Component": "Holdings", "X-Inertia-Partial-Data": "data"},
    )
    eq(status, 200)
    eq("session" in json.loads(body)["props"], False)
    eq(json.loads(body)["props"]["data"], page["props"]["data"])

    (event_id,) = query(
        db, "SELECT max(event_id) FROM event_place WHERE place_id=%s", [uid(2)]
    )
    posted = allow(call(f"/events/{event_id}"), 200)
    path = f"/events/{posted['eventId']}/print"
    status, _, body = visit(path, actor=10, headers=current)
    eq(status, 200)
    eq(json.loads(body)["props"]["data"], posted)
    denied = [uid(10), "read", uid(2)]
    query(db, "INSERT INTO capability VALUES (%s,%s,%s,'deny')", denied)
    try:
        for headers in (
            inertia,
            current
            | {
                "X-Inertia-Partial-Component": "PrintableRecord",
                "X-Inertia-Partial-Data": "data",
            },
        ):
            status, response_headers, body = visit(path, actor=10, headers=headers)
            eq((status, response_headers.get("X-Inertia-Location")), (404, None))
            eq(json.loads(body), {"error": {"code": "NOT_FOUND", "field": None}})
    finally:
        query(
            db,
            "DELETE FROM capability WHERE account_id=%s AND name=%s AND place_id=%s",
            denied,
        )


def main():
    dsn = urlsplit(DSN)
    with closing(
        dbapi.connect(
            user=dsn.username,
            host=dsn.hostname,
            port=dsn.port or 5432,
            database=dsn.path.removeprefix("/"),
        )
    ) as db:
        db.autocommit = True
        query(db, "SET search_path=kufang,public")
        start = time.monotonic()
        checks = (
            counts_and_wire,
            body_limit,
            count_wire_scope,
            site_date_floor,
            holdings_and_permissions,
            damage_and_expiry,
            entry_unit_scale,
            damage_source_fields,
            custody,
            prefixes_and_more_custody,
            serial_count_custody,
            opening_and_catalog,
            empty_opening_scope,
            scan_custody,
            borrowers_and_donors,
            line_limits,
            failures_and_concurrency,
            retry_and_read_snapshot,
            rediscovery_after_reversal,
            terminated_backend_and_database_deadlock_exhaustion,
            server_cutoff_for_current_reads,
            count_correction_policy_precedence,
            scoped_inertia_pages,
        )
        for check in checks:
            check(db)
            print(check.__name__, "passed", COUNTS, flush=True)
        print(f"stack groups={len(checks)} {json.dumps(COUNTS)}", flush=True)
        print(
            f"stack wall_seconds={time.monotonic() - start:.3f} "
            f"client_peak_rss_kib={resource.getrusage(resource.RUSAGE_SELF).ru_maxrss}",
            flush=True,
        )


if __name__ == "__main__":
    main()
