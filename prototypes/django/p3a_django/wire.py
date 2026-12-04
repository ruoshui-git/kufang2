import hashlib
import json
import re
from collections.abc import Callable
from datetime import UTC, date, datetime, timedelta
from decimal import Decimal
from typing import Any

import rfc8785

MAX_VERSION = 2147483647
MAX_BODY = 16 * 1024**2
CONDITION = ("fit", "damaged")
EXPIRY = ("none", "valid", "expired", "uncertain", "unknown")
UUID_PATTERN = re.compile(r"[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}")
INSTANT_PATTERN = re.compile(
    r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?"
    r"(?:Z|[+-](?:(?:0[0-9]|1[0-3]):[0-5][0-9]|14:00))"
)
MIN_SITE_INSTANT = datetime(1, 1, 1, 4, 56, 2, tzinfo=UTC)
MAX_SITE_INSTANT = datetime(9999, 12, 31, 23, 59, 59, 999999, tzinfo=UTC)
OMITTED = object()
STATUS = {
    "BAD_JSON": 400,
    "LIMIT": 413,
    "UNSUPPORTED_MEDIA": 415,
    "UNAUTHENTICATED": 401,
    "FORBIDDEN": 403,
    "CSRF": 403,
    "NOT_FOUND": 404,
    "INVALID_FIELD": 422,
    "UNREPRESENTABLE_QTY": 422,
    "ALLOCATION_MISMATCH": 422,
    "INVALID_TIME": 422,
    "RETRYABLE": 503,
}


class Error(Exception):
    def __init__(self, code: str, field: str | None = None):
        self.code = code
        self.field = field
        self.status = STATUS.get(code, 409)
        super().__init__(code, field)


def _pointer_segment(part: str | int) -> str:
    return str(part).replace("~", "~0").replace("/", "~1")


def pointer(parts: tuple[str | int, ...]) -> str | None:
    return "".join("/" + _pointer_segment(part) for part in parts) or None


def path_order(parts: tuple[str | int, ...]) -> tuple:
    return tuple(
        (0, part) if isinstance(part, int) else (1, _pointer_segment(part).encode()) for part in parts
    )


type FieldPath = tuple[str | int, ...]
type FieldViolation = tuple[FieldPath, str]


def invalid_field(path: FieldPath) -> FieldViolation:
    return (path, "INVALID_FIELD")


class Invalid(ValueError):
    def __init__(self, violations: list[FieldViolation]):
        self.violations = violations


class InvalidSiteTime(ValueError):
    pass


type Validator = Callable[[Any, tuple[str | int, ...]], Any]


def scalar(fn: Callable[[Any], Any]) -> Validator:
    def validate(value: Any, path: tuple) -> Any:
        try:
            return fn(value)
        except InvalidSiteTime:
            raise Invalid([(path, "INVALID_TIME")]) from None
        except (ValueError, OverflowError, TypeError):
            raise Invalid([invalid_field(path)]) from None

    return validate


def nul_paths(raw: Any, path: tuple[str | int, ...] = ()):
    if isinstance(raw, str) and "\x00" in raw:
        yield path
    elif isinstance(raw, list):
        for index, value in enumerate(raw):
            yield from nul_paths(value, (*path, index))
    elif isinstance(raw, dict):
        for name, value in raw.items():
            member = (*path, name)
            if "\x00" in name:
                yield member
            yield from nul_paths(value, member)


def normalized(schema: Validator, raw: Any, extra: list[tuple[str | int, ...]] | None = None) -> Any:
    errors = [invalid_field(path) for path in nul_paths(raw)]
    errors.extend(invalid_field(path) for path in extra or [])
    result = None
    try:
        result = schema(raw, ())
    except Invalid as exc:
        errors.extend(exc.violations)
    if errors:
        path, code = min(errors, key=lambda issue: (path_order(issue[0]), issue[1]))
        raise Error(code, pointer(path))
    return result


