"""Native P3b-R2 tests against the engine, launcher and PostgreSQL."""

from concurrent.futures import ThreadPoolExecutor
from contextlib import closing, contextmanager
from hashlib import sha256
import json
import os
import subprocess
import time
from urllib.parse import urlencode, urlsplit
from uuid import uuid4

from pg8000 import dbapi

from p3b_r1 import (
    BINARY,
    IMAGE_LIMIT,
    clock,
    draft,
    grant,
    open_upload,
    png,
    queued,
    upload,
    upload_result,
    worker,
)
from stack import (
    COUNTS,
    DSN,
    allow,
    at,
    call,
    deny,
    eq,
    eventually,
    gate,
    issue,
    key,
    line,
    query,
    receipt,
    uid,
    waiting_pid,
)


@contextmanager
def advisory(db, name):
    query(db, "SELECT pg_advisory_lock(hashtextextended(%s,0))", [name])
    try:
        yield
    finally:
        query(db, "SELECT pg_advisory_unlock(hashtextextended(%s,0))", [name])


def guard_waiter(db):
    return query(
        db,
        """
        SELECT waiting.pid FROM pg_locks mine JOIN pg_locks waiting
        USING (locktype,classid,objid,objsubid)
        WHERE mine.locktype='advisory' AND mine.pid=pg_backend_pid() AND NOT waiting.granted
    """,
    )


def expiry_during_replay(db):
    update = draft(710, receipt())
    draft_path = "/drafts/" + update["id"]
    image = png(71)
    cases = (
        ("POST /receipts", 201, lambda req: call("/receipts", receipt(), key=req)),
        (
            "PUT /drafts/{id}",
            200,
            lambda req: call(
                draft_path,
                {"expectedVersion": 1, "input": receipt("2")},
                method="PUT",
                key=req,
            ),
        ),
        (
            "POST /uploads",
            201,
            lambda req: upload(image, extra={"Idempotency-Key": req}),
        ),
    )
    for command, status, request in cases:
        request_key = str(uuid4())
        digest = sha256(bytes([10]) * 32).hexdigest()
        query(
            db,
            "UPDATE auth_session SET expires_at=statement_timestamp()+interval '1 hour' "
            "WHERE token_digest=%s",
            [digest],
        )
        original = allow(request(request_key), status)
        replay = request(request_key)
        eq(allow(replay, status), original)
        eq(replay[2]["Idempotency-Replayed"], "true")

        with ThreadPoolExecutor(1) as pool:
            with advisory(
                db, f"kufang:request-receipt:{uid(10)}:{command}:{request_key}"
            ):
                query(
                    db,
                    "UPDATE auth_session SET expires_at=statement_timestamp()+interval '3 seconds' "
                    "WHERE token_digest=%s",
                    [digest],
                )
                pending = pool.submit(request, request_key)
                eventually(lambda: guard_waiter(db))
                eq(
                    query(
                        db,
                        "SELECT expires_at > clock_timestamp() FROM auth_session "
                        "WHERE token_digest=%s",
                        [digest],
                    ),
                    (True,),
                )
                eventually(
                    lambda: query(
                        db,
                        "SELECT expires_at <= clock_timestamp() FROM auth_session WHERE token_digest=%s",
                        [digest],
                    )[0]
                )
            deny(pending.result(), 401, "UNAUTHENTICATED")


def cursor_key_policy(db):
    config = os.environ | {"KUFANG_DB_URL": "postgres://p3a_app@db/kufang"}
    failure = subprocess.run(
        [BINARY],
        env=config | {"KUFANG_CURSOR_KEY_HEX": "00" * 32},
        capture_output=True,
        text=True,
        timeout=8,
    )
    eq(
        failure.returncode != 0
        and "cursor fixture key requires test hooks" in failure.stderr,
        True,
    )
    allow(call("/receipts", receipt()))
    first = allow(call("/holdings?limit=1"), 200)
    next_page = urlencode({"limit": 1, "cursor": first["nextCursor"]})
    second = allow(call("/holdings?" + next_page), 200)
    eq(len(first["rows"]), 1)
    eq(len(second["rows"]), 1)
    eq(first["rows"] == second["rows"], False)


