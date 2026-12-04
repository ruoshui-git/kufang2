"""Two HTTP writers and a PostgreSQL controller. Schedules use lock observations."""

from urllib.parse import urlencode

from .commands import (at, checkout, confirm, count_preview, effects, expect_balance, from_line, issue,
                       line, move, observation, receipt, settle, time_at)
from .counts import recovery_body
from .db import connect
from .runner import Gates
from .setup import principal


def request(case, path, body, *, actor="admin", key=None, method="POST"):
    return method, path, body, {"actor": actor, "request_key": key or case.request_key()}


def launch(gates, spec, headers=None):
    method, path, body, options = spec
    return gates.start(method, path, body, headers=headers, **options)


def ordered(case, first, second, *, checkpoint="After-Guards"):
    """Observe the second writer blocked by the first before releasing the first."""
    with Gates(case.controller_dsn, case) as gates:
        gate = gates.hold(checkpoint)
        leader = launch(gates, first, gate)
        leader_pid = gates.arrived(gate)
        follower = launch(gates, second)
        peer_pid = gates.blocked_by(leader_pid)
        case.check(leader_pid != peer_pid, "distinct database writers")
        gates.release(gate)
        responses = leader.result(timeout=25), follower.result(timeout=25)
        for response, (method, path, _, options) in zip(responses, (first, second)):
            if response.status >= 400:
                template = path
                if path.startswith(("/counts/", "/rooms/", "/places/")):
                    section, _, action = path[1:].split("/")
                    template = f"/{section}/{{id}}/{action}"
                row = case.db.receipt(principal(options["actor"]).id, options["request_key"],
                                      f"{method} {template}")
                case.equal(row, None, "denied concurrent request wrote no receipt")
        return responses


def replay(case):
    f = case.fixture()
    item = f.item()
    body = receipt(item, f.a, "3")
    k = case.request_key()
    first = request(case, "/receipts", body, key=k)
    a, b = ordered(case, first, first, checkpoint="After-Claim")
    data = case.expect(a, 201)
    case.equal(case.expect(b, 201, replay=True), data, "same key concurrent outcome")
    case.posted(data, kind="receipt", effects=effects((f.stock_key(item), "3")))
    case.mutate("/receipts", body | {"note": "Different synthetic input"}, request_key=k,
                status=409, code="KEY_CONFLICT")

    grants = case.fixture("-scope")
    item = grants.item()
    base = receipt(item, grants.a, "2")
    request_key = case.request_key()
    actor = grants.actor("operator", "read", "receipt")
    original = case.mutate("/receipts", base, actor=actor, request_key=request_key)
    changed = receipt(item, grants.b, "2")
    case.mutate("/receipts", changed, actor=actor, request_key=request_key, status=404, code="NOT_FOUND")

    def set_grants(temple, writable):
        permissions = [{"name": "read", "placeId": temple, "mode": "direct"},
                       {"name": "catalog_read", "placeId": None, "mode": "direct"}]
        if writable:
            permissions += [{"name": "receipt", "placeId": temple, "mode": "direct"}]
        case.mutate("/admin/grants", {"accountId": principal(actor).id, "grants": permissions},
                    method="PUT", status=200)

    set_grants(grants.temple_a, False)
    case.equal(case.mutate("/receipts", base, actor=actor, request_key=request_key, replay=True), original,
               "downgraded viewer replays own success")
    case.mutate("/receipts", base, actor=actor, status=403, code="FORBIDDEN")
    set_grants(grants.temple_b, True)
    case.mutate("/receipts", changed, actor=actor, request_key=request_key, status=404, code="NOT_FOUND")
    case.mutate("/receipts", base, actor=actor, request_key=request_key, status=404, code="NOT_FOUND")
    case.mutate("/receipts", changed, actor=actor)


