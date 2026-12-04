"""Black-box transport, result accounting, and deterministic PostgreSQL checkpoints."""

import hashlib
import http.client
import json
import re
import time
from concurrent.futures import ThreadPoolExecutor
from dataclasses import asdict, dataclass, field
from pathlib import Path
from urllib.parse import urlencode, urlsplit


from .db import connect, validate_url
from .seeds import ident
from .setup import Fixture, principal
from .wire import CLOCK, SITE, instant

INV = (*[f"INV-{i:02}" for i in range(1, 16)], "INV-18", "INV-19", "INV-20", "INV-21", "INV-22")
ADV = tuple(f"ADV-{i:02}" for i in (*range(1, 16), 18, *range(22, 29), 30, 31, 32))
GATE_CLASS = 1345536257


def tagged(*numbers):
    return tuple(f"INV-{i:02}" for i in numbers)


@dataclass
class CaseReport:
    name: str
    coverage: tuple
    assertions: int = 0
    allowed: int = 0
    denied: int = 0
    retries: int = 0
    reconciliation_failures: int = 0
    elapsed_seconds: float | None = None
    checkpoints: list = field(default_factory=list)
    opening_evidence: list = field(default_factory=list)
    failure: str | None = None
    skip: str | None = None

    @property
    def error(self):
        if self.failure:
            return self.failure
        if not self.skip and self.assertions == 0:
            return "Active case completed without assertions"
        return None


@dataclass
class Report:
    engine: str | None = None
    postgres: str | None = None
    cases: list = field(default_factory=list)
    phase: str = "p3a"
    requirements: tuple = (*INV, *ADV)
    contract_issues: tuple = ()

    def results(self):
        coverage = {}
        for id_ in self.requirements:
            coverage[id_] = {
                category: [case.name for case in self.cases if id_ in case.coverage and rule(case)]
                for category, rule in (
                    ("passed", lambda case: not (case.error or case.skip)),
                    ("failed", lambda case: case.error),
                    ("skipped", lambda case: case.skip),
                )
            }
        return {
            "engine": self.engine, "postgres": self.postgres, "clock": CLOCK, "phase": self.phase,
            "contractIssues": self.contract_issues,
            "allowed": sum(case.allowed for case in self.cases),
            "denied": sum(case.denied for case in self.cases),
            "assertions": sum(case.assertions for case in self.cases),
            "retries": sum(case.retries for case in self.cases),
            "reconciliationFailures": sum(case.reconciliation_failures for case in self.cases),
            "passed": sum(not (case.error or case.skip) for case in self.cases),
            "failed": sum(bool(case.error) for case in self.cases),
            "skipped": sum(bool(case.skip) for case in self.cases),
            "coverage": coverage, "cases": [asdict(case) | {"failure": case.error} for case in self.cases],
        }

    def write(self, directory):
        directory = Path(directory)
        directory.mkdir(parents=True, exist_ok=True)
        results = self.results()
        (directory / "contract.json").write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")
        lines = [
            f"# {self.phase.upper()} contract results", "",
            f"**Verified.** PostgreSQL server version {self.postgres}.",
            "", "| Passed | Failed | Skipped | Allowed | Denied | Assertions | Retries | Reconciliation failures |",
            "| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |",
            "| " + " | ".join(str(results[name]) for name in (
                "passed", "failed", "skipped", "allowed", "denied", "assertions", "retries",
                "reconciliationFailures")) + " |", "",
            "| Requirement | Passed cases | Failed cases | Skipped cases |",
            "| --- | --- | --- | --- |",
        ]
        for requirement, counts in results["coverage"].items():
            lines.append(f"| {requirement} | " + " | ".join(", ".join(counts[k]) for k in (
                "passed", "failed", "skipped")) + " |")
        lines += ["", "## Case details", ""]
        for case in self.cases:
            status = "Failed" if case.error else "Skipped" if case.skip else "Passed"
            detail = (f"{case.assertions} assertions, {case.allowed} allowed, {case.denied} denied, "
                      f"{case.retries} retries"
                      if not (case.error or case.skip) else case.error or case.skip)
            if case.elapsed_seconds is not None:
                detail += f" ({case.elapsed_seconds:.3f} s functional-runner wall time)"
            lines.append(f"- **{status}** {case.name} — {detail}")
        if self.contract_issues:
            lines += ["", "## Contract issues", ""]
            lines.extend(f"- {issue}" for issue in self.contract_issues)
        lines += ["", "## Commissioning evidence digests", "",
                  "| Fixture | Basis revision | Before SHA-256 | Target SHA-256 |",
                  "| --- | ---: | --- | --- |"]
        for case in self.cases:
            for evidence in case.opening_evidence:
                lines.append(f"| {case.name} | {evidence['revision']} | {evidence['before']} | {evidence['target']} |")
        (directory / "contract.md").write_text("\n".join(lines) + "\n", encoding="utf-8")