def draft_headers_and_removed_replay(db):
    target = draft(711, receipt())
    removed = draft(712, receipt())
    path = "/drafts/" + target["id"]
    other = "/drafts/" + removed["id"]
    allow(call(other, {"expectedVersion": 1}, method="DELETE"), 200)
    body = {"expectedVersion": 1, "input": receipt(place=2)}
    for hidden in (path, other, f"/drafts/{uid(713)}"):
        deny(
            call(hidden, body, actor=11, key="bad", method="PUT"),
            422,
            "INVALID_FIELD",
        )
        deny(
            call(hidden, body, actor=11, method="PUT", extra={"X-CSRF-Token": "bad"}),
            403,
            "CSRF",
        )
        deny(
            call(
                hidden,
                body,
                actor=11,
                method="PUT",
                extra={"Content-Type": "text/plain"},
            ),
            415,
            "UNSUPPORTED_MEDIA",
        )
        deny(call(hidden, body, actor=11, method="PUT"), 404, "NOT_FOUND")
    request_key = str(uuid4())
    updated = allow(call(path, body, key=request_key, method="PUT"), 200)
    allow(call(path, {"expectedVersion": 2}, method="DELETE"), 200)
    replay = call(path, body, key=request_key, method="PUT")
    eq(allow(replay, 200), updated)
    eq(replay[2]["Idempotency-Replayed"], "true")
    deny(call(path, body, actor=11, key=request_key, method="PUT"), 404, "NOT_FOUND")
    query(db, "INSERT INTO capability VALUES (%s,'read',%s,'deny')", [uid(10), uid(1)])
    try:
        deny(call(path, body, key=request_key, method="PUT"), 404, "NOT_FOUND")
    finally:
        query(
            db,
            "DELETE FROM capability WHERE account_id=%s AND name='read' AND place_id=%s",
            [uid(10), uid(1)],
        )


def upload_precedence(db):
    valid = png(72)
    request_key = str(uuid4())
    saved = allow(
        upload(
            valid, extra={"Content-Type": "ImAgE/PnG", "Idempotency-Key": request_key}
        )
    )
    replay = upload(valid, extra={"Idempotency-Key": request_key})
    eq(allow(replay), saved)
    eq(replay[2]["Idempotency-Replayed"], "true")
    eq(
        query(db, "SELECT media_type FROM blob WHERE digest=%s", [saved["digest"]]),
        ("image/png",),
    )
    deny(
        upload(valid, extra={"Content-Type": "image/png;charset=utf-8"}),
        415,
        "UNSUPPORTED_MEDIA",
    )
    deny(upload(valid, extra={"Content-Type": "iMaGe/JpEg"}), 415, "UNSUPPORTED_MEDIA")

    with closing(open_upload(IMAGE_LIMIT + 1, expect=True)) as connection:
        deny(upload_result(connection), 413, "LIMIT")
    with closing(
        open_upload(IMAGE_LIMIT + 1, expect=True, media="image/png;ignored=yes")
    ) as connection:
        deny(upload_result(connection), 415, "UNSUPPORTED_MEDIA")

    deny(
        upload(
            b"x" * (IMAGE_LIMIT + 64 * 1024),
            extra={"Content-Type": "application/octet-stream"},
        ),
        415,
        "UNSUPPORTED_MEDIA",
    )
    large_header = png(72, 10001, 5000)
    deny(upload(b"invalid!" + large_header[8:]), 415, "UNSUPPORTED_MEDIA")
    deny(upload(large_header[:-12]), 413, "LIMIT")
    deny(upload(valid[:-12]), 415, "UNSUPPORTED_MEDIA")


def direct_count_stage_five(db):
    def preview(number, seconds):
        return allow(
            call(
                "/counts",
                {
                    "id": uid(number),
                    "placeIds": [uid(2)],
                    "observations": [{"key": key(2), "qty": "2"}],
                },
                extra={"X-P3A-Clock": clock(seconds)},
            )
        )

    def confirm(review, seconds, *, digest=None, request_key=None):
        return call(
            f"/counts/{review['id']}/confirm",
            {
                "reviewDigest": digest or review["reviewDigest"],
            },
            key=request_key,
            extra={"X-P3A-Clock": clock(seconds)},
        )

    first = preview(714, 0)
    deny(confirm(first, 0, digest="a" * 64), 409, "REVIEW_REQUIRED", "/reviewDigest")
    request_key = str(uuid4())
    posted = allow(confirm(first, 0, request_key=request_key))
    deny(confirm(first, 0), 409, "STALE_VERSION")
    replay = confirm(first, 0, request_key=request_key)
    eq(allow(replay), posted)
    eq(replay[2]["Idempotency-Replayed"], "true")

    pending = preview(715, 1)
    allow(call("/receipts", receipt(place=2), extra={"X-P3A-Clock": clock(2)}))
    deny(confirm(pending, 2), 409, "REVIEW_REQUIRED")
    superseded = preview(716, 3)
    allow(confirm(preview(717, 4), 4))
    deny(confirm(superseded, 5), 409, "STALE_VERSION")


