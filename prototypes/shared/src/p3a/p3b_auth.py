"""Password, throttling, session and grant behavior through the public interface."""

import base64
import json
import re
import unicodedata
from datetime import timedelta
from http.cookies import SimpleCookie

from .commands import receipt, time_at
from .db import connect
from .p3b_support import FIXTURE_PASSWORD, FIXTURE_PHC, account, grant, row, rows, set_grants, sha256
from .runner import Gates
from .wire import CLOCK, instant, instant_text

RESET_PASSWORD = "  Synthetic reset ö password  "
RESET_REASON = "Synthetic P3b reset control"


def token_bytes(token):
    if not re.fullmatch(r"[A-Za-z0-9_-]{43}", token):
        raise AssertionError("session and CSRF tokens use the 32-byte fixture transport")
    return base64.urlsafe_b64decode(token + "=")


def request_login(case, login, password, *, clock=CLOCK, headers=None):
    clock_header = {"X-P3A-Clock": clock} if clock is not None else {}
    return case.client.exchange("POST", "/session", {"login": login, "password": password},
                                actor=None, headers=clock_header | (headers or {}))


def cookies(exchange):
    cookie = SimpleCookie()
    for key, value in exchange.headers:
        if key.lower() == "set-cookie":
            cookie.load(value)
    return cookie


def sign_in(case, identity, login, *, password=FIXTURE_PASSWORD, clock=CLOCK, old=None):
    exchange = request_login(case, login, password, clock=clock,
                             headers={"Cookie": old["Cookie"]} if old else None)
    data = case.expect(exchange.json(), 200)
    expiry = instant_text(instant(clock) + timedelta(hours=8))
    case.equal(set(data), {"accountId", "csrfToken", "expiresAt"}, "login response fields")
    case.equal((data["accountId"], data["expiresAt"]), (identity, expiry), "server session lasts eight hours")
    cookie = cookies(exchange).get("kufang_session")
    case.check(cookie is not None and all((cookie["secure"], cookie["httponly"],
                                         cookie["samesite"].lower() == "lax")), "secure session cookie flags")
    session = token_bytes(cookie.value)
    csrf = token_bytes(data["csrfToken"])
    case.check(session != csrf, "separate session and CSRF values")
    saved = row(case, """
        SELECT s.csrf_digest,s.expires_at,s.auth_rev,a.auth_rev AS account_rev
        FROM auth_session s JOIN account a ON a.id=s.account_id
        WHERE s.account_id=%s AND s.token_digest=%s
    """, identity, sha256(session))
    case.check(saved is not None, "only the session digest identifies the persisted session")
    case.check(saved["csrf_digest"] == sha256(csrf), "CSRF digest, rather than token, is persisted")
    case.equal((saved["expires_at"], saved["auth_rev"]), (instant(expiry), saved["account_rev"]),
               "session expiry and authorization revision persisted")
    return {"Cookie": f"kufang_session={cookie.value}", "X-CSRF-Token": data["csrfToken"]}


def session(case, identity, headers, *, clock=CLOCK, valid=True, expires_at=None):
    result = case.get("/session", actor=None, headers=headers | {"X-P3A-Clock": clock},
                      status=200 if valid else 401, code=None if valid else "UNAUTHENTICATED")
    if valid:
        case.equal(result, {"accountId": identity, "expiresAt": expires_at or time_at(480)},
                   "session read returns original non-sliding expiry")