def lost_response_and_fault(case):
    f = case.fixture()
    item = f.item()
    body = receipt(item, f.a, "3")
    request_key = case.request_key()
    case.mutate("/receipts", body, request_key=request_key, status=503, code="RETRYABLE",
                headers={"X-P3A-Fault": "rollback-before-commit"})
    row = case.db.receipt(principal("admin").id, request_key, "POST /receipts")
    case.equal(row, None, "rolled-back receipt key remains unclaimed")
    case.mutate("/receipts", body, request_key=request_key)
    request_key = case.request_key()
    with Gates(case.controller_dsn, case) as gates:
        gate = gates.hold("After-Commit")
        conn = case.client.start("POST", "/receipts", body, request_key=request_key, headers=gate)
        try:
            gates.arrived(gate)
            stored = case.db.receipt(principal("admin").id, request_key, "POST /receipts")
            case.check(stored is not None, "effect persisted before HTTP response")
            before = case.db.state_hash()
        finally:
            conn.close()
        gates.release(gate)
    recovered = case.mutate("/receipts", body, request_key=request_key, replay=True)
    case.equal(recovered, stored["response"]["data"], "replay after losing acknowledgement")
    case.equal(case.db.state_hash(), before, "lost response retry leaves committed business state unchanged")
    expect_balance(case, item, f.a, "6")


def retry_and_terminated_connection(case):
    f = case.fixture()
    item = f.item()
    body = receipt(item, f.a, "2")
    route = "/receipts"
    actor = principal("admin").id

    def last_event_identity():
        return case.seed.execute("""
            SELECT pg_sequence_last_value(pg_get_serial_sequence('kufang.event','id')::regclass)
        """).fetchone()[0]

    def check_success(key, result):
        case.posted(result, kind="receipt", effects=effects((f.stock_key(item), "2")), line_count=1)
        case.equal(case.mutate(route, body, request_key=key, replay=True), result, "one finalized keyed receipt")

    base = case.mutate(route, body)
    deadlock_key = case.request_key()
    recovered = case.mutate(route, body, request_key=deadlock_key,
                            headers={"X-P3A-Fault": "deadlock-once-before-commit"})
    case.equal(int(recovered["eventId"]), int(base["eventId"]) + 2,
               "one staged 40P01 attempt rolled back before retry committed")
    case.result.retries += 1
    check_success(deadlock_key, recovered)
    expect_balance(case, item, f.a, "4")

    exhausted_key = case.request_key()
    initial = last_event_identity()
    case.mutate(route, body, request_key=exhausted_key, status=503, code="RETRYABLE",
                headers={"X-P3A-Fault": "serialization-always-before-commit"})
    case.equal(last_event_identity(), initial + 3, "serialization exhausted one attempt and two full retries")
    case.result.retries += 2
    case.equal(case.db.receipt(actor, exhausted_key, "POST /receipts"), None, "exhaustion leaves key unclaimed")
    check_success(exhausted_key, case.mutate(route, body, request_key=exhausted_key))
    expect_balance(case, item, f.a, "6")

    terminated_key = case.request_key()
    initial = last_event_identity()
    before = case.db.state_hash()
    with Gates(case.controller_dsn, case) as gates:
        gate = gates.hold("Before-Commit")
        pending = launch(gates, request(case, route, body, key=terminated_key), gate)
        try:
            pid = gates.arrived(gate)
            case.equal(last_event_identity(), initial + 1, "interrupted request staged an event identity")
            case.equal(case.db.state_hash(), before, "staged effects are still invisible")
            gates.terminate_staged_writer(gate, pid)
        finally:
            gates.release(gate)
        case.expect(pending.result(timeout=25), 503, code="RETRYABLE", field=None)
    case.equal(case.db.state_hash(), before, "backend termination rolled back every staged effect")
    case.equal(case.db.receipt(actor, terminated_key, "POST /receipts"), None, "termination leaves key unclaimed")
    check_success(terminated_key, case.mutate(route, body, request_key=terminated_key))
    expect_balance(case, item, f.a, "8")


def database_deadlocks(conn):
    return conn.execute("SELECT deadlocks FROM pg_stat_database WHERE datname=current_database()").fetchone()[0]