def count_scope_violations(raw: Any) -> list[FieldPath]:
    if not isinstance(raw, dict):
        return []
    places, observations = raw.get("placeIds"), raw.get("observations")
    if not isinstance(places, list) or not isinstance(observations, list):
        return []
    selected = {place for place in places if isinstance(place, str)}
    violations: list[FieldPath] = []
    for index, observation in enumerate(observations):
        key = observation.get("key") if isinstance(observation, dict) else None
        place = key.get("placeId") if isinstance(key, dict) else None
        if isinstance(place, str) and UUID_PATTERN.fullmatch(place) and place not in selected:
            violations.append(("observations", index, "key", "placeId"))
    return violations


def canonical(value: Any) -> bytes:
    return rfc8785.dumps(value)


def digest(value: Any) -> str:
    return hashlib.sha256(canonical(value)).hexdigest()


def instant(value: datetime) -> str:
    return value.astimezone(UTC).isoformat(timespec="microseconds").replace("+00:00", "Z")


def parse_instant(value: str) -> datetime:
    if not INSTANT_PATTERN.fullmatch(value) or value.endswith("-00:00"):
        raise ValueError
    parsed = datetime.fromisoformat(value).astimezone(UTC)
    # fromisoformat rejects invalid Gregorian dates, leap seconds, and 24:00.
    if not MIN_SITE_INSTANT <= parsed <= MAX_SITE_INSTANT:
        raise InvalidSiteTime
    return parsed


def date_string(value: Any) -> str:
    value = match(value, r"[0-9]{4}-[0-9]{2}-[0-9]{2}")
    return date.fromisoformat(value).isoformat()


def decimal(value: Decimal) -> str:
    if not value:
        return "0"
    fixed = format(value, "f")
    return fixed.rstrip("0").rstrip(".") if "." in fixed else fixed


def exact(value: Any, digits: int, scale: int, positive: bool = False) -> str:
    value = match(value, r"-?(0|[1-9][0-9]*)([.][0-9]+)?")
    integer, _, fraction = value.lstrip("-").partition(".")
    fraction = fraction.rstrip("0")
    if len(integer) > digits or len(fraction) > scale:
        raise ValueError
    result = integer + ("." + fraction if fraction else "")
    if result != "0" and value.startswith("-"):
        result = "-" + result
    if positive and (result == "0" or result.startswith("-")):
        raise ValueError
    return result


def match(value: Any, pattern: str | re.Pattern[str]) -> str:
    if not isinstance(value, str) or not re.fullmatch(pattern, value):
        raise ValueError
    return value


def text(value: Any) -> str:
    if not isinstance(value, str) or "\x00" in value:
        raise ValueError
    return value


def nonempty(value: Any) -> str:
    result = text(value)
    if not result.strip(" "):
        raise ValueError
    return result


def enum(*values: str) -> Validator:
    def parse(value: Any) -> str:
        if value not in values:
            raise ValueError
        return value

    return scalar(parse)


def integer(value: Any, least: int = 0) -> int:
    if type(value) is not int or not least <= value <= MAX_VERSION:
        raise ValueError
    return value


def event_id(value: Any) -> str:
    result = match(value, r"[1-9][0-9]{0,18}")
    if int(result) > 9223372036854775807:
        raise ValueError
    return result


def boolean(value: Any) -> bool:
    if type(value) is not bool:
        raise ValueError
    return value


class Optional:
    def __init__(self, validator: Validator, default: Any):
        self.validator = validator
        self.default = default


def nullable(validator: Validator) -> Optional:
    return Optional(lambda obj, path: validator(obj, path) if obj is not None else None, None)


def obj(**fields: Validator | Optional) -> Validator:
    def validate(value: Any, path: tuple) -> dict:
        if not isinstance(value, dict):
            raise Invalid([invalid_field(path)])
        errors = [invalid_field((*path, name)) for name in value.keys() - fields.keys()]
        result = {}
        for name, field in fields.items():
            if name not in value:
                if isinstance(field, Optional):
                    if field.default is not OMITTED:
                        result[name] = field.default
                else:
                    errors.append(invalid_field((*path, name)))
                continue
            try:
                validator = field.validator if isinstance(field, Optional) else field
                result[name] = validator(value[name], (*path, name))
            except Invalid as exc:
                errors.extend(exc.violations)
        if errors:
            raise Invalid(errors)
        return result

    return validate