def approval_execution_clock(db):
    grant(db, 11, "approve", 1)
    original = allow(call("/receipts", receipt("12")))["eventId"]

    def propose(number, command, body, seconds):
        return allow(
            call(
                "/approvals",
                {"id": uid(number), "command": command, "input": body},
                extra={"X-P3A-Clock": clock(seconds)},
            )
        )

    def approve(proposal, seconds, request_key=None):
        return call(
            f"/approvals/{proposal['id']}/approve",
            {"basisDigest": proposal["basisDigest"]},
            actor=11,
            key=request_key,
            extra={"X-P3A-Clock": clock(seconds)},
        )

    proposal = propose(
        718, "dispose", issue("1", purpose="dispose", entry="box", base="2"), 60
    )
    request_key = str(uuid4())
    deny(approve(proposal, 59, request_key), 422, "INVALID_TIME")
    query(
        db,
        "UPDATE conversion SET factor=3 WHERE item_id=%s AND entry_unit='box'",
        [uid(3)],
    )
    deny(approve(proposal, 59, request_key), 409, "REVIEW_REQUIRED")
    query(
        db,
        "UPDATE conversion SET factor=2 WHERE item_id=%s AND entry_unit='box'",
        [uid(3)],
    )
    query(
        db,
        "UPDATE capability SET mode='deny' WHERE account_id=%s AND name='dispose'",
        [uid(10)],
    )
    try:
        deny(approve(proposal, 59, request_key), 403, "FORBIDDEN")
    finally:
        query(
            db,
            "UPDATE capability SET mode='direct' WHERE account_id=%s AND name='dispose'",
            [uid(10)],
        )
    posted = allow(approve(proposal, 61, request_key))
    eq((posted["effectiveAt"], posted["recordedAt"]), (clock(60), clock(61)))

    review = allow(
        call(
            "/counts",
            {
                "id": uid(719),
                "placeIds": [uid(1)],
                "observations": [{"key": key(1), "qty": "9", "reason": "Fixture"}],
            },
            extra={"X-P3A-Clock": clock(120)},
        )
    )
    count = propose(
        720,
        "count_confirm",
        {
            "countId": review["id"],
            "reviewDigest": review["reviewDigest"],
        },
        120,
    )
    deny(approve(count, 119), 422, "INVALID_TIME")
    posted = allow(approve(count, 121))
    eq((posted["effectiveAt"], posted["recordedAt"]), (clock(120), clock(121)))

    correction = propose(
        721,
        "correction",
        {
            "originalId": original,
            "correction": {
                "mode": "adjust",
                "reason": "Fixture",
                "adjustments": [{"key": key(1), "delta": "-1"}],
            },
        },
        180,
    )
    deny(approve(correction, 179), 422, "INVALID_TIME")
    posted = allow(approve(correction, 181))
    eq((posted["effectiveAt"], posted["recordedAt"]), (clock(180), clock(181)))


def assert_job(db, job, state, tries, error=None):
    eq(
        query(db, "SELECT state,tries,error_code FROM outbox WHERE id=%s", [job]),
        (state, tries, error),
    )