def login_and_logout(case):
    identity, login = account(case, "p3b-login")
    _, disabled = account(case, "p3b-disabled", enabled=False)
    start = case.db.state_hash()
    bad = [request_login(case, username, password).json() for username, password in (
        (login, "wrong synthetic entry"), ("synthetic-p3b-unknown", FIXTURE_PASSWORD),
        (disabled, FIXTURE_PASSWORD),
    )]
    for response in bad:
        case.expect(response, 401, code="UNAUTHENTICATED")
    case.equal(bad[0].body, bad[1].body, "unknown user and wrong password have identical responses")
    case.equal(bad[0].body, bad[2].body, "disabled user has identical credential denial")
    case.expect(request_login(case, login, FIXTURE_PASSWORD,
                              headers={"Origin": "http://fixture.invalid"}).json(), 403, code="CSRF")
    case.expect(request_login(case, login, FIXTURE_PASSWORD,
                              headers={"Origin": ""}).json(), 403, code="CSRF")
    case.equal(case.db.state_hash(), start, "failed authentication did not change fixture business or session rows")
    first = sign_in(case, identity, login.upper())
    session(case, identity, first)
    rotated = sign_in(case, identity, login, old=first)
    case.check(first["Cookie"] != rotated["Cookie"] and first["X-CSRF-Token"] != rotated["X-CSRF-Token"],
               "login invalidated the previous session and rotated both tokens")
    session(case, identity, first, valid=False)
    session(case, identity, rotated, clock=time_at(479))
    session(case, identity, rotated, clock=time_at(480), valid=False)
    for headers in ({"Cookie": rotated["Cookie"]}, rotated | {"X-CSRF-Token": first["X-CSRF-Token"]}):
        before = case.db.state_hash()
        response = case.client.send("DELETE", "/session", actor=None, headers=headers)
        case.expect(response, 403, code="CSRF")
        case.equal(case.db.state_hash(), before, "CSRF failure leaves committed state unchanged")
    out = case.client.exchange("DELETE", "/session", actor=None, headers=rotated)
    case.equal(case.expect(out.json(), 200), {"signedOut": True}, "logout response")
    cleared = cookies(out).get("kufang_session")
    case.check(cleared is not None and not cleared.value
               and (cleared["max-age"] == "0" or cleared["expires"]), "logout clears the session cookie")
    session(case, identity, rotated, valid=False)


def reset_password_limits(case):
    identity, login = account(case, "p3b-reset-limits")
    auth = sign_in(case, identity, login)
    before = case.db.state_hash()
    for invalid in ("é" * 11, "a" * 129):
        try:
            case.adapter.reset(identity, "Synthetic invalid length", invalid)
        except RuntimeError:
            case.check(True, "CLI rejected an out-of-range scalar length")
        else:
            raise AssertionError("CLI accepted an out-of-range password")
        case.equal(case.db.state_hash(), before, "invalid reset leaves password, audit and session unchanged")
    session(case, identity, auth)
    for valid in ("é" * 12, "æ" * 128):
        case.adapter.reset(identity, "Synthetic valid length", valid)
        session(case, identity, auth, valid=False)
        auth = sign_in(case, identity, login, password=valid)
        decomposed = unicodedata.normalize("NFD", valid)
        if decomposed != valid:
            case.expect(request_login(case, login, decomposed).json(), 401, code="UNAUTHENTICATED")