def interlock_places(gates, holder, places, start_writer):
    """Form a cycle against two canonical place guards in their documented order."""
    first, second = sorted(places)
    row_lock = "SELECT id FROM kufang.place WHERE id=%s FOR UPDATE"
    holder_pid = holder.info.backend_pid
    holder.execute("SET LOCAL deadlock_timeout TO '10s'")
    holder.execute("SET LOCAL statement_timeout TO '6s'")
    holder.execute(row_lock, (second,)).fetchone()
    pending = start_writer()
    writer, xid = gates.wait_for(lambda: gates.conn.execute("""
        SELECT pid, backend_xid::text FROM pg_stat_activity
        WHERE datname=current_database() AND backend_xid IS NOT NULL
          AND wait_event_type='Lock' AND %s=ANY(pg_blocking_pids(pid))
    """, (holder_pid,)).fetchone(), "writer waiting on the second place row")
    waiting = gates.executor.submit(holder.execute, row_lock, (first,))
    gates.wait_for(lambda: gates.conn.execute("""
        SELECT writer.pid, holder.pid, writer.backend_xid::text
        FROM pg_stat_activity writer CROSS JOIN pg_stat_activity holder
        WHERE writer.pid=%s AND holder.pid=%s AND writer.backend_xid::text=%s
          AND holder.pid=ANY(pg_blocking_pids(writer.pid))
          AND writer.pid=ANY(pg_blocking_pids(holder.pid))
    """, (writer, holder_pid, xid)).fetchone(), "two-way PostgreSQL place-row deadlock")
    gates.case.equal(str(waiting.result(timeout=7).fetchone()[0]), first,
                     "oracle acquired the first row after PostgreSQL aborted the writer")
    return pending, xid


def database_detected_deadlock(case):
    f = case.fixture()
    item = f.item()
    route = "/transfers"
    body = move(item, f.a, f.b, "2")
    opening = case.mutate("/receipts", receipt(item, f.a, "5"))
    key = case.request_key()
    actor = principal("admin").id
    baseline = case.db.state_hash()
    with Gates(case.controller_dsn, case) as gates, connect(case.controller_dsn) as holder:
        before = database_deadlocks(gates.conn)
        gate = gates.hold("Before-Commit")
        with holder.transaction():
            pending, first_xid = interlock_places(gates, holder, (f.a, f.b),
                                                  lambda: launch(gates, request(case, route, body, key=key), gate))
            case.equal(case.db.state_hash(), baseline, "deadlock victim left no committed partial effects")
            case.equal(case.db.receipt(actor, key, "POST /transfers"), None, "deadlock victim did not claim the key")
        retry_pid = gates.arrived(gate)
        retry_xid, = gates.conn.execute("SELECT backend_xid::text FROM pg_stat_activity WHERE pid=%s",
                                        (retry_pid,)).fetchone()
        case.check(retry_xid is not None and retry_xid != first_xid, "retried command reached commit in a new transaction")
        case.equal(case.db.state_hash(), baseline, "retry effects remain invisible before commit")
        gates.release(gate)
        posted = case.expect(pending.result(timeout=25), 201)
        observed, = gates.wait_for(
            lambda: (count,) if (count := database_deadlocks(gates.conn)) > before else None,
            "PostgreSQL recorded a database-detected deadlock",
        )
        case.equal(observed, before + 1, "exactly one database-detected deadlock")
        case.result.retries += 1

    event = case.posted(posted, kind="transfer", places=(f.a, f.b), line_count=1,
                        effects=effects((f.stock_key(item), "-2"), (f.stock_key(item, place=f.b), "2")))
    with case.db.snapshot():
        rows = case.db.rows("SELECT id FROM event WHERE id>%s ORDER BY id", (opening["eventId"],))
    case.equal(rows, [{"id": int(event)}], "only the successful retry committed an event")
    stored = case.db.receipt(actor, key, "POST /transfers")
    case.check(stored is not None, "retry claimed the original key")
    case.equal((stored["http_status"], stored["response"]), (201, {"data": posted}), "one finalized keyed transfer")
    case.equal(case.mutate(route, body, request_key=key, replay=True), posted, "same key returns the committed transfer")
    expect_balance(case, item, f.a, "3")
    expect_balance(case, item, f.b, "2")
    case.reconcile()


