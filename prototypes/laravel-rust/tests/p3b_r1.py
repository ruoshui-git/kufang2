"""Native P3b-R1 tests against the engine, its CLIs and PostgreSQL."""

from concurrent.futures import ThreadPoolExecutor
from contextlib import ExitStack, closing
from datetime import datetime, timedelta
from hashlib import sha256
import http.client
from http.cookies import SimpleCookie
import json
import os
from pathlib import Path
import struct
import subprocess
import time
from urllib.parse import urlsplit
from uuid import uuid4
import zlib

from pg8000 import dbapi

from stack import (
    COUNTS,
    DSN,
    NOW,
    URL,
    allow,
    call,
    deny,
    eq,
    eventually,
    issue,
    key,
    query,
    receipt,
    uid,
)

PASSWORD = "P3b synthetic pass phrase"
PHC = (
    "$argon2id$v=19$m=19456,t=2,p=1$cDNiLWZpeHR1cmUtc2FsdA"
    "$59bSSzlqGvQ1itPptCnj/lUvSNzS51aqs/qfwNIL17s"
)
BINARY = f"/cache/target/{os.environ['P3B_TARGET']}/kufang-p3a-laravel-rust"
MEDIA = Path(os.environ["KUFANG_MEDIA_ROOT"])
IMAGE_LIMIT = 16 * 1024 * 1024
HOST = urlsplit(URL)


def clock(seconds):
    return (
        (datetime.fromisoformat(NOW) + timedelta(seconds=seconds))
        .isoformat(timespec="microseconds")
        .replace("+00:00", "Z")
    )


def png(shade=0, width=1, height=1):
    def chunk(tag, data):
        return (
            struct.pack(">I", len(data))
            + tag
            + data
            + struct.pack(">I", zlib.crc32(tag + data))
        )

    header = struct.pack(">IIBBBBB", width, height, 8, 0, 0, 0, 0)
    return (
        b"\x89PNG\r\n\x1a\n"
        + chunk(b"IHDR", header)
        + chunk(b"IDAT", zlib.compress(bytes((0, shade))))
        + chunk(b"IEND", b"")
    )


def upload(payload, actor=10, extra=None):
    return call(
        "/uploads",
        raw=payload,
        actor=actor,
        extra={
            "Content-Type": "image/png",
            "X-Content-Sha256": sha256(payload).hexdigest(),
        }
        | (extra or {}),
    )


def evidence(data, required=True):
    return {
        "uploadId": data["uploadId"],
        "required": required,
        "filename": "fixture.png",
    }


def draft(number, body, actor=10):
    return allow(
        call(
            "/drafts",
            {"id": uid(number), "kind": "receipt", "input": body},
            actor=actor,
        )
    )


def operator(command, actor, *, dsn=None, ok=True):
    env = os.environ.copy()
    if dsn is not None:
        env["KUFANG_OPERATOR_URL"] = dsn
    result = subprocess.run(
        [BINARY, command, "--account", uid(actor), "--reason", "Synthetic operation"],
        env=env,
        capture_output=True,
        text=True,
        timeout=20,
    )
    eq(result.returncode == 0, ok)


def worker(job, seconds=0, **settings):
    result = subprocess.run(
        [BINARY, "worker-once", str(job)],
        env=os.environ | {"P3B_WORKER_CLOCK": clock(seconds)} | settings,
        capture_output=True,
        text=True,
        timeout=20,
    )
    if result.returncode:
        raise AssertionError(result.stderr)


def login(name, source=None, *, password=PASSWORD, extra=None):
    headers = {"Origin": os.environ["KUFANG_PUBLIC_ORIGIN"]}
    if source is not None:
        headers["X-P3A-Source-IP"] = source
    return call(
        "/session",
        {"login": name, "password": password},
        actor=None,
        extra=headers | (extra or {}),
    )


def authenticated(result):
    data = allow(result, 200)
    cookie = SimpleCookie(result[2]["Set-Cookie"])["kufang_session"].value
    return data, {
        "Cookie": "kufang_session=" + cookie,
        "X-CSRF-Token": data["csrfToken"],
    }