def throttle(case):
    identity, login = account(case, "p3b-throttle")
    _, new_login = account(case, "p3b-throttle-peer")
    start = "2026-10-15T16:03:00.000000Z"
    fractional = "2026-10-15T16:03:58.900000Z"
    next_minute = "2026-10-15T16:04:00.000000Z"
    wrong = "synthetic invalid password"
    before = case.db.state_hash(exclude=("auth_session",))
    for attempt in range(9):
        case.expect(request_login(case, login.upper() if attempt % 2 else login, wrong,
                                  clock=start).json(), 401, code="UNAUTHENTICATED")
    counters = rows(case, "SELECT * FROM auth_limit ORDER BY bucket")
    sign_in(case, identity, login, clock=start)
    case.equal(rows(case, "SELECT * FROM auth_limit ORDER BY bucket"), counters, "successful login leaves counters")
    with connect(case.controller_dsn) as hold, Gates(case.controller_dsn, case) as gates:
        with hold.transaction():
            held = hold.execute("""
                SELECT bucket FROM kufang.auth_limit WHERE window_started=%s ORDER BY bucket FOR UPDATE
            """, (start,)).fetchall()
            case.equal(len(held), 2, "controller holds both existing fixed-window counters")
            pid = hold.info.backend_pid
            first = gates.parallel(request_login, case, login, wrong, clock=fractional)
            first_pid = gates.blocked_by(pid)
            second = gates.parallel(request_login, case, login, wrong, clock=fractional)
            second_pid = gates.wait_for(lambda: gates.conn.execute("""
                SELECT a.pid FROM pg_stat_activity a WHERE a.datname=current_database()
                AND a.pid<>%s
                AND (%s=ANY(pg_blocking_pids(a.pid)) OR %s=ANY(pg_blocking_pids(a.pid)))
                ORDER BY a.pid LIMIT 1
            """, (first_pid, first_pid, pid)).fetchone(), "second login contends on the same fixed-window update")
            case.check(second_pid[0] != pid, "distinct concurrent login attempts")
            case.check(not first.done() and not second.done(), "both login attempts await PostgreSQL release")
        futures = (first, second)
        results = sorted((future.result() for future in futures), key=lambda result: result.status)
    case.expect(results[0].json(), 401, code="UNAUTHENTICATED")
    case.expect(results[1].json(), 429, code="THROTTLED")
    case.equal(results[1].header("Retry-After"), "2", "Retry-After rounds up to the next UTC minute")
    for login_name in (login.upper(), new_login, "synthetic-p3b-throttle-unknown"):
        result = request_login(case, login_name, FIXTURE_PASSWORD, clock=fractional)
        case.expect(result.json(), 429, code="THROTTLED")
        case.equal(result.header("Retry-After"), "2", "name and shared ingress network enforced")
    saved = rows(case, """SELECT attempts FROM auth_limit WHERE window_started=%s ORDER BY attempts""", start)
    case.equal(saved, [{"attempts": 10}, {"attempts": 10}], "concurrent tenth failure updates each bucket once")
    case.expect(request_login(case, login, wrong, clock=next_minute).json(), 401, code="UNAUTHENTICATED")
    saved = rows(case, """SELECT attempts FROM auth_limit WHERE window_started=%s ORDER BY attempts""", next_minute)
    case.equal(saved, [{"attempts": 1}, {"attempts": 1}], "next UTC minute restarts the fixed windows")
    case.equal(case.db.state_hash(exclude=("auth_session",)), before, "login creates no business writes")


def long_unknown_login(case):
    _, known = account(case, "p3b-long-login-control")
    start = time_at(39)
    empty = json.dumps({"login": "", "password": FIXTURE_PASSWORD}).encode()
    login = "x" * (16 * 1024 * 1024 - 128 - len(empty))
    before = case.db.state_hash(exclude=("auth_session",))
    response = request_login(case, login, FIXTURE_PASSWORD, clock=start)
    case.expect(response.json(), 401, code="UNAUTHENTICATED")
    attempts = rows(case, "SELECT attempts FROM auth_limit WHERE window_started=%s", start)
    case.equal(attempts, [{"attempts": 1}, {"attempts": 1}],
               "a near-limit unknown login advances both fixed-window buckets")
    case.expect(request_login(case, known, FIXTURE_PASSWORD, clock=start).json(), 200)
    case.equal(rows(case, "SELECT attempts FROM auth_limit WHERE window_started=%s", start),
               attempts, "successful control leaves both bucket counts unchanged")
    case.equal(case.db.state_hash(exclude=("auth_session",)), before, "login makes no business writes")