@dataclass(frozen=True)
class Response:
    status: int
    body: dict
    replay: bool


@dataclass(frozen=True)
class Exchange:
    status: int
    content: bytes
    headers: tuple

    def header(self, name):
        return next((value for key, value in self.headers if key.lower() == name.lower()), None)

    def json(self):
        try:
            body = json.loads(self.content)
        except (UnicodeError, ValueError) as error:
            content_type = self.header("Content-Type") or "<missing>"
            raise AssertionError(f"HTTP {self.status} (Content-Type: {content_type}) returned invalid JSON") from error
        return Response(self.status, body, self.header("Idempotency-Replayed") == "true")


class Client:
    def __init__(self, root):
        self.url = urlsplit(validate_url(root))

    def start(self, method, path, body=None, *, actor="admin", request_key=None, headers=None):
        connection_class = http.client.HTTPSConnection if self.url.scheme == "https" else http.client.HTTPConnection
        conn = connection_class(self.url.hostname, self.url.port, timeout=25)
        base_headers = {"Accept": "application/json", "Origin": self.url.geturl()}
        if actor is not None:
            auth = principal(actor)
            base_headers |= {"Cookie": f"kufang_session={auth.session}", "X-CSRF-Token": auth.csrf}
        if request_key is not None:
            base_headers["Idempotency-Key"] = request_key
        if body is not None:
            base_headers["Content-Type"] = "application/json"
            if not isinstance(body, bytes):
                body = json.dumps(body, ensure_ascii=False, allow_nan=False).encode()
        try:
            conn.request(method, "/api/v1" + path, body, base_headers | (headers or {}))
        except Exception:
            conn.close()
            raise
        return conn

    def exchange(self, *args, **kwargs):
        conn = self.start(*args, **kwargs)
        try:
            response = conn.getresponse()
            return Exchange(response.status, response.read(), tuple(response.getheaders()))
        finally:
            conn.close()

    def send(self, *args, **kwargs):
        return self.exchange(*args, **kwargs).json()