def array(
    validator: Validator,
    *,
    order: Callable[[Any], Any] | None = None,
    minimum: int = 0,
    maximum: int | None = None,
) -> Validator:
    def validate(value: Any, path: tuple) -> list:
        if not isinstance(value, list) or len(value) < minimum:
            raise Invalid([invalid_field(path)])
        if maximum is not None and len(value) > maximum:
            raise Error("LIMIT")
        results = []
        errors = []
        seen = set()
        for index, element in enumerate(value):
            try:
                parsed = validator(element, (*path, index))
                if order:
                    key = order(parsed)
                    if key in seen:
                        errors.append(invalid_field((*path, index)))
                    seen.add(key)
                results.append(parsed)
            except Invalid as exc:
                errors.extend(exc.violations)
        if errors:
            raise Invalid(errors)
        return sorted(results, key=order) if order else results

    return validate


def key_order(key: dict) -> tuple:
    return (key["placeId"], key["itemId"], key["condition"], key.get("lotId") or "", key.get("unitId") or "")


def key_of(row: dict) -> tuple:
    return key_order(row["key"])


def grant_order(grant: dict) -> tuple:
    return (grant["name"], grant.get("placeId") or "")


def conversion_order(conversion: dict) -> str:
    return conversion["entryUnit"]


def submitted_row_indices(route: str, raw: dict) -> tuple[int, ...]:
    order: Callable[[dict], Any]
    if route in {"POST /counts", "POST /openings/replace", "POST /events/{E}/corrections"}:
        field = {
            "POST /counts": "observations",
            "POST /openings/replace": "targets",
            "POST /events/{E}/corrections": "adjustments",
        }[route]
        order = key_of
    elif route in {"POST /items", "PUT /items/{id}"}:
        field, order = "conversions", conversion_order
    elif route == "PUT /admin/grants":
        field, order = "grants", grant_order
    else:
        return ()
    rows = raw.get(field, [])
    return tuple(sorted(range(len(rows)), key=lambda index: order(rows[index])))


def submitted_damage_fields(raw: dict) -> dict[str, dict[int, str]]:
    allocations = [
        (f"/lines/{line}/allocations/{index}", allocation)
        for line, row in enumerate(raw.get("lines", []))
        for index, allocation in enumerate(row.get("allocations", []))
    ]
    adjustments = [(f"/adjustments/{index}", row) for index, row in enumerate(raw.get("adjustments", []))]
    return {
        base: {
            int(source["deltaId"]): f"{base}/damageFrom/{index}"
            for index, source in enumerate(row["damageFrom"])
        }
        for base, row in allocations + adjustments
        if row.get("damageFrom")
    }