def gross_race(case):
    for index, reverse in enumerate((False, True)):
        f = case.fixture(str(index))
        item = f.item(tracking="lot")
        lot = f.lot(item, 0)
        case.mutate("/receipts", receipt(item, f.a, "8", lot=lot))
        split = at([from_line(item, f.a, "3", lot=lot), from_line(item, f.a, "5", lot=lot)],
                   purpose="distribution")
        single = issue(item, f.a, "4", lot=lot)
        requests = [request(case, "/issues", body) for body in (split, single)]
        if reverse:
            requests.reverse()
        a, b = ordered(case, *requests)
        case.expect(a, 201)
        if reverse:
            case.expect(b, 409, code="INSUFFICIENT_STOCK", field="/lines/1")
            expect_balance(case, item, f.a, "4")
        else:
            case.expect(b, 409, code="INSUFFICIENT_STOCK", field="/lines/0")
            expect_balance(case, item, f.a, "0")
    f = case.fixture("compatible")
    item = f.item(tracking="lot")
    lot = f.lot(item, 0)
    case.mutate("/receipts", receipt(item, f.a, "8", lot=lot))
    a, b = ordered(case, request(case, "/issues", at([from_line(item, f.a, "2", lot=lot)] * 2,
                                                        purpose="distribution")),
                   request(case, "/issues", issue(item, f.a, "4", lot=lot)))
    case.expect(a, 201)
    case.expect(b, 201)
    expect_balance(case, item, f.a, "0")


def retirement_race(case):
    for mode in ("retire", "transfer"):
        f = case.fixture(mode, shelf=True)
        item = f.item()
        case.mutate("/receipts", receipt(item, f.b, "8"))
        retire_path = f"/places/{f.room_a}/retire"
        retirement = request(case, retire_path, {"expectedRevision": 0})
        transfer = request(case, "/transfers", move(item, f.b, f.a, "3"))
        if mode == "retire":
            a, b = ordered(case, retirement, transfer)
            case.expect(a, 200)
            case.expect(b, 409, code="PLACE_INELIGIBLE")
            expect_balance(case, item, f.b, "8")
        else:
            a, b = ordered(case, transfer, retirement)
            posted = case.expect(a, 201)
            case.expect(b, 409, code="STALE_VERSION")
            case.mutate(retire_path, {"expectedRevision": 1}, status=409, code="REFERENCE_IN_USE")
            case.effects(posted["eventId"], effects((f.stock_key(item, place=f.b), "-3"),
                                                    (f.stock_key(item), "3")))
            expect_balance(case, item, f.b, "5")
    f = case.fixture("rollback")
    item = f.item()
    case.mutate("/receipts", receipt(item, f.a, "8"))
    body = move(item, f.a, f.b, "3")
    k = case.request_key()
    case.mutate("/transfers", body, request_key=k, status=503, code="RETRYABLE",
                headers={"X-P3A-Fault": "rollback-before-commit"})
    expect_balance(case, item, f.a, "8")
    expect_balance(case, item, f.b, "0")
    case.mutate("/transfers", body, request_key=k)


def opposite(case):
    for reverse in (False, True):
        f = case.fixture(str(int(reverse)))
        item = f.item()
        case.mutate("/receipts", at([line(item, "8", to=f.a), line(item, "7", to=f.b)]))
        pair = [request(case, "/transfers", move(item, f.a, f.b, "3")),
                request(case, "/transfers", move(item, f.b, f.a, "2"))]
        if reverse:
            pair.reverse()
        with Gates(case.controller_dsn, case) as gates:
            gate = gates.hold("Before-Commit")
            leader = launch(gates, pair[0], gate)
            first = gates.arrived(gate)
            follower = launch(gates, pair[1])
            peer = gates.blocked_by(first)
            case.check(peer != first, "independent writers wait on ordered guards")
            case.equal(sorted(row["qty"] for row in case.get("/holdings", itemId=item)["rows"]), ["7", "8"],
                       "fresh report sees coherent precommit stock")
            gates.release(gate)
            a, b = leader.result(timeout=25), follower.result(timeout=25)
        case.expect(a, 201)
        case.expect(b, 201)
        expect_balance(case, item, f.a, "7")
        expect_balance(case, item, f.b, "8")
        for _, _, _, opts in pair:
            case.check(case.db.receipt(principal("admin").id, opts["request_key"], "POST /transfers") is not None,
                       "one finished request receipt per transfer identity")

    f = case.fixture("retry")
    item = f.item()
    before = case.mutate("/receipts", receipt(item, f.a, "4"))
    body = move(item, f.a, f.b, "3")
    key = case.request_key()
    posted = case.mutate("/transfers", body, request_key=key,
                         headers={"X-P3A-Fault": "serialization-once-before-commit"})
    case.check(int(posted["eventId"]) >= int(before["eventId"]) + 2,
               "failed staged attempt consumed an event identity before the retry committed")
    case.result.retries += 1
    case.posted(posted, kind="transfer", effects=effects((f.stock_key(item), "-3"),
                                                        (f.stock_key(item, place=f.b), "3")))
    case.equal(case.mutate("/transfers", body, request_key=key, replay=True), posted,
               "same key after whole-command serialization retry")