def independent_throttle_buckets(case):
    _, login = account(case, "p3b-independent-throttle")
    _, peer = account(case, "p3b-independent-throttle-peer")
    first, second = "192.0.2.11", "198.51.100.11"
    shared = ("203.0.113.10", "203.0.113.20")
    wrong = "synthetic invalid password"

    def attempt(name, password, source, clock):
        return request_login(case, name, password, clock=clock, headers={"X-P3A-Source-IP": source})

    def counters(clock):
        return rows(case, "SELECT attempts FROM auth_limit WHERE window_started=%s ORDER BY attempts", clock)

    name_window = time_at(40)
    for index in range(10):
        source = first if index % 2 else second
        spelling = login.upper() if index % 2 else login
        case.expect(attempt(spelling, wrong, source, name_window).json(), 401, code="UNAUTHENTICATED")
    case.equal(counters(name_window), [{"attempts": 5}, {"attempts": 5}, {"attempts": 10}],
               "only the login-name bucket reached its limit")
    result = attempt(login, FIXTURE_PASSWORD, first, name_window)
    case.expect(result.json(), 429, code="THROTTLED")
    case.equal(result.header("Retry-After"), "60", "name throttle specifies its UTC window")
    for source in (first, second):
        case.expect(attempt(peer, FIXTURE_PASSWORD, source, name_window).json(), 200)

    network_window = time_at(41)
    for index in range(10):
        case.expect(attempt(f"synthetic-p3b-network-{index}", wrong, shared[index % 2], network_window).json(),
                    401, code="UNAUTHENTICATED")
    case.equal(counters(network_window), [{"attempts": 1}] * 10 + [{"attempts": 10}],
               "ten distinct names fill only their common /24 bucket")
    result = attempt(peer, FIXTURE_PASSWORD, shared[0], network_window)
    case.expect(result.json(), 429, code="THROTTLED")
    case.equal(result.header("Retry-After"), "60", "network throttle specifies its UTC window")
    case.expect(attempt(peer, FIXTURE_PASSWORD, first, network_window).json(), 200)
    case.expect(attempt(peer, FIXTURE_PASSWORD, shared[1], time_at(42)).json(), 200)


def authorize_fixture(case, suffix):
    fixture = case.fixture(suffix)
    identity, login = account(case, f"{case.result.name}-{suffix}")
    set_grants(case, identity, [grant("read", fixture.a), grant("receipt", fixture.a), grant("catalog_read")])
    return fixture, identity, login


def audit_reset(case, identity, original_rev, operator):
    saved = row(case, "SELECT auth_rev,password_hash FROM account WHERE id=%s", identity)
    case.equal(saved["auth_rev"], original_rev + 1, "CLI reset increments the authorization revision exactly once")
    phc = saved["password_hash"]
    case.check(re.fullmatch(r"\$argon2id\$v=19\$m=19456,t=2,p=1\$[A-Za-z0-9+/]{22}\$[A-Za-z0-9+/]+", phc)
               and phc.split("$")[4] != FIXTURE_PHC.split("$")[4], "fresh 16-byte salt and frozen Argon2id parameters")
    case.equal(rows(case, "SELECT 1 FROM auth_session WHERE account_id=%s", identity), [],
               "CLI reset revoked every session")
    entries = rows(case, "SELECT * FROM audit WHERE object_key=%s ORDER BY id", identity)
    evidence = [entry for entry in entries if RESET_REASON in str(entry["evidence"])]
    case.equal(len(evidence), 1, "one operator audit entry for target account and reason")
    payload = str(evidence[0]["evidence"])
    case.check(operator in payload,
               "reset audit distinguishes database operator identity from the target")
    case.check(all(secret not in payload for secret in (FIXTURE_PASSWORD, RESET_PASSWORD, phc, FIXTURE_PHC)),
               "reset audit excludes password and hash")