def throttle(db):
    long_name = "SYNTHETIC-" + "".join(
        sha256(str(i).encode()).hexdigest() for i in range(125)
    )
    expected = "login:" + sha256(long_name.lower().encode()).hexdigest()
    for attempts in (1, 2):
        deny(login(long_name, "192.0.2.50"), 401, "UNAUTHENTICATED")
        for bucket in (expected, "source:192.0.2.0/24"):
            eq(
                query(db, "SELECT attempts FROM auth_limit WHERE bucket=%s", [bucket]),
                (attempts,),
            )
    deny(login("synthetic-ipv6", "2001:db8:1:2::4"), 401, "UNAUTHENTICATED")
    eq(
        query(
            db,
            "SELECT attempts FROM auth_limit WHERE bucket='source:2001:db8:1:2::/64'",
        ),
        (1,),
    )
    deny(login("synthetic-fallback", "192.0.2.50:1234"), 401, "UNAUTHENTICATED")
    eq(
        query(db, "SELECT attempts FROM auth_limit WHERE bucket='source:127.0.0.0/24'"),
        (1,),
    )
    eq(
        query(db, "SELECT attempts FROM auth_limit WHERE bucket='source:192.0.2.0/24'"),
        (2,),
    )


def draft_opacity(db):
    target = draft(501, receipt(), 12)
    path = "/drafts/" + target["id"]
    deleted = draft(502, receipt(), 12)
    allow(
        call(
            "/drafts/" + deleted["id"],
            {"expectedVersion": 1},
            actor=12,
            method="DELETE",
        ),
        200,
    )
    malformed = {"expectedVersion": 1, "input": {"note": "\0", "lines": []}}
    deny(
        call(path, malformed, actor=12, method="PUT"),
        422,
        "INVALID_FIELD",
        "/input/note",
    )
    for identifier in (501, 502, 503):
        deny(
            call("/drafts/" + uid(identifier), malformed, actor=11, method="PUT"),
            404,
            "NOT_FOUND",
        )
    deny(
        call("/drafts/" + uid(502), malformed, actor=12, method="PUT"), 404, "NOT_FOUND"
    )
    deny(
        call(path, malformed | {"input": []}, actor=11, method="PUT"),
        422,
        "INVALID_FIELD",
        "/input",
    )
    edit_key = str(uuid4())
    edit = {"expectedVersion": 1, "input": receipt("2")}
    eq(allow(call(path, edit, key=edit_key, actor=12, method="PUT"), 200)["version"], 2)
    replay = call(path, edit, key=edit_key, actor=12, method="PUT")
    allow(replay, 200)
    eq(replay[2]["Idempotency-Replayed"], "true")
    query(
        db,
        "UPDATE capability SET mode='deny' WHERE account_id=%s AND name='read' AND place_id=%s",
        [uid(12), uid(1)],
    )
    try:
        deny(call(path, malformed, actor=12, method="PUT"), 404, "NOT_FOUND")
        deny(call(path, edit, key=edit_key, actor=12, method="PUT"), 404, "NOT_FOUND")
    finally:
        query(
            db,
            "UPDATE capability SET mode='direct' WHERE account_id=%s AND name='read' AND place_id=%s",
            [uid(12), uid(1)],
        )


def open_upload(length=None, *, expect=False, media="image/png"):
    conn = http.client.HTTPConnection(HOST.hostname, HOST.port, timeout=10)
    conn.putrequest("POST", HOST.path + "/uploads")
    conn.putheader("Content-Type", media)
    if expect:
        conn.putheader("Expect", "100-continue")
    if length is None:
        conn.putheader("Transfer-Encoding", "chunked")
    else:
        conn.putheader("Content-Length", str(length))
    conn.endheaders()
    return conn


def upload_result(conn):
    with conn.getresponse() as response:
        return response.status, json.load(response), response.headers


def hold_upload(stack, length):
    staged = set(MEDIA.iterdir())
    conn = stack.enter_context(closing(open_upload(length)))
    conn.send(b"x")
    eventually(lambda: set(MEDIA.iterdir()) - staged)
    return conn


def uploads_idle():
    return not any(path.name.startswith(".tmp") for path in MEDIA.iterdir())