class Case:
    def __init__(self, report, client, reader, seed, controller_dsn, adapter=None):
        self.result = report
        self.client = client
        self.db = reader
        self.seed = seed
        self.controller_dsn = controller_dsn
        self.adapter = adapter
        self.counter = 0

    def fixture(self, suffix="", **options):
        return Fixture(self.seed, self.result.name + suffix, **options)

    def check(self, predicate, label):
        self.result.assertions += 1
        if not predicate:
            raise AssertionError(label)

    def equal(self, actual, expected, label):
        self.check(actual == expected, f"{label}: expected {expected!r}; got {actual!r}")

    def request_key(self):
        self.counter += 1
        return ident(f"case/{self.result.name}/request/{self.counter}")

    def expect(self, response, status, *, code=None, field=None, replay=False):
        error = response.body.get("error")
        self.equal(response.status, status, f"HTTP status (response error {error!r})")
        self.equal(response.replay, replay, "idempotency replay header")
        if status >= 400:
            error = response.body.get("error", {})
            self.equal(set(response.body), {"error"}, "error envelope shape")
            self.equal(set(error), {"code", "field"}, "error members")
            if isinstance(code, tuple):
                self.check(error["code"] in code, f"expected one of {code}, got {error}")
            else:
                self.equal(error["code"], code, "machine code")
            self.equal(error["field"], field, "error field")
            self.result.denied += 1
            return error
        self.equal(set(response.body), {"data"}, "success envelope shape")
        self.result.allowed += 1
        return response.body["data"]

    def get(self, path, *, actor="admin", status=200, code=None, field=None, headers=None, **query):
        if "code_query" in query:
            query["code"] = query.pop("code_query")
        if query:
            path += "?" + urlencode(query)
        try:
            return self.expect(self.client.send("GET", path, actor=actor, headers=headers), status, code=code, field=field)
        except AssertionError as error:
            raise AssertionError(f"GET {path.partition('?')[0]}: {error}") from error

    def mutate(self, path, body, *, method="POST", status=201, code=None, field=None, actor="admin",
               request_key=None, headers=None, replay=False, stable=True):
        request_key = request_key or self.request_key()
        immutability = stable and (status >= 400 or replay)
        before = self.db.state_hash() if immutability else None
        response = self.client.send(method, path, body, actor=actor, request_key=request_key, headers=headers)
        try:
            result = self.expect(response, status, code=code, field=field, replay=replay)
        except AssertionError as error:
            raise AssertionError(f"{method} {path}: {error}") from error
        if immutability:
            self.equal(self.db.state_hash(), before, "denial or replay leaves committed business state unchanged")
        return result

    def posted(self, posted, *, kind, effects=None, line_count=None, original=None, places=None,
               effective=None, recorded=CLOCK, loans=None):
        self.equal(set(posted), {
            "eventId", "kind", "effectiveAt", "recordedAt", "businessDate", "lineCount", "placeIds",
            "originalId", "loanAllocationIds", "attachmentIds", "expiredLotIds",
        }, "Posted shape")
        self.check(isinstance(posted["eventId"], str) and re.fullmatch(r"[1-9][0-9]*", posted["eventId"])
                   and int(posted["eventId"]) <= 2**63-1, "bigint event ID is a canonical string")
        self.equal(posted["kind"], kind, "posted event kind")
        self.equal(posted["originalId"], original, "original event ID")
        self.equal(posted["recordedAt"], recorded, "recorded time")
        self.equal(posted["effectiveAt"], effective or recorded, "effective time")
        self.equal(posted["businessDate"], str(instant(posted["effectiveAt"]).astimezone(SITE).date()),
                   "site business date")
        if places is not None:
            self.equal(posted["placeIds"], sorted(places), "complete ordered event scope")
        if loans is not None:
            self.equal(posted["loanAllocationIds"], loans, "positional loan allocation IDs")
        counts = self.db.event_counts(posted["eventId"])
        self.equal(counts["audit"], 1, "one durable post audit")
        if line_count is not None:
            self.equal(posted["lineCount"], line_count, "wire line count")
            self.equal(counts["lines"], line_count, "durable line count")
        if effects is not None:
            self.effects(posted["eventId"], effects)
        return posted["eventId"]

    def effects(self, event, expected):
        from .db import key
        from .oracle import minor
        from collections import Counter

        observed = Counter((key(row), minor(row["qty"])) for row in self.db.effect(event))
        self.equal(observed, Counter(expected), "exact immutable physical legs")

    def reconcile(self):
        try:
            result = self.db.core()
        except Exception:
            self.result.reconciliation_failures += 1
            raise
        self.check(result is not None, "independently rebuilt stock, loan, damage and serial projections")
        return result