ASCII_LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")
ID = scalar(lambda v: match(v, UUID_PATTERN))
E = scalar(event_id)
TEXT = scalar(text)
NONEMPTY = scalar(nonempty)
CODE = scalar(lambda v: match(v, r"[A-Z0-9][A-Z0-9._:/-]{0,95}"))
ALIASES = array(CODE, order=lambda v: v)
DATE = scalar(date_string)
INSTANT = scalar(lambda v: instant(parse_instant(v)))
HASH = scalar(lambda v: match(v, r"[a-f0-9]{64}"))
QTY = scalar(lambda v: exact(v, 15, 6))
FACTOR = scalar(lambda v: exact(v, 9, 12, True))
BOOL = scalar(boolean)
REV = scalar(integer)
VERSION = scalar(lambda v: integer(v, 1))
IDS = array(ID, order=lambda v: v, minimum=1)
DAMAGE = array(obj(deltaId=E, qty=QTY), order=lambda v: int(v["deltaId"]))
KEY = obj(placeId=ID, itemId=ID, lotId=nullable(ID), unitId=nullable(ID), condition=enum(*CONDITION))
ALLOCATION = obj(lotId=nullable(ID), unitId=nullable(ID), qty=QTY, damageFrom=Optional(DAMAGE, []))
LINE: dict[str, Validator | Optional] = dict(
    itemId=ID, entryUnit=TEXT, qty=QTY, allocations=array(ALLOCATION, minimum=1, maximum=5000)
)
AT: dict[str, Validator | Optional] = dict(
    effectiveAt=nullable(INSTANT), note=nullable(TEXT), replacesCorrectionId=nullable(E)
)
EVIDENCE = obj(uploadId=ID, filename=TEXT, required=BOOL)
ITEM: dict[str, Validator | Optional] = dict(
    code=CODE,
    aliases=ALIASES,
    name=TEXT,
    description=TEXT,
    category=nullable(TEXT),
    variant=nullable(TEXT),
    baseUnit=TEXT,
    tracking=enum("none", "lot", "serial"),
    isSet=BOOL,
    compositionNote=nullable(TEXT),
    conversions=array(obj(entryUnit=TEXT, factor=FACTOR), order=conversion_order),
)
LOT: dict[str, Validator | Optional] = dict(
    manufacturedOn=nullable(DATE),
    precision=enum("day", "month", "range", "unknown"),
    first=nullable(DATE),
    last=nullable(DATE),
    sourceNote=nullable(TEXT),
)
SCOPED = (
    "read",
    "receipt",
    "issue",
    "dispose",
    "transfer",
    "lend",
    "settle",
    "damage",
    "repair",
    "count",
    "adjust",
    "correct",
    "recover_custody",
    "backdate",
    "commission",
    "retire_place",
    "approve",
    "report",
    "attach",
)
GLOBAL = ("catalog_read", "catalog_write", "manage_grants")


def command_lines(**extra: Validator | Optional) -> Validator:
    return array(obj(**LINE, **extra), minimum=1, maximum=1000)


TRANSFER_LINE = obj(**LINE, **{"from": ID}, to=ID, condition=enum(*CONDITION))


def transfer_line(value: Any, path: tuple[str | int, ...]) -> dict:
    errors = []
    if isinstance(value, dict) and isinstance(value.get("from"), str):
        origin = value["from"]
        if origin == value.get("to") and UUID_PATTERN.fullmatch(origin):
            errors.append(invalid_field((*path, "to")))
    try:
        result = TRANSFER_LINE(value, path)
    except Invalid as exc:
        raise Invalid(errors + exc.violations) from None
    if errors:
        raise Invalid(errors)
    return result


def holding_rows(**extra: Validator | Optional) -> Validator:
    return array(obj(key=KEY, **extra), order=key_of, maximum=1000)