def upload_admission(db):
    allow(upload(png(31)))
    deny(upload(png(31)[:-9]), 415, "UNSUPPORTED_MEDIA")
    deny(upload(png(31, 10001, 5000), actor=None), 413, "LIMIT")
    with closing(open_upload(IMAGE_LIMIT + 1, expect=True)) as conn:
        deny(upload_result(conn), 413, "LIMIT")
    with closing(open_upload(IMAGE_LIMIT + 1024)) as conn:
        for _ in range(16):
            conn.send(b"x" * (1024 * 1024))
        deny(upload_result(conn), 413, "LIMIT")

    with closing(open_upload()) as conn:
        # Send one oversized chunk and leave the request open without the final
        # zero chunk. Receiving the response proves EOF did not gate rejection.
        conn.send(f"{IMAGE_LIMIT + 1:x}\r\n".encode())
        for _ in range(16):
            conn.send(b"x" * (1024 * 1024))
        conn.send(b"x\r\n")
        deny(upload_result(conn), 413, "LIMIT")

    with ExitStack() as stack:
        for _ in range(4):
            hold_upload(stack, 128)
        with closing(open_upload(128)) as extra:
            deny(upload_result(extra), 503, "RETRYABLE")
    eventually(uploads_idle)
    with ExitStack() as stack:
        hold_upload(stack, IMAGE_LIMIT)
        hold_upload(stack, IMAGE_LIMIT)
        with closing(open_upload(128)) as extra:
            deny(upload_result(extra), 503, "RETRYABLE")
    eventually(uploads_idle)
    with ExitStack() as stack:
        stalled = hold_upload(stack, 128)
        deny(upload_result(stalled), 503, "RETRYABLE")
    allow(upload(png(32)))
    eq(query(db, "SELECT count(*) FROM staged_upload"), (2,))
    eq(uploads_idle(), True)


def queued(db, number, body, actor=10):
    data = draft(number, body, actor)
    result = allow(
        call("/drafts/" + data["id"] + "/queue", {"expectedVersion": 1}, actor=actor),
        202,
    )
    return int(result["jobId"])


def grant(db, actor, name, place=None):
    query(
        db,
        "INSERT INTO capability(account_id,name,place_id,mode) VALUES (%s,%s,%s,'direct')",
        [uid(actor), name, uid(place) if place is not None else None],
    )


def duplicate_evidence(db):
    first, second, third = [allow(upload(png(41))) for _ in range(3)]
    other, other_copy = [allow(upload(png(42))) for _ in range(2)]
    pair = [evidence(first), evidence(other)]
    allow(call("/receipts", receipt() | {"evidence": pair}))
    # The first duplicate index varies with the submitted order and a missing
    # first blob must not suppress the duplicate error.
    invalid = [
        evidence(other, False),
        evidence(first),
        evidence(other_copy),
        evidence(second),
        evidence(third),
    ]
    (event_sequence,) = query(db, "SELECT pg_get_serial_sequence('event','id')")
    before = query(db, f"SELECT last_value FROM {event_sequence}")
    query(
        db,
        "UPDATE staged_upload SET expires_at='2026-10-14Z' WHERE id=%s",
        [other["uploadId"]],
    )
    deny(
        call("/receipts", receipt() | {"evidence": invalid}),
        409,
        "IDENTITY_CONFLICT",
        "/evidence/2/uploadId",
    )
    deny(
        call("/receipts", receipt() | {"evidence": [evidence(other)]}),
        409,
        "FILE_REQUIRED",
        "/evidence/0/uploadId",
    )
    eq(query(db, f"SELECT last_value FROM {event_sequence}"), before)
    data = draft(504, receipt() | {"evidence": invalid})
    eq(
        [row["uploadId"] for row in data["input"]["evidence"]],
        sorted(row["uploadId"] for row in invalid),
    )
    for action in ("confirm", "queue"):
        deny(
            call(f"/drafts/{data['id']}/{action}", {"expectedVersion": 1}),
            409,
            "IDENTITY_CONFLICT",
            "/evidence/2/uploadId",
        )