def deleted_queued_draft(db):
    grant(db, 12, "catalog_read")
    body = receipt()
    job = queued(db, 722, body, actor=12)
    path = f"/drafts/{uid(722)}"
    allow(
        call(
            path,
            {"expectedVersion": 1, "input": receipt(place=2)},
            actor=12,
            method="PUT",
        ),
        200,
    )
    before = query(db, "SELECT count(*) FROM event")
    before_receipts = query(
        db, "SELECT count(*) FROM request_receipt WHERE command='draft_post'"
    )
    allow(call(path, {"expectedVersion": 2}, actor=12, method="DELETE"), 200)
    assert_job(db, job, "ready", 0)
    deny(call(f"/jobs/{job}"), 404, "NOT_FOUND")

    query(
        db,
        "UPDATE capability SET mode='deny' WHERE account_id=%s AND name='read' AND place_id=%s",
        [uid(12), uid(2)],
    )
    try:
        eq(
            allow(call(f"/jobs/{job}", actor=12), 200),
            {
                "id": str(job),
                "status": "ready",
                "eventId": None,
                "errorCode": None,
            },
        )
    finally:
        query(
            db,
            "UPDATE capability SET mode='direct' WHERE account_id=%s AND name='read' AND place_id=%s",
            [uid(12), uid(2)],
        )
    query(
        db,
        "UPDATE capability SET mode='deny' WHERE account_id=%s AND name='read' AND place_id=%s",
        [uid(12), uid(1)],
    )
    try:
        deny(call(f"/jobs/{job}", actor=12), 404, "NOT_FOUND")
    finally:
        query(
            db,
            "UPDATE capability SET mode='direct' WHERE account_id=%s AND name='read' AND place_id=%s",
            [uid(12), uid(1)],
        )

    worker(job)
    assert_job(db, job, "failed", 1, "STALE_VERSION")
    eq(
        allow(call(f"/jobs/{job}", actor=12), 200),
        {
            "id": str(job),
            "status": "failed",
            "eventId": None,
            "errorCode": "STALE_VERSION",
        },
    )

    leased = queued(db, 723, body)
    with ThreadPoolExecutor(1) as pool:
        with gate(db, 7200):
            pending = pool.submit(
                worker, leased, 0, P3B_WORKER_GATE_BEFORE_PUBLISH="7200"
            )
            eventually(lambda: waiting_pid(db, 7200))
            lease = query(
                db, "SELECT lease_token,lease_until FROM outbox WHERE id=%s", [leased]
            )
            allow(
                call(f"/drafts/{uid(723)}", {"expectedVersion": 1}, method="DELETE"),
                200,
            )
            assert_job(db, leased, "leased", 1)
            eq(
                query(
                    db,
                    "SELECT lease_token,lease_until FROM outbox WHERE id=%s",
                    [leased],
                ),
                lease,
            )
        pending.result()
    assert_job(db, leased, "failed", 1, "STALE_VERSION")

    stale = queued(db, 728, body, actor=12)
    allow(
        call(
            f"/drafts/{uid(728)}",
            {"expectedVersion": 1, "input": receipt(place=2)},
            actor=12,
            method="PUT",
        ),
        200,
    )
    query(
        db,
        "UPDATE capability SET mode='deny' WHERE account_id=%s AND name='read' AND place_id=%s",
        [uid(12), uid(2)],
    )
    try:
        worker(stale)
        assert_job(db, stale, "failed", 1, "STALE_VERSION")
    finally:
        query(
            db,
            "UPDATE capability SET mode='direct' WHERE account_id=%s AND name='read' AND place_id=%s",
            [uid(12), uid(2)],
        )
    eq(query(db, "SELECT count(*) FROM event"), before)
    eq(
        query(db, "SELECT count(*) FROM request_receipt WHERE command='draft_post'"),
        before_receipts,
    )
    for cancelled in (job, leased, stale):
        eq(
            query(
                db, "SELECT count(*) FROM outbox_effect WHERE outbox_id=%s", [cancelled]
            ),
            (0,),
        )