def count_race(case):
    for mode in ("first-move", "first-count", "zero-net", "same-time-count"):
        f = case.fixture(mode)
        item = f.item()
        k = f.stock_key(item)
        case.mutate("/receipts", receipt(item, f.a, "10", when=time_at(-30)))
        preview = count_preview(case, f.id("count", 0), [f.a], [observation(k, "8")], when=time_at(-10))
        count = request(case, f"/counts/{preview['id']}/confirm", {"reviewDigest": preview["reviewDigest"]})
        if mode == "first-move":
            moved, stale = ordered(case, request(case, "/transfers", move(item, f.a, f.b, "3", when=time_at(-15))),
                                   count)
            case.expect(moved, 201)
            case.expect(stale, 409, code=("REVIEW_REQUIRED", "STALE_VERSION"))
            expect_balance(case, item, f.a, "7")
            fresh = count_preview(case, f.id("count", 1), [f.a], [observation(k, "8")])
            case.posted(confirm(case, fresh), kind="count", effects=effects((k, "1")))
        elif mode == "first-count":
            posted, transfer = ordered(case, count, request(
                case, "/transfers", move(item, f.a, f.b, "3", when=time_at(-5))))
            case.expect(posted, 201)
            case.expect(transfer, 201)
            expect_balance(case, item, f.a, "5")
        else:
            if mode == "zero-net":
                case.mutate("/transfers", move(item, f.a, f.b, "3", when=time_at(-15)))
                case.mutate("/transfers", move(item, f.b, f.a, "3", when=time_at(-14)))
            else:
                matched = count_preview(case, f.id("count", 1), [f.a], [observation(k, "10")],
                                        when=time_at(-10))
                confirm(case, matched)
            confirm(case, preview, status=409, code=("REVIEW_REQUIRED", "STALE_VERSION"))
            expect_balance(case, item, f.a, "10")


def serial_race(case):
    for mode in ("left", "right", "compatible"):
        f = case.fixture(mode)
        item = f.item(tracking="serial")
        one, two = [f.unit(item, i) for i in range(2)]
        case.mutate("/receipts", receipt(item, f.a, unit=one))
        if mode == "compatible":
            case.mutate("/receipts", receipt(item, f.a, unit=two))
        specs = [
            request(case, "/loans", checkout(item, f.a, f.members[0], f.id("loan", 0), unit=one)),
            request(case, "/loans", checkout(item, f.a, f.members[1], f.id("loan", 1),
                                             unit=two if mode == "compatible" else one)),
        ]
        if mode == "right":
            specs.reverse()
        a, b = ordered(case, *specs)
        case.expect(a, 201)
        if mode == "compatible":
            case.expect(b, 201)
        else:
            case.expect(b, 409, code=("IDENTITY_CONFLICT", "INSUFFICIENT_STOCK"), field="/lines/0")
        expect_balance(case, item, f.a, "0", outstanding="2" if mode == "compatible" else "1")