def operator_revocation(db):
    query(db, "UPDATE account SET password_hash=%s WHERE id=%s", [PHC, uid(12)])
    job = queued(db, 505, receipt(), 12)
    denied_role = "postgres://p3a_app@db/kufang"
    operator("account-disable", 12, dsn=denied_role, ok=False)
    eq(
        query(db, "SELECT enabled,auth_rev FROM account WHERE id=%s", [uid(12)]),
        (True, 1),
    )
    operator("account-disable", 12)
    eq(
        query(db, "SELECT enabled,auth_rev FROM account WHERE id=%s", [uid(12)]),
        (False, 2),
    )
    eq(
        query(db, "SELECT count(*) FROM auth_session WHERE account_id=%s", [uid(12)]),
        (0,),
    )
    deny(login("synthetic-operator", "192.0.2.1"), 401, "UNAUTHENTICATED")
    deny(call("/session", actor=12), 401, "UNAUTHENTICATED")
    operator("account-enable", 12, dsn=denied_role, ok=False)
    operator("account-enable", 12)
    eq(
        query(db, "SELECT enabled,auth_rev FROM account WHERE id=%s", [uid(12)]),
        (True, 3),
    )
    deny(call("/session", actor=12), 401, "UNAUTHENTICATED")
    worker(job)
    eq(
        query(db, "SELECT state,tries,error_code FROM outbox WHERE id=%s", [job]),
        ("failed", 1, "UNAUTHENTICATED"),
    )
    eq(query(db, "SELECT count(*) FROM outbox_effect WHERE outbox_id=%s", [job]), (0,))
    eq(query(db, "SELECT event_id FROM draft WHERE id=%s", [uid(505)]), (None,))
    audit = query(
        db,
        """
        SELECT array_agg(action ORDER BY id), array_agg(evidence->>'reason' ORDER BY id),
               array_agg(evidence->>'operator' ORDER BY id)
        FROM audit WHERE object_type='account' AND object_key=%s
    """,
        [uid(12)],
    )
    eq(
        audit,
        (
            ["account_disable", "account_enable"],
            ["Synthetic operation"] * 2,
            ["p3b_operator"] * 2,
        ),
    )
    _, auth = authenticated(login("synthetic-operator", "192.0.2.1"))
    eq(allow(call("/session", actor=None, extra=auth), 200)["accountId"], uid(12))


def report_replay(db):
    for place in (13, 14, 15):
        grant(db, 11, "read", place)
    grant(db, 11, "report")
    request_key = str(uuid4())
    original = {"filters": {"placeId": uid(13)}}
    replacement = {"filters": {"placeId": uid(14)}}
    first = allow(call("/reports", original, key=request_key, actor=11), 202)
    eq(
        query(db, "SELECT cardinality(scope) FROM report WHERE id=%s", [first["id"]]),
        (2,),
    )
    (targets,) = query(
        db,
        "SELECT targets::text FROM request_receipt WHERE request_key=%s",
        [request_key],
    )
    eq(
        {"type": "report_filter_place", "id": uid(13), "ownerId": uid(11)}
        in json.loads(targets)["resources"],
        True,
    )
    eq(allow(call("/reports", original, key=request_key, actor=11), 202), first)
    deny(call("/reports", replacement, key=request_key, actor=11), 409, "KEY_CONFLICT")
    query(
        db,
        "DELETE FROM capability WHERE account_id=%s AND name='read' AND place_id=%s",
        [uid(11), uid(13)],
    )
    deny(call(f"/places/{uid(13)}", actor=11), 404, "NOT_FOUND")
    allow(call(f"/places/{uid(14)}", actor=11), 200)
    allow(call(f"/reports/{first['id']}", actor=11), 200)
    for request in (original, replacement):
        deny(call("/reports", request, key=request_key, actor=11), 404, "NOT_FOUND")


def evidence_guard_order(db):
    staged = allow(upload(png(49)))
    job = queued(db, 506, receipt() | {"evidence": [evidence(staged)]})
    lock = "hashtextextended(%s,0)"
    name = "kufang:blob:" + staged["digest"]
    with ThreadPoolExecutor(1) as threads:
        query(db, "SELECT pg_advisory_lock(" + lock + ")", [name])
        work = threads.submit(worker, job)
        try:
            eventually(
                lambda: query(
                    db,
                    """
                SELECT waiting.pid FROM pg_locks mine JOIN pg_locks waiting
                USING (locktype,classid,objid,objsubid)
                WHERE mine.locktype='advisory' AND mine.pid=pg_backend_pid() AND NOT waiting.granted
            """,
                )
            )
            # The worker is waiting on evidence. The publication fence has
            # not yet locked the outbox row.
            eq(
                query(
                    db, "SELECT state FROM outbox WHERE id=%s FOR UPDATE NOWAIT", [job]
                ),
                ("leased",),
            )
        finally:
            query(db, "SELECT pg_advisory_unlock(" + lock + ")", [name])
        work.result()
    eq(query(db, "SELECT state,tries FROM outbox WHERE id=%s", [job]), ("done", 1))
    eq(
        query(
            db,
            "SELECT a.digest::text,a.required FROM attachment a JOIN draft d ON a.event_id=d.event_id WHERE d.id=%s",
            [uid(506)],
        ),
        (staged["digest"], True),
    )