def retry_budget(db):
    job = queued(db, 724, receipt())
    fault = {"P3B_WORKER_FAULT": "transient-before-publish"}

    worker(job, 0, **fault)
    assert_job(db, job, "ready", 1)
    worker(job, 0, **fault)
    assert_job(db, job, "ready", 1)

    with ThreadPoolExecutor(1) as pool:
        with gate(db, 7201):
            stale = pool.submit(worker, job, 1, P3B_WORKER_GATE_BEFORE_PUBLISH="7201")
            eventually(lambda: waiting_pid(db, 7201))
            assert_job(db, job, "leased", 2)
            worker(job, 61, **fault)
            assert_job(db, job, "ready", 3)
        stale.result()
        worker(job, 64, **fault)
        assert_job(db, job, "ready", 3)
        worker(job, 65, **fault)
        assert_job(db, job, "ready", 4)

        with gate(db, 7202):
            final = pool.submit(worker, job, 73, P3B_WORKER_GATE_BEFORE_PUBLISH="7202")
            eventually(lambda: waiting_pid(db, 7202))
            worker(job, 132)
            assert_job(db, job, "leased", 5)
            worker(job, 133)
            assert_job(db, job, "failed", 5, "RETRYABLE")
        final.result()
    worker(job, 250)
    assert_job(db, job, "failed", 5, "RETRYABLE")
    eq(query(db, "SELECT count(*) FROM outbox_effect WHERE outbox_id=%s", [job]), (0,))

    control = queued(db, 725, receipt())
    with ThreadPoolExecutor(1) as pool:
        with gate(db, 7203):
            stale = pool.submit(
                worker, control, 0, P3B_WORKER_GATE_BEFORE_PUBLISH="7203"
            )
            eventually(lambda: waiting_pid(db, 7203))
            worker(control, 60)
            assert_job(db, control, "done", 2)
        stale.result()
    eq(
        query(db, "SELECT count(*) FROM outbox_effect WHERE outbox_id=%s", [control]),
        (1,),
    )


def item_visibility(db):
    viewer, item = 11, 726
    grant(db, viewer, "report", 1)
    allow(
        call(
            "/items",
            {
                "id": uid(item),
                "code": "FIXTURE-R2-VISIBILITY",
                "name": "Synthetic visibility sample",
                "description": "",
                "aliases": [],
                "baseUnit": "ea",
                "tracking": "none",
                "isSet": False,
                "conversions": [],
            },
        )
    )

    def check_visibility(visible):
        read_paths = (f"/items/{uid(item)}", f"/holdings?itemId={uid(item)}")
        for path in read_paths:
            result = call(path, actor=viewer)
            if visible:
                allow(result, 200)
            else:
                deny(result, 404, "NOT_FOUND")
        report = call("/reports", {"filters": {"itemId": uid(item)}}, actor=viewer)
        if visible:
            allow(report, 202)
        else:
            deny(report, 404, "NOT_FOUND")

    def post(path, body, seconds):
        return allow(call(path, body, extra={"X-P3A-Clock": clock(seconds)}))

    post("/receipts", receipt(place=2, item=item), 240)
    check_visibility(False)
    grant(db, viewer, "catalog_read")
    check_visibility(True)
    query(
        db,
        "UPDATE capability SET mode='deny' WHERE account_id=%s AND name='catalog_read'",
        [uid(viewer)],
    )
    check_visibility(False)

    post("/receipts", receipt(item=item), 241)
    check_visibility(True)
    post("/issues", issue(item=item), 242)
    eq(
        query(
            db,
            "SELECT qty FROM holding WHERE item_id=%s AND place_id=%s",
            [uid(item), uid(1)],
        ),
        (0,),
    )
    check_visibility(False)

    post("/receipts", receipt(item=item), 243)
    loan = uid(727)
    post(
        "/loans",
        at(
            memberId=uid(30),
            lines=[
                line(
                    item=item,
                    **{
                        "from": uid(1),
                        "loanAllocationIds": [loan],
                    },
                )
            ],
        ),
        244,
    )
    eq(query(db, "SELECT remaining FROM loan_allocation WHERE id=%s", [loan]), (1,))
    eq(
        query(
            db,
            "SELECT qty FROM holding WHERE item_id=%s AND place_id=%s",
            [uid(item), uid(1)],
        ),
        (0,),
    )
    check_visibility(True)
    post(
        "/settlements",
        at(
            lines=[
                {
                    "loanAllocationId": loan,
                    "memberId": uid(30),
                    "qty": "1",
                    "outcome": "returned",
                    "to": uid(2),
                }
            ]
        ),
        245,
    )
    eq(query(db, "SELECT remaining FROM loan_allocation WHERE id=%s", [loan]), (0,))
    check_visibility(False)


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
            checks = (cursor_key_policy, expiry_during_replay)
        else:
            checks = (
                draft_headers_and_removed_replay,
                upload_precedence,
                direct_count_stage_five,
                deleted_queued_draft,
                retry_budget,
                approval_execution_clock,
                item_visibility,
            )
        for check in checks:
            check(db)
            print(check.__name__, "passed", COUNTS)
        print(
            f"P3b-R2 groups={len(checks)} wall_seconds={time.monotonic() - started:.3f} {json.dumps(COUNTS)}"
        )


if __name__ == "__main__":
    main()
