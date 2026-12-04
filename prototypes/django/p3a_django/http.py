import os
import re
from datetime import UTC, datetime
from decimal import localcontext
from typing import Any

from django.core.exceptions import RequestDataTooBig
from django.db import Error as DatabaseError
from django.db import transaction
from django.http import HttpRequest, JsonResponse
from django.urls import re_path
from psycopg import InterfaceError as DriverInterfaceError
from psycopg import OperationalError as DriverOperationalError

from . import commands, db, reads, wire
from .access import Access, authenticate
from .wire import Error

DEFAULT_CLOCK = "2026-10-15T16:00:00.000000Z"
GATE_NAMESPACE = 1345536257
RETRY_SQLSTATES = {"40001", "40P01"}
DATABASE_LIMITS = {"55P03", "57014"}

LOOKUP = wire.obj(itemId=wire.ID, placeId=wire.ID, asOf=wire.nullable(wire.INSTANT))


def page_limit(value: Any) -> int:
    result = int(wire.match(value, r"[1-9][0-9]{0,2}"))
    if result > 200:
        raise ValueError
    return result


READS = {
    "GET /items/{id}": wire.obj(),
    "GET /events/{E}": wire.obj(),
    "GET /loans/{E}": wire.obj(),
    "GET /places/{id}": wire.obj(),
    "GET /scan": wire.obj(code=wire.NONEMPTY),
    "GET /balances": LOOKUP,
    "GET /fefo": LOOKUP,
    "GET /losses": wire.obj(placeId=wire.ID, asOf=wire.nullable(wire.INSTANT)),
    "GET /holdings": wire.obj(
        **wire.FILTER_FIELDS,
        cursor=wire.nullable(wire.NONEMPTY),
        limit=wire.Optional(wire.scalar(page_limit), 50),
    ),
}
CREATED = {
    "POST /items",
    "POST /lots",
    "POST /units/tracked",
    "POST /counts",
    "POST /counts/{id}/confirm",
    "POST /openings/replace",
    *commands.inventory.MOVEMENTS,
}
ROUTES = [
    (method, route, re.compile(path.replace("{id}", "(?P<id>[^/]+)").replace("{E}", "(?P<E>[^/]+)")))
    for route in (*READS, *wire.WRITES)
    for method, path in [route.split(" ", 1)]
]


def _transport(request: HttpRequest, write: bool) -> Any:
    if not write:
        return None
    if (
        request.content_type != "application/json"
        or (request.content_params or {}).get("charset", "utf-8").lower() != "utf-8"
    ):
        raise Error("UNSUPPORTED_MEDIA")
    try:
        body = request.body
    except RequestDataTooBig:
        raise Error("LIMIT") from None
    if len(body) > wire.MAX_BODY:
        raise Error("LIMIT")
    return wire.parse_json(body)


class Harness:
    def __init__(self, request: HttpRequest):
        self.request = request
        self.enabled = os.environ.get("KUFANG_P3A_TEST_HOOKS") == "1"

    def _clock_override(self) -> datetime:
        value = self.request.headers.get("X-P3A-Clock", DEFAULT_CLOCK)
        try:
            parsed = wire.parse_instant(value)
        except (ValueError, OverflowError):
            raise Error("INVALID_TIME") from None
        if wire.instant(parsed) != value:
            raise Error("INVALID_TIME")
        return parsed

    def auth_clock(self) -> datetime:
        # The hook has no visible validation or effect until the caller is authenticated.
        if self.enabled:
            try:
                return self._clock_override()
            except Error:
                return datetime.fromisoformat(DEFAULT_CLOCK)
        return datetime.now(UTC)

    def clock(self) -> datetime:
        return self._clock_override() if self.enabled else datetime.now(UTC)

    def checkpoint(self, label: str) -> None:
        if not self.enabled:
            return
        gate = self.request.headers.get("X-P3A-Gate-" + label)
        if gate is None:
            return
        if not re.fullmatch(r"[1-9][0-9]{0,9}", gate) or int(gate) > wire.MAX_VERSION:
            raise Error("INVALID_FIELD")
        db.run("SELECT pg_advisory_xact_lock(%s::integer, %s::integer)", (GATE_NAMESPACE, int(gate)))

    def before_commit(self, attempt: int) -> None:
        self.checkpoint("Before-Commit")
        if not self.enabled:
            return
        match self.request.headers.get("X-P3A-Fault"):
            case "rollback-before-commit":
                raise Error("RETRYABLE")
            case "deadlock-once-before-commit" if attempt == 0:
                db.run(
                    "DO $$ BEGIN RAISE EXCEPTION 'synthetic deadlock abort' USING ERRCODE = '40P01'; END $$"
                )
            case "serialization-always-before-commit" | "serialization-once-before-commit" as fault if (
                attempt == 0 or fault == "serialization-always-before-commit"
            ):
                db.run(
                    "DO $$ BEGIN RAISE EXCEPTION 'synthetic serialization abort' USING ERRCODE = '40001'; END $$"
                )

    def after_commit(self) -> None:
        if self.enabled and "X-P3A-Gate-After-Commit" in self.request.headers:
            with transaction.atomic():
                self.checkpoint("After-Commit")


def _normal_target(target: dict) -> dict:
    return wire.normalized(
        wire.obj(**{field: wire.E if field == "E" else wire.ID for field in target}), target
    )