def batch(case):
    f = case.fixture()
    items = f.bulk_items(1000)
    retired = case.mutate(f"/places/{f.c}/retire", {"expectedRevision": 0}, status=200)
    case.equal(retired["retired"], True, "empty leaf retired")
    lines = [line(item, "1", to=f.a) for item in items]
    case.mutate("/receipts", at(lines[:-1] + [lines[-1] | {"to": f.c}]), status=409, code="PLACE_INELIGIBLE")
    case.mutate("/receipts", at(lines + [lines[-1]]), status=413, code="LIMIT")
    req = request(case, "/receipts", at(lines))
    with Gates(case.controller_dsn, case) as gates:
        gate = gates.hold("Before-Commit")
        worker = launch(gates, req, gate)
        gates.arrived(gate)
        case.equal(case.get("/holdings", placeId=f.a)["rows"], [], "large receipt had no visible partial rows")
        gates.release(gate)
        response = case.expect(worker.result(timeout=25), 201)
    case.posted(response, kind="receipt", line_count=1000, effects=effects(
        *((f.stock_key(item), "1") for item in items)
    ))
    case.equal(case.mutate("/receipts", at(lines), request_key=req[3]["request_key"], replay=True),
               response, "one atomic replay of 1000-line receipt")
    cursor = None
    rows = []
    while True:
        page = case.get("/holdings", placeId=f.a, limit=200, **({"cursor": cursor} if cursor else {}))
        rows += [row["itemId"] for row in page["rows"]]
        cursor = page["nextCursor"]
        if cursor is None:
            break
        case.check(len(rows) < 1000, "cursor terminates after final complete page")
    case.equal(rows, sorted(items), "1000 rows across coherent ordered pages")


def opening_race(case):
    for close_first in (True, False):
        f = case.fixture(str(int(close_first)), live=False)
        item = f.item()
        case.mutate("/receipts", receipt(item, f.b, "9"))
        opening = {"roomId": f.a, "expectedRevision": 0, "targets": [{"key": f.stock_key(item), "qty": "4"}]}
        case.mutate("/openings/replace", opening)
        updated = opening | {"expectedRevision": 1, "targets": [{"key": f.stock_key(item), "qty": "6"}]}
        replace = request(case, "/openings/replace", updated)
        close = request(case, f"/rooms/{f.a}/go-live", {"expectedRevision": 1})
        if close_first:
            a, b = ordered(case, close, replace)
            case.expect(a, 200)
            case.expect(b, 409, code="STALE_VERSION")
            case.mutate("/openings/replace", updated | {"expectedRevision": 2}, status=409, code="ROOM_PHASE")
        else:
            a, b = ordered(case, replace, close)
            posted = case.expect(a, 201)
            case.expect(b, 409, code="STALE_VERSION")
            case.mutate(f"/rooms/{f.a}/go-live", {"expectedRevision": 2}, status=200)
            case.equal(case.mutate("/openings/replace", updated, request_key=replace[3]["request_key"], replay=True),
                       posted, "opening replay returns original even after phase change")
        case.mutate("/issues", issue(item, f.a))
        expect_balance(case, item, f.a, "3" if close_first else "5")
        expect_balance(case, item, f.b, "9")


def settlement_race(case):
    for mode in ("return", "loss", "split"):
        f = case.fixture(mode)
        item = f.item(tracking="lot")
        lot = f.lot(item, 0)
        loan = f.id("loan", 0)
        case.mutate("/receipts", receipt(item, f.a, "2", lot=lot))
        case.mutate("/loans", checkout(item, f.a, f.members[0], loan, "2", lot=lot))
        qty = "1" if mode == "split" else "2"
        returned = request(case, "/settlements", settle(loan, f.members[0], f.a, qty, lot=lot))
        lost = request(case, "/settlements", settle(loan, f.members[0], qty=qty, outcome="lost", lot=lot))
        a, b = ordered(case, *((lost, returned) if mode == "loss" else (returned, lost)))
        case.expect(a, 201)
        if mode == "split":
            case.expect(b, 201)
        else:
            case.expect(b, 409, code="LOAN_REMAINDER", field="/lines/0")
        expect_balance(case, item, f.a, {"return": "2", "loss": "0", "split": "1"}[mode])
        rows = case.get("/losses", placeId=f.a)["rows"]
        case.equal(sum(int(row["qty"]) for row in rows), {"return": 0, "loss": 2, "split": 1}[mode],
                   "one legal settlement by effective order")