def publication_failure(db):
    report = allow(call("/reports", {"filters": {"placeId": uid(1)}}), 202)["id"]
    (report_job,) = query(db, "SELECT id FROM outbox WHERE report_id=%s", [report])
    image = allow(upload(png(51)))
    allow(call("/receipts", receipt() | {"evidence": [evidence(image)]}))
    (thumb_job,) = query(
        db,
        "SELECT id FROM outbox WHERE topic='thumbnail' AND payload->>'originalDigest'=%s",
        [image["digest"]],
    )

    def outcome(job):
        return query(
            db,
            "SELECT state,tries,lease_token,lease_until,error_code FROM outbox WHERE id=%s",
            [job],
        )

    query(
        db,
        """CREATE FUNCTION kufang.p3b_fail_publication() RETURNS trigger LANGUAGE plpgsql AS $$
                 BEGIN RAISE EXCEPTION 'Synthetic failure writing effect' USING ERRCODE='XX000'; END $$""",
    )
    query(
        db,
        """CREATE TRIGGER p3b_fail_publication BEFORE INSERT ON outbox_effect
                 FOR EACH ROW EXECUTE FUNCTION kufang.p3b_fail_publication()""",
    )
    try:
        worker(report_job)
        eq(outcome(report_job), ("ready", 1, None, None, None))
        eq(
            query(db, "SELECT state,result_digest FROM report WHERE id=%s", [report]),
            ("queued", None),
        )
        eq(
            query(db, "SELECT count(*) FROM attachment WHERE report_id=%s", [report]),
            (0,),
        )
        for tries, seconds in enumerate((0, 1, 3, 7, 15), 1):
            worker(thumb_job, seconds)
            final = tries == 5
            eq(
                outcome(thumb_job),
                (
                    "failed" if final else "ready",
                    tries,
                    None,
                    None,
                    "RETRYABLE" if final else None,
                ),
            )
            eq(
                query(
                    db,
                    "SELECT count(*) FROM derivative WHERE original_digest=%s",
                    [image["digest"]],
                ),
                (0,),
            )
    finally:
        query(db, "DROP TRIGGER p3b_fail_publication ON outbox_effect")
        query(db, "DROP FUNCTION kufang.p3b_fail_publication()")
    worker(report_job, 1)
    eq(outcome(report_job), ("done", 2, None, None, None))
    eq(query(db, "SELECT count(*) FROM attachment WHERE report_id=%s", [report]), (1,))
    worker(thumb_job, 16)
    eq(outcome(thumb_job), ("failed", 5, None, None, "RETRYABLE"))
    eq(
        query(db, "SELECT count(*) FROM outbox_effect WHERE outbox_id=%s", [thumb_job]),
        (0,),
    )
    other = allow(upload(png(52)))
    allow(call("/receipts", receipt() | {"evidence": [evidence(other)]}))
    (good_job,) = query(
        db,
        "SELECT id FROM outbox WHERE topic='thumbnail' AND payload->>'originalDigest'=%s",
        [other["digest"]],
    )
    worker(good_job)
    eq(outcome(good_job), ("done", 1, None, None, None))
    eq(
        query(
            db,
            "SELECT count(*) FROM derivative WHERE original_digest=%s",
            [other["digest"]],
        ),
        (1,),
    )