class Gates:
    def __init__(self, dsn, case):
        self.conn = connect(dsn)
        self.conn.execute("SET statement_timeout TO '8s'")
        self.case = case
        self.open = set()
        self.executor = ThreadPoolExecutor(max_workers=3)

    def __enter__(self):
        return self

    def __exit__(self, *_):
        try:
            self.conn.execute("SELECT pg_advisory_unlock_all()")
        finally:
            self.conn.close()
            self.executor.shutdown(wait=True, cancel_futures=True)

    def hold(self, label):
        case = self.case
        serial = case.request_key()
        key = int(hashlib.sha256(serial.encode()).hexdigest()[:8], 16) % (2**31 - 1) + 1
        if key in self.open:
            raise RuntimeError("duplicate gate key")
        if not self.conn.execute("SELECT pg_try_advisory_lock(%s,%s)", (GATE_CLASS, key)).fetchone()[0]:
            raise RuntimeError("test database gate is already owned")
        self.open.add(key)
        return {f"X-P3A-Gate-{label}": str(key)}

    @staticmethod
    def number(headers):
        return int(next(iter(headers.values())))

    def release(self, headers):
        key = self.number(headers)
        self.case.check(self.conn.execute("SELECT pg_advisory_unlock(%s,%s)",
                                         (GATE_CLASS, key)).fetchone()[0], "controller released its gate")
        self.open.remove(key)

    def wait_for(self, probe, description):
        deadline = time.monotonic() + 10
        while time.monotonic() < deadline:
            result = probe()
            if result:
                self.case.check(True, description)
                self.case.result.checkpoints.append({"checkpoint": description, "observation": result})
                return result
            # Poll only observation; passage through checkpoints is driven by locks.
            time.sleep(0.025)
        self.case.check(False, description + " timed out")

    def arrived(self, headers):
        key = self.number(headers)
        result = self.wait_for(lambda: self.conn.execute("""
            SELECT pid, locktype FROM pg_locks
            WHERE locktype='advisory' AND database=(SELECT oid FROM pg_database WHERE datname=current_database())
              AND classid=%s AND objid=%s AND objsubid=2 AND NOT granted
        """, (GATE_CLASS, key)).fetchone(), f"actual gate wait {key}")
        return result[0]

    def blocked_by(self, first):
        result = self.wait_for(lambda: self.conn.execute("""
            SELECT a.pid, a.wait_event_type, a.wait_event
            FROM pg_stat_activity a
            WHERE a.datname=current_database() AND %s=ANY(pg_blocking_pids(a.pid)) AND a.pid<>%s
            ORDER BY a.pid LIMIT 1
        """, (first, first)).fetchone(), f"peer blocked by writer {first}")
        return result[0]

    def terminate_staged_writer(self, headers, pid):
        self.terminate_waiter(headers, pid, require_xid=True)

    def terminate_waiter(self, headers, pid, *, require_xid):
        key = self.number(headers)
        self.case.check(key in self.open and (not require_xid or "X-P3A-Gate-Before-Commit" in headers),
                        "termination requires a controller-owned checkpoint")
        result = self.conn.execute("""
            SELECT pg_terminate_backend(l.pid,5000)
            FROM pg_locks l JOIN pg_stat_activity a USING (pid)
            WHERE l.pid=%s AND a.datname=current_database() AND (NOT %s OR a.backend_xid IS NOT NULL)
              AND l.locktype='advisory' AND l.classid=%s AND l.objid=%s AND l.objsubid=2
              AND NOT l.granted AND pg_backend_pid()=ANY(pg_blocking_pids(l.pid))
        """, (pid, require_xid, GATE_CLASS, key)).fetchone()
        self.case.equal(result, (True,), "terminated only the backend waiting on the controller's held gate")

    def start(self, *args, **kwargs):
        return self.executor.submit(self.case.client.send, *args, **kwargs)

    def parallel(self, operation, *args, **kwargs):
        return self.executor.submit(operation, *args, **kwargs)