def concurrent_batch(case):
    for receipt_first in (True, False):
        f = case.fixture(str(int(receipt_first)))
        item = f.item(1000)
        items = f.bulk_items(1000)
        case.mutate("/receipts", at([line(item, "5", to=f.a), line(item, "3", to=f.b)]))
        commands = [request(case, "/receipts", at([line(it, "1", to=f.c) for it in items])),
                    request(case, "/transfers", move(item, f.a, f.b, "2"))]
        if not receipt_first:
            commands.reverse()

        scope = {"placeId": f.temple_a, "limit": 200}
        holdings_path = "/holdings?" + urlencode(scope)

        def check_http_page(page, at_a, received):
            expected = [(f.a, item, str(at_a))]
            if received:
                expected.extend((f.c, bulk, "1") for bulk in items)
            case.equal([(row["placeId"], row["itemId"], row["qty"]) for row in page["rows"]],
                       sorted(expected)[:200], "HTTP page reflects one authorized snapshot")
            case.equal(page["nextCursor"] is not None, len(expected) > 200, "HTTP snapshot lookahead")

        def read_snapshot(a, b, n):
            with case.db.snapshot():
                rows = case.db.rows("""
                    SELECT place_id, count(*) AS n, sum(qty) AS qty FROM holding
                    WHERE place_id=ANY(%s::uuid[]) AND qty>0 GROUP BY place_id
                """, ([f.a, f.b, f.c],))
                state = {str(row["place_id"]): (row["n"], row["qty"]) for row in rows}
            expected = {f.a: (1, a), f.b: (1, b)}
            if n:
                expected[f.c] = (n, n)
            case.equal(state, expected, "fresh repeatable-read report sees complete write effects")

        with Gates(case.controller_dsn, case) as gates:
            first_gate, second_gate = [gates.hold("Before-Commit") for _ in range(2)]
            a = launch(gates, commands[0], first_gate)
            pid = gates.arrived(first_gate)
            b = launch(gates, commands[1], second_gate)
            case.check(gates.arrived(second_gate) != pid, "disjoint writers can stage independently")
            read_snapshot(5, 3, 0)
            snapshot_gate = gates.hold("Read-Snapshot")
            snapshot_read = gates.start("GET", holdings_path, headers=snapshot_gate)
            gates.arrived(snapshot_gate)
            gates.release(first_gate)
            first = case.expect(a.result(timeout=25), 201)
            gates.release(snapshot_gate)
            check_http_page(case.expect(snapshot_read.result(timeout=25), 200), 5, False)
            if receipt_first:
                read_snapshot(5, 3, 1000)
                check_http_page(case.get("/holdings", **scope), 5, True)
            else:
                read_snapshot(3, 5, 0)
                check_http_page(case.get("/holdings", **scope), 3, False)
            gates.release(second_gate)
            second = case.expect(b.result(timeout=25), 201)
        read_snapshot(3, 5, 1000)
        check_http_page(case.get("/holdings", **scope), 3, True)
        for posted, (method, path, _, options) in zip((first, second), commands):
            stored = case.db.receipt(principal(options["actor"]).id, options["request_key"], f"{method} {path}")
            case.equal(stored["response"], {"data": posted}, "exact bulk or transfer identity persisted")
            audited = case.db.event_counts(posted["eventId"])
            case.equal(audited["audit"], 1, "exactly one audit post per overlapping writer")
            case.equal(audited["stock"], 1000 if path == "/receipts" else 2, "exact number of committed legs")


def recovery_race(case):
    for return_first in (True, False):
        f = case.fixture(str(int(return_first)))
        item = f.item(tracking="serial")
        unit, loan = f.unit(item, 0), f.id("loan", 0)
        case.mutate("/receipts", receipt(item, f.a, unit=unit))
        event = case.mutate("/loans", checkout(item, f.a, f.members[0], loan, unit=unit))
        recover = request(case, "/custody-recoveries", recovery_body(unit, event["eventId"], f.b, loan=loan))
        returned = request(case, "/settlements", settle(loan, f.members[0], f.a, unit=unit))
        a, b = ordered(case, *((returned, recover) if return_first else (recover, returned)))
        case.expect(a, 201)
        case.expect(b, 409, code="DEPENDENCY" if return_first else "LOAN_REMAINDER",
                    field=None if return_first else "/lines/0")
        expect_balance(case, item, f.a, "1" if return_first else "0")
        expect_balance(case, item, f.b, "0" if return_first else "1")