def _read(request: HttpRequest, harness: Harness, route: str, raw_target: dict) -> dict:
    db.run("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY")
    actor = authenticate(request, harness.auth_clock(), write=False)
    target = _normal_target(raw_target)
    duplicates: list[tuple[str | int, ...]] = [
        (name,) for name, values in request.GET.lists() if len(values) != 1
    ]
    filters = wire.normalized(READS[route], request.GET.dict(), duplicates)
    now = harness.clock()
    # Authentication has established the snapshot without taking writer guards.
    harness.checkpoint("Read-Snapshot")
    return reads.get(Access(actor), route, target, filters, now)


def _write(
    request: HttpRequest,
    harness: Harness,
    route: str,
    raw_target: dict,
    raw: Any,
    attempt: int,
) -> tuple[int, dict, bool]:
    target_account = None
    if route == "PUT /admin/grants" and isinstance(raw, dict):
        candidate = raw.get("accountId")
        if isinstance(candidate, str) and wire.UUID_PATTERN.fullmatch(candidate):
            target_account = candidate
    actor = authenticate(request, harness.auth_clock(), write=True, account_to_change=target_account)
    target = _normal_target(raw_target)
    scope_violations = wire.count_scope_violations(raw) if route == "POST /counts" else None
    body = wire.normalized(wire.WRITES[route], raw, scope_violations)
    count = sum(len(line.get("allocations", [])) for line in body.get("lines", []))
    if count > 5000:
        raise Error("LIMIT")
    key = request.headers.get("Idempotency-Key", "")
    if not wire.UUID_PATTERN.fullmatch(key):
        raise Error("INVALID_FIELD")
    request_hash = wire.digest({"contractVersion": 1, "command": route, "target": target, "input": body})
    db.advisory("request_receipt", f"{actor}/{route}/{key}")
    harness.checkpoint("After-Claim")
    access = Access(actor)
    scope = commands.discover(access, route, target, body)
    prior = db.one(
        "SELECT digest,http_status,targets::text AS targets_text,response::text AS response_text "
        "FROM request_receipt WHERE actor_id = %s AND command = %s AND request_key = %s",
        (actor, route, key),
    )
    if prior:
        status, response = commands.replay(prior, access, request_hash)
        authenticate(request, harness.auth_clock(), write=False)
        return status, response, True
    result = commands.execute(
        access,
        route,
        target,
        body,
        scope,
        harness.clock,
        harness.checkpoint,
        submitted_indices=wire.submitted_row_indices(route, raw),
        damage_fields=wire.submitted_damage_fields(raw),
    )
    status = 201 if route in CREATED else 200
    response = {"data": result}
    db.insert(
        "request_receipt",
        {
            "actor_id": actor,
            "command": route,
            "request_key": key,
            "digest": request_hash,
            "targets": db.jsonb(scope.wire()),
            "response": db.jsonb(response),
            "http_status": status,
        },
    )
    harness.before_commit(attempt)
    authenticate(request, harness.auth_clock(), write=False)
    return status, response, False


def _database_unavailable(exc: DatabaseError, sqlstate: str | None) -> bool:
    # psycopg may report a closed socket without a server SQLSTATE.
    if sqlstate is None:
        return isinstance(exc.__cause__, (DriverOperationalError, DriverInterfaceError))
    return sqlstate in DATABASE_LIMITS or sqlstate.startswith(("57P", "08"))


def api(request: HttpRequest, path: str) -> JsonResponse:
    write = request.method != "GET"
    harness = Harness(request)
    try:
        for method, template, pattern in ROUTES:
            if request.method == method and (match := pattern.fullmatch(path)):
                route, target = template, match.groupdict()
                break
        else:
            raise Error("NOT_FOUND")
        raw = _transport(request, write)
        for attempt in range(3):
            try:
                with localcontext(prec=70), transaction.atomic():
                    if write:
                        status, response, replayed = _write(request, harness, route, target, raw, attempt)
                    else:
                        status, response, replayed = (
                            200,
                            {"data": _read(request, harness, route, target)},
                            False,
                        )
            except DatabaseError as exc:
                sqlstate = getattr(exc.__cause__, "sqlstate", None)
                if sqlstate in RETRY_SQLSTATES and attempt < 2:
                    continue
                if sqlstate in RETRY_SQLSTATES or _database_unavailable(exc, sqlstate):
                    # On connection loss the client replays the key to resolve any uncertain commit.
                    raise Error("RETRYABLE") from None
                constraint = getattr(getattr(exc.__cause__, "diag", None), "constraint_name", None)
                if constraint == "one_current_physical_serial":
                    raise Error("DEPENDENCY") from None
                raise
            if write:
                try:
                    harness.after_commit()
                except DatabaseError as exc:
                    if _database_unavailable(exc, getattr(exc.__cause__, "sqlstate", None)):
                        raise Error("RETRYABLE") from None
                    raise
            reply = JsonResponse(response, status=status)
            reply["Cache-Control"] = "private, no-store"
            if replayed:
                reply["Idempotency-Replayed"] = "true"
            return reply
        raise Error("RETRYABLE")
    except Error as exc:
        return JsonResponse(
            {"error": {"code": exc.code, "field": exc.field}},
            status=exc.status,
            headers={"Cache-Control": "private, no-store"},
        )


urlpatterns = [re_path(r"^api/v1(?P<path>/.*)$", api)]