def revocation_orders(case, operation):
    for command_first in (True, False):
        suffix = "post-first" if command_first else "revoke-first"
        f, identity, login = authorize_fixture(case, suffix)
        item = f.item()
        auth = sign_in(case, identity, login)
        saved_rev = row(case, "SELECT auth_rev FROM account WHERE id=%s", identity)["auth_rev"]
        if operation == "reset":
            sign_in(case, identity, login)  # An independent session must be revoked too.
        body = receipt(item, f.a)
        request_key = case.request_key()
        with Gates(case.controller_dsn, case) as gates:
            held = gates.hold("Before-Commit")
            revoke_headers = {} if command_first else held
            command_headers = held if command_first else {}

            def post():
                return gates.start("POST", "/receipts", body, actor=None, request_key=request_key,
                                   headers=auth | command_headers)

            def revoke():
                if operation == "reset":
                    return gates.parallel(case.adapter.reset, identity, RESET_REASON, RESET_PASSWORD,
                                          before=Gates.number(held) if not command_first else None)
                if operation == "logout":
                    return gates.start("DELETE", "/session", actor=None, headers=auth | revoke_headers)
                return gates.start("PUT", "/admin/grants", {
                    "accountId": identity, "grants": [grant("read", f.a), grant("catalog_read")],
                }, request_key=case.request_key(), headers=revoke_headers)

            first = post() if command_first else revoke()
            blocker = gates.arrived(held)
            second = revoke() if command_first else post()
            peer = gates.blocked_by(blocker)
            if operation == "reset":
                reset_pid = peer if command_first else blocker
                operator = gates.conn.execute("SELECT usename FROM pg_stat_activity WHERE pid=%s",
                                              (reset_pid,)).fetchone()[0]
            case.equal(case.db.item_rows(f.a, item), [], "in-flight work remains uncommitted")
            gates.release(held)
            posted, revoked = (first.result(), second.result()) if command_first else (second.result(), first.result())
        if operation != "reset":
            case.expect(revoked, 200)
        else:
            audit_reset(case, identity, saved_rev, operator)
            case.expect(request_login(case, login, FIXTURE_PASSWORD).json(), 401, code="UNAUTHENTICATED")
            case.expect(request_login(case, login, RESET_PASSWORD.strip()).json(), 401, code="UNAUTHENTICATED")
            sign_in(case, identity, login, password=RESET_PASSWORD)
        if command_first:
            value = case.expect(posted, 201)
            case.posted(value, kind="receipt", line_count=1, places=(f.a,))
            case.check(case.db.receipt(identity, request_key, "POST /receipts") is not None,
                       "command-first committed the request receipt")
        else:
            case.expect(posted, 403 if operation == "grants" else 401,
                        code="FORBIDDEN" if operation == "grants" else "UNAUTHENTICATED")
            case.equal(case.db.receipt(identity, request_key, "POST /receipts"), None, "revoked request owns no key")
        case.equal([row_["qty"] for row_ in case.db.item_rows(f.a, item)],
                   [1] if command_first else [], "write/revocation schedule exact durable stock")
        session(case, identity, auth, valid=operation == "grants")
        case.mutate("/receipts", body, actor=None, headers=auth, status=403 if operation == "grants" else 401,
                    code="FORBIDDEN" if operation == "grants" else "UNAUTHENTICATED")
        if operation == "grants":
            case.equal(row(case, "SELECT auth_rev FROM account WHERE id=%s", identity)["auth_rev"], saved_rev + 1,
                       "grant replacement raised revision without ending the session")
            if command_first:
                case.equal(case.mutate("/receipts", body, actor=None, headers=auth, request_key=request_key,
                                       replay=True), value, "current viewer can replay own write with zero effect")
            response = set_grants(case, identity, [grant("catalog_read")])
            case.equal(response["accountId"], identity, "grant replacement changes the intended actor")
            case.get("/balances", actor=None, headers=auth, itemId=item, placeId=f.a,
                     status=404, code="NOT_FOUND")
            if command_first:
                case.mutate("/receipts", body, actor=None, headers=auth, request_key=request_key, status=404,
                            code="NOT_FOUND")
        case.reconcile()