def count_ownership(db):
    owner = 12
    for place in (1, 2):
        grant(db, owner, "count", place)
        grant(db, owner, "adjust", place)
    body = {
        "id": uid(530),
        "placeIds": [uid(1), uid(2)],
        "observations": [{"key": key(2), "qty": "2"}],
    }
    preview_key, confirmation_key = str(uuid4()), str(uuid4())
    review = allow(call("/counts", body, actor=owner, key=preview_key))
    path = f"/counts/{review['id']}"
    confirm_path = path + "/confirm"
    confirmation = {"reviewDigest": review["reviewDigest"]}
    eq(allow(call(path, actor=owner), 200), review)
    deny(call(path), 404, "NOT_FOUND")
    deny(call(confirm_path, {"reviewDigest": "a" * 64}), 404, "NOT_FOUND")
    lock_key = "kufang:count:" + review["id"]
    query(db, "SELECT pg_advisory_lock(hashtextextended(%s,0))", [lock_key])
    try:
        deny(call(confirm_path, confirmation, key=confirmation_key), 404, "NOT_FOUND")
    finally:
        query(db, "SELECT pg_advisory_unlock(hashtextextended(%s,0))", [lock_key])
    deny(
        call(
            "/approvals",
            {
                "id": uid(531),
                "command": "count_confirm",
                "input": {"countId": review["id"]} | confirmation,
            },
        ),
        404,
        "NOT_FOUND",
    )

    posted = allow(call(confirm_path, confirmation, actor=owner, key=confirmation_key))
    replay = call(confirm_path, confirmation, actor=owner, key=confirmation_key)
    eq(allow(replay), posted)
    eq(replay[2]["Idempotency-Replayed"], "true")
    for request_key in (preview_key, confirmation_key):
        (resources,) = query(
            db,
            "SELECT (targets->'resources')::text FROM request_receipt WHERE actor_id=%s AND request_key=%s",
            [uid(owner), request_key],
        )
        eq(
            json.loads(resources),
            [{"type": "count", "id": review["id"], "ownerId": uid(owner)}],
        )
    deny(call(path), 404, "NOT_FOUND")
    deny(call(confirm_path, confirmation, key=confirmation_key), 404, "NOT_FOUND")

    grant_scope = [uid(owner), uid(1)]
    query(
        db,
        "UPDATE capability SET mode='deny' WHERE account_id=%s AND name='read' AND place_id=%s",
        grant_scope,
    )
    try:
        deny(call(path, actor=owner), 404, "NOT_FOUND")
        deny(call("/counts", body, actor=owner, key=preview_key), 404, "NOT_FOUND")
        deny(
            call(confirm_path, confirmation, actor=owner, key=confirmation_key),
            404,
            "NOT_FOUND",
        )
    finally:
        query(
            db,
            "UPDATE capability SET mode='direct' WHERE account_id=%s AND name='read' AND place_id=%s",
            grant_scope,
        )

    # Simulate a pre-D-041 confirmation receipt keyed by a non-owner.
    query(
        db,
        """INSERT INTO request_receipt (actor_id,command,request_key,digest,targets,response,http_status)
                SELECT %s,command,request_key,digest,targets || '{"resources":[]}'::jsonb,response,http_status
                FROM request_receipt WHERE actor_id=%s AND request_key=%s""",
        [uid(10), uid(owner), confirmation_key],
    )
    own = allow(call("/counts", body | {"id": uid(532)}))
    deny(
        call(
            f"/counts/{own['id']}/confirm",
            {"reviewDigest": own["reviewDigest"]},
            key=confirmation_key,
        ),
        404,
        "NOT_FOUND",
    )


