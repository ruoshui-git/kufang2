"""Frozen §3 examples. Approval, upload, draft and report HTTP stay in P3b."""

import copy
from datetime import timedelta

import rfc8785

from .commands import confirm, receipt, time_at
from .counts import opening_evidence
from .seeds import key
from .setup import principal, prior_receipt, token_digest
from .wire import (CLOCK, FILTER, count_basis, cursor, digest, frozen_bases, frozen_cursor, frozen_vectors,
                   instant, normalize_count, request_digest)

P = "00000000-0000-4000-8000-000000000001"
Q = "00000000-0000-4000-8000-000000000002"
ITEM = "00000000-0000-4000-8000-000000000003"
COUNT = "00000000-0000-4000-8000-000000000007"
COUNT_HASH = "30ca1e34774c376007778ec590efb48ba49a63b5a0e8774605e8193ecaf642ec"


def count_vector():
    return next(value for expected, status, canonical, value in frozen_vectors() if value["command"] == "POST /counts")


def count_golden_basis():
    return count_basis(COUNT, CLOCK, False, {P: 0, Q: 0}, [
        {"key": key(P, ITEM), "baseline": "0", "observed": "0", "reason": None, "damageFrom": []},
        {"key": key(Q, ITEM), "baseline": "2", "observed": "2", "reason": "Found", "damageFrom": []},
    ])


def offline(case):
    vectors = list(frozen_vectors())
    case.equal(len(vectors), 38, "frozen request vector count")
    for expected, status, canonical, value in vectors:
        case.equal(rfc8785.dumps(value), canonical, value["command"] + " canonical bytes")
        case.equal(request_digest(value["command"], value["input"], value["target"]), expected,
                   value["command"] + " request digest")
    count = copy.deepcopy(count_vector()["input"])
    count["observations"].reverse()
    count["placeIds"].reverse()
    count["observedAt"] = "2026-10-15T12:00:00-04:00"
    count["observations"][1]["qty"] = "-0.000"
    del count["observations"][1]["reason"]
    del count["observations"][1]["damageFrom"]
    case.equal(normalize_count(count), count_vector()["input"], "count request normalization")
    case.equal(digest(count_golden_basis()), COUNT_HASH, "D-021 independent count basis hash")
    for expected, canonical, value in frozen_bases():
        case.equal(rfc8785.dumps(value), canonical, "D-021 basis canonical bytes")
        case.equal(digest(value), expected, "D-021 basis digest")
    case.equal(cursor(COUNT, FILTER, [P, ITEM, "fit", None, None, "42"]), frozen_cursor(), "signed cursor golden")


def runtime(case):
    # Golden isolated from generated cohorts. The root basis starts with a complete prior ledger event
    # and zero revisions. The ID/holding sequences are left untouched by these fixture-only inserts.
    f = case.fixture("opening", live=False)
    body = {"roomId": f.a, "expectedRevision": 0, "targets": []}
    opening_key = case.request_key()
    response = case.mutate("/openings/replace", body, request_key=opening_key)
    case.equal(response, {"roomId": f.a, "revision": 1, "eventId": "42", "effectiveAt": CLOCK},
               "empty opening wire golden with fixture room")
    opening_evidence(case, response["eventId"], 0, [], [])
    case.mutate(f"/rooms/{f.a}/go-live", {"expectedRevision": 1}, status=200)
    case.equal(case.mutate("/openings/replace", body, request_key=opening_key, replay=True),
               response, "authorized replay after go-live")
    case.mutate("/openings/replace", body | {"expectedRevision": 2}, request_key=opening_key,
                status=409, code="KEY_CONFLICT")
    case.mutate("/openings/replace", body, status=409, code="STALE_VERSION")
    case.mutate("/openings/replace", body | {"expectedRevision": 2}, status=409, code="ROOM_PHASE")

    conn = case.seed
    fixture_at = time_at(-30)
    with conn.transaction():
        conn.execute("SET LOCAL search_path TO kufang,public")
        f.room(P, f.temple_a, True)
        f.room(Q, f.temple_a, True)
        conn.execute("INSERT INTO item (id,name,base_unit,tracking) VALUES (%s,'Synthetic golden','ea','none')",
                     (ITEM,))
        conn.execute("INSERT INTO item_code VALUES ('SYN-GOLDEN',%s,true)", (ITEM,))
        gold_actor = principal("cursor-golden").id
        conn.execute("INSERT INTO account (id,login,password_hash) VALUES (%s,'synthetic-cursor','fixture')",
                     (gold_actor,))
        conn.execute("INSERT INTO auth_session VALUES (%s,%s,1,%s,%s)", (
            token_digest("session", "cursor-golden"), gold_actor, token_digest("csrf", "cursor-golden"),
            instant(CLOCK) + timedelta(days=100),
        ))
        conn.execute("INSERT INTO capability VALUES (%s,'read',%s,'direct'),(%s,'catalog_read',NULL,'direct')",
                     (gold_actor, f.temple_a, gold_actor))
        prior_receipt(conn, Q, ITEM, 2, fixture_at, event_id=1, holding_id=1)
        conn.execute("ALTER TABLE holding ALTER COLUMN id RESTART WITH 42")

    body = count_vector()["input"]
    request_key = case.request_key()
    review = case.mutate("/counts", body, request_key=request_key)
    basis = count_golden_basis()
    case.equal(review, {"id": COUNT, "observedAt": CLOCK, "rows": basis["rows"], "reviewDigest": COUNT_HASH},
               "D-021 HTTP preview golden")
    stored = case.db.receipt(principal("admin").id, request_key, "POST /counts")
    case.equal(stored["digest"], request_digest("POST /counts", body), "stored count request digest")
    changed = copy.deepcopy(body)
    changed["observedAt"] = "2026-10-15T12:00:00-04:00"
    changed["placeIds"].reverse()
    changed["observations"].reverse()
    changed["observations"][1]["qty"] = "-0.000"
    case.equal(case.mutate("/counts", changed, request_key=request_key, replay=True), review,
               "normalized count vector replay")
    event = case.posted(confirm(case, review), kind="count", effects=(), places=(P, Q))
    with case.db.snapshot():
        scope = case.db.rows("""
            SELECT s.place_id,p.revision FROM count_scope s JOIN place p ON p.id=s.place_id
            JOIN count_session c ON c.id=s.count_id WHERE c.event_id=%s ORDER BY s.place_id
        """, (event,))
    case.equal([(str(row["place_id"]), row["revision"]) for row in scope], [(P, 1), (Q, 1)],
               "D-020 zero-delta boundary advanced both places")
    for place in (P, Q):
        case.mutate("/receipts", receipt(ITEM, place, when=time_at(-1)), status=409, code="COUNT_BOUNDARY")
    case.mutate("/receipts", receipt(ITEM, P))
    page = case.get("/holdings", actor="cursor-golden", limit=1)
    case.equal(page["nextCursor"], frozen_cursor(), "actual HTTP cursor matches frozen HMAC golden")
    case.equal(case.get("/holdings", actor="cursor-golden", cursor=page["nextCursor"], limit=2)["rows"][0]["placeId"],
               Q, "cursor lookahead and limit outside filter digest")