WRITES = {
    "PUT /admin/grants": obj(
        accountId=ID,
        grants=array(
            obj(name=enum(*SCOPED, *GLOBAL), placeId=nullable(ID), mode=enum("deny", "direct", "approval")),
            order=grant_order,
        ),
    ),
    "POST /items": obj(id=ID, **ITEM),
    "PUT /items/{id}": obj(
        **(ITEM | {"aliases": Optional(ALIASES, OMITTED)}), expectedVersion=VERSION, retired=BOOL
    ),
    "POST /lots": obj(id=ID, itemId=ID, code=TEXT, **LOT),
    "PUT /lots/{id}": obj(expectedVersion=VERSION, **LOT),
    "POST /units/tracked": obj(id=ID, itemId=ID, assetTag=TEXT, manufacturerSerial=nullable(TEXT)),
    "POST /places/{id}/retire": obj(expectedRevision=REV),
    "POST /receipts": obj(
        **AT,
        donorId=nullable(ID),
        declared=nullable(obj(amount=QTY, currency=scalar(lambda v: match(v, r"[A-Z]{3}")))),
        lines=command_lines(to=ID),
        evidence=Optional(array(EVIDENCE, order=lambda v: v["uploadId"]), []),
    ),
    "POST /issues": obj(
        **AT,
        purpose=enum("distribution", "dispose", "loss"),
        lines=command_lines(**{"from": ID}, condition=enum(*CONDITION), confirmExpired=Optional(BOOL, False)),
    ),
    "POST /transfers": obj(**AT, lines=array(transfer_line, minimum=1, maximum=1000)),
    "POST /loans": obj(
        **AT,
        memberId=ID,
        dueOn=nullable(DATE),
        lines=command_lines(**{"from": ID}, loanAllocationIds=array(ID)),
    ),
    "POST /settlements": obj(
        **AT,
        lines=array(
            obj(
                loanAllocationId=ID,
                memberId=ID,
                qty=QTY,
                lotId=nullable(ID),
                unitId=nullable(ID),
                outcome=enum("returned", "damaged", "lost"),
                to=nullable(ID),
            ),
            minimum=1,
            maximum=1000,
        ),
    ),
    "POST /custody-recoveries": obj(
        **AT,
        unitId=ID,
        sourceEventId=E,
        loanAllocationId=nullable(ID),
        fromState=enum("on_loan", "lost"),
        to=ID,
        condition=enum(*CONDITION),
        reason=NONEMPTY,
    ),
    "POST /damage": obj(**AT, lines=command_lines(**{"from": ID}, to=ID)),
    "POST /repairs": obj(**AT, lines=command_lines(**{"from": ID}, to=ID)),
    "POST /events/{E}/corrections": obj(
        **AT,
        reason=NONEMPTY,
        mode=enum("reverse", "adjust", "provenance"),
        adjustments=Optional(holding_rows(delta=QTY, damageFrom=Optional(DAMAGE, [])), []),
    ),
    "POST /counts": obj(
        id=ID,
        placeIds=IDS,
        observedAt=nullable(INSTANT),
        observations=holding_rows(qty=QTY, reason=nullable(TEXT), damageFrom=Optional(DAMAGE, [])),
    ),
    "POST /counts/{id}/confirm": obj(reviewDigest=HASH),
    "POST /openings/replace": obj(roomId=ID, expectedRevision=REV, targets=holding_rows(qty=QTY)),
    "POST /rooms/{id}/go-live": obj(expectedRevision=REV),
}

FILTER_FIELDS = dict(
    placeId=nullable(ID),
    itemId=nullable(ID),
    lotId=nullable(ID),
    unitId=nullable(ID),
    condition=nullable(enum(*CONDITION)),
    expiry=nullable(enum(*EXPIRY)),
    # Search preserves whitespace, including a query made entirely of spaces.
    q=nullable(scalar(lambda v: match(text(v), r"[\s\S]+").translate(ASCII_LOWER))),
    asOf=nullable(INSTANT),
)


def parse_json(body: bytes) -> Any:
    def pairs(entries: list) -> dict:
        result = {}
        for key, value in entries:
            key.encode()
            if key in result:
                raise ValueError
            result[key] = value
        return result

    def invalid_constant(_: str) -> Any:
        raise ValueError

    def checked(obj: Any) -> None:
        if isinstance(obj, str):
            obj.encode()
        elif isinstance(obj, list):
            for entry in obj:
                checked(entry)
        elif isinstance(obj, dict):
            for entry in obj.values():
                checked(entry)

    def parse_int(token: str) -> int | Decimal:
        # Keep signed tokens and out-of-range integers distinguishable from wire integers.
        return Decimal(token) if token.startswith("-") or len(token) > 10 else int(token)

    try:
        parsed = json.loads(
            body.decode("utf-8"),
            object_pairs_hook=pairs,
            parse_int=parse_int,
            parse_float=Decimal,
            parse_constant=invalid_constant,
        )
        checked(parsed)
        return parsed
    except (UnicodeError, ValueError, RecursionError, ArithmeticError):
        raise Error("BAD_JSON") from None


def applied_time(wire: str | None, now: datetime) -> tuple[datetime, bool]:
    if wire is None:
        return now, False
    explicit = parse_instant(wire)
    if explicit - now > timedelta(minutes=5):
        raise Error("INVALID_TIME")
    return min(now, explicit), explicit < now