def approvals(db):
    grant(db, 11, "approve", 1)
    allow(call("/receipts", receipt("10")))
    provenance = {
        "id": uid(507),
        "command": "correction",
        "input": {
            "originalId": "999999",
            "correction": {"mode": "provenance", "reason": "Fixture"},
        },
    }
    deny(call("/approvals", provenance), 422, "INVALID_FIELD", "/input/correction/mode")
    body = issue("1", purpose="dispose", entry="box", base="2")
    proposal = allow(
        call("/approvals", {"id": uid(508), "command": "dispose", "input": body})
    )
    approval_path = f"/approvals/{proposal['id']}/approve"
    digest = {"basisDigest": proposal["basisDigest"]}
    query(
        db,
        "UPDATE conversion SET factor=3 WHERE item_id=%s AND entry_unit='box'",
        [uid(3)],
    )
    deny(call(approval_path, digest, actor=11), 409, "REVIEW_REQUIRED")
    query(
        db,
        "UPDATE conversion SET factor=2 WHERE item_id=%s AND entry_unit='box'",
        [uid(3)],
    )
    allow(call(approval_path, digest, actor=11))

    def propose_count(number):
        observed = {
            "id": uid(number),
            "placeIds": [uid(1)],
            "observations": [{"key": key(1), "qty": "4", "reason": "Fixture"}],
        }
        count = allow(call("/counts", observed))
        confirm = {"reviewDigest": count["reviewDigest"]}
        proposal = allow(
            call(
                "/approvals",
                {
                    "id": uid(number + 1),
                    "command": "count_confirm",
                    "input": {"countId": count["id"]} | confirm,
                },
            )
        )
        return (
            f"/counts/{count['id']}/confirm",
            confirm,
            f"/approvals/{proposal['id']}/approve",
            {"basisDigest": proposal["basisDigest"]},
        )

    count_path, _, path, basis = propose_count(510)
    deny(call(count_path.removesuffix("/confirm"), actor=11), 404, "NOT_FOUND")
    allow(call(path.removesuffix("/approve"), actor=11), 200)
    allow(call(path, basis, actor=11))
    count_path, confirm, path, basis = propose_count(512)
    allow(call(count_path, confirm))
    deny(call(path, basis, actor=11), 409, "STALE_VERSION")
    _, _, path, basis = propose_count(514)
    allow(call("/receipts", receipt()))
    deny(call(path, basis, actor=11), 409, "REVIEW_REQUIRED")
    _, _, path, basis = propose_count(516)
    later = {
        "id": uid(518),
        "placeIds": [uid(1)],
        "observations": [{"key": key(1), "qty": "5"}],
    }
    later_clock = {"X-P3A-Clock": clock(60)}
    newer = allow(call("/counts", later, extra=later_clock))
    allow(
        call(
            f"/counts/{newer['id']}/confirm",
            {"reviewDigest": newer["reviewDigest"]},
            extra=later_clock,
        )
    )
    deny(call(path, basis, actor=11, extra=later_clock), 409, "STALE_VERSION")


def production_smoke(db):
    query(db, "UPDATE account SET password_hash=%s WHERE id=%s", [PHC, uid(12)])
    ignored = {
        "X-P3A-Clock": NOW,
        "X-P3A-Fault": "not-a-fault",
        "X-P3A-Gate-After-Claim": "not-a-gate",
        "X-P3A-Gate-After-Guards": "not-a-gate",
        "X-P3A-Gate-Before-Commit": "not-a-gate",
        "X-P3A-Gate-After-Commit": "not-a-gate",
        "X-P3A-Gate-Read-Snapshot": "not-a-gate",
        "X-P3A-Gate-Before-Account-Lock": "not-a-gate",
    }
    data, auth = authenticated(login("synthetic-operator", "192.0.2.1", extra=ignored))
    eq(data["accountId"], uid(12))
    allow(call("/receipts", receipt(), actor=None, extra=auth | ignored))
    deny(
        login("synthetic-production-unknown", "192.0.2.1", extra=ignored),
        401,
        "UNAUTHENTICATED",
    )
    eq(
        query(db, "SELECT attempts FROM auth_limit WHERE bucket='source:192.0.2.0/24'"),
        None,
    )
    eq(
        query(db, "SELECT attempts FROM auth_limit WHERE bucket='source:127.0.0.0/24'"),
        (1,),
    )
    allow(call("/session", actor=None, extra=auth | ignored), 200)
    query(
        db,
        "UPDATE auth_session SET expires_at=statement_timestamp()-interval '1 second' WHERE account_id=%s",
        [uid(12)],
    )
    deny(call("/session", actor=None, extra=auth | ignored), 401, "UNAUTHENTICATED")
    startup = subprocess.run(
        [BINARY],
        env=os.environ | {"KUFANG_P3A_TEST_HOOKS": ""},
        capture_output=True,
        text=True,
        timeout=10,
    )
    eq(
        startup.returncode != 0
        and "Production refuses KUFANG_P3A_TEST_HOOKS" in startup.stderr,
        True,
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
        started = time.monotonic()
        if os.environ["P3B_PROFILE"] == "production":
            checks = (production_smoke,)
        else:
            grant(db, 10, "attach")
            grant(db, 10, "report")
            checks = (
                throttle,
                draft_opacity,
                upload_admission,
                duplicate_evidence,
                count_ownership,
                operator_revocation,
                report_replay,
                evidence_guard_order,
                publication_failure,
                approvals,
            )
        for check in checks:
            check(db)
            print(check.__name__, "passed", COUNTS)
        print(
            f"P3b-R1 groups={len(checks)} wall_seconds={time.monotonic() - started:.3f} {json.dumps(COUNTS)}"
        )


if __name__ == "__main__":
    main()
