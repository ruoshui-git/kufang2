"""Hooks-off checks for the disposable production launcher and HTTP stack."""

import json
import os
import re
import subprocess
import time
from datetime import timedelta

from .commands import effects, expect_balance, receipt
from .db import Reader, connect
from .oracle import require
from .p3b_auth import cookies, request_login
from .p3b_support import FIXTURE_PASSWORD, Adapter, account, rows
from .runner import Case, CaseReport, Client
from .setup import many, prepare
from .wire import instant, instant_text


HOOK_VARIABLE = "KUFANG_P3A_TEST_HOOKS"
HOOK_REFUSAL = re.compile(
    rf"\b(?:refus\w*|reject\w*|forbid\w*)\s+(?:(?:to start|startup) (?:with|when) )?{HOOK_VARIABLE}\b"
    rf"|\b{HOOK_VARIABLE}\s+(?:(?:is )?(?:forbidden|not allowed|not permitted)|must (?:be )?unset|"
    r"must not be set|cannot be (?:set|enabled))\b",
    re.IGNORECASE,
)


def refusal(args):
    require(os.environ.get("P3B_PROFILE") == "production", "refusal check requires the production profile")
    adapter = Adapter(args.engine_run or "")
    pattern = re.compile(rf"^(?:{args.stack_prefix})(?:[-_]|$)")

    def stack_containers():
        names = subprocess.check_output(["docker", "ps", "-a", "--format", "{{.Names}}"],
                                        text=True, timeout=10)
        return [name for name in names.splitlines() if pattern.match(name)]

    require(not stack_containers(), "refusal check requires a clean stack")
    attempt = subprocess.run([adapter.executable, "up"],
                             env=os.environ | {HOOK_VARIABLE: "1"}, timeout=30, check=False,
                             stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, errors="replace")
    require(attempt.returncode > 0, "production up must reject enabled hooks with a nonzero exit")
    require(not stack_containers(), "the refused production up left containers behind")
    require(any(HOOK_VARIABLE in line and HOOK_REFUSAL.search(line) for line in attempt.stdout.splitlines()),
            f"production up lacked a hook-refusal diagnostic naming {HOOK_VARIABLE}")
    print("PASS production-start-refuses-hooks")


def wall_time(case):
    return case.seed.execute("SELECT clock_timestamp()").fetchone()[0]


def verify_hooks_off(case):
    before = wall_time(case)
    older = instant_text(before - timedelta(days=1))
    f = case.fixture(live_at=older)
    item = f.item()
    identity, login = account(case, "p3b-production-smoke")
    many(case.seed, "INSERT INTO kufang.capability VALUES (%s,%s,%s,'direct')",
         [(identity, "read", f.a), (identity, "receipt", f.a), (identity, "catalog_read", None)])

    start = wall_time(case)
    result = request_login(case, login, FIXTURE_PASSWORD, clock=older)
    logged_in = case.expect(result.json(), 200)
    case.equal(logged_in["accountId"], identity, "production accepts valid credentials")
    issued = instant(logged_in["expiresAt"]) - timedelta(hours=8)
    case.check(start <= issued <= wall_time(case), "login expiry follows the real clock")
    cookie = cookies(result).get("kufang_session")
    case.check(cookie is not None and bool(cookie.value), "production issues a usable session cookie")
    auth = {"Cookie": f"kufang_session={cookie.value}", "X-CSRF-Token": logged_in["csrfToken"]}
    case.equal(case.get("/session", actor=None, headers=auth),
               {"accountId": identity, "expiresAt": logged_in["expiresAt"]}, "the production session works")

    for fault in ("rollback-before-commit", "serialization-always-before-commit"):
        start = wall_time(case)
        posted = case.mutate("/receipts", receipt(item, f.a), actor=None,
                             headers=auth | {"X-P3A-Fault": fault, "X-P3A-Clock": older})
        recorded = instant(posted["recordedAt"])
        case.check(start <= recorded <= wall_time(case), "receipt follows real wall time despite clock spoof")
        case.posted(posted, kind="receipt", effects=effects((f.stock_key(item), "1")), recorded=posted["recordedAt"])
    expect_balance(case, item, f.a, "2", actor=None, headers=auth)

    case.seed.execute("UPDATE kufang.auth_session SET expires_at=clock_timestamp() - interval '1 second' "
                      "WHERE account_id=%s", (identity,))
    case.get("/session", actor=None, headers=auth | {"X-P3A-Clock": older},
             status=401, code="UNAUTHENTICATED")
    case.get("/session", actor=None, headers=auth, status=401, code="UNAUTHENTICATED")
    case.reconcile()
    return login


def verify_source_override_off(case, login):
    now = wall_time(case)
    if now.second >= 50:
        # Give the ten credential checks a full fixed-window run on the real clock.
        time.sleep(60 - now.second)
        now = wall_time(case)
    window = now.replace(second=0, microsecond=0)
    sources = ("192.0.2.11", "198.51.100.11")
    for attempt in range(10):
        response = request_login(case, f"synthetic-production-unknown-{attempt}", FIXTURE_PASSWORD, clock=None,
                                 headers={"X-P3A-Source-IP": sources[attempt % 2]})
        case.expect(response.json(), 401, code="UNAUTHENTICATED")
    attempts = rows(case, "SELECT attempts FROM auth_limit WHERE window_started=%s ORDER BY attempts", window)
    case.equal(attempts, [{"attempts": 1}] * 10 + [{"attempts": 10}],
               "production uses a single real ingress bucket despite different source headers")
    for headers in (None, {"X-P3A-Source-IP": "203.0.113.11"}):
        case.expect(request_login(case, login, FIXTURE_PASSWORD, clock=None, headers=headers).json(),
                    429, code="THROTTLED")


def http(args):
    require(os.environ.get("P3B_PROFILE") == "production" and "KUFANG_P3A_TEST_HOOKS" not in os.environ,
            "HTTP smoke requires production with the hook variable unset")
    client = Client(args.base_url)
    reader = Reader(args.read_dsn)
    report = CaseReport("production-http-ignores-hooks", ())
    try:
        with connect(args.seed_dsn) as seed:
            identity_sql = "SELECT current_database(),inet_server_addr(),inet_server_port(),pg_postmaster_start_time()"
            with reader.snapshot():
                require(tuple(reader.one(identity_sql).values()) == seed.execute(identity_sql).fetchone(),
                        "read and seed DSNs must target the same fixture database")
            prepare(seed)
            case = Case(report, client, reader, seed, args.seed_dsn)
            login = verify_hooks_off(case)
            verify_source_override_off(case, login)
    finally:
        reader.conn.close()
    print(f"PASS {report.name}")
    print(json.dumps({name: getattr(report, name) for name in ("allowed", "denied", "assertions")}))
