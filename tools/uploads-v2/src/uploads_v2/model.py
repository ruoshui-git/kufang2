"""Shared validation and v1 wire representations."""

from __future__ import annotations

import hashlib
import json
import re
from collections.abc import Iterable
from datetime import UTC, datetime
from decimal import Decimal, InvalidOperation, localcontext
from pathlib import Path
from typing import Any, Literal, TypedDict, cast
from uuid import NAMESPACE_URL, UUID, uuid5

type Object = dict[str, Any]
type Key = tuple[str, str, str, str | None, str | None]

SYSTEM = "kufang-uploads"
MAX_BODY = 16 * 1024 * 1024
MAX_ROWS = 1_000
MAX_INT = 2**31 - 1
HEX = re.compile(r"[0-9a-f]{64}")
CODE = re.compile(r"[A-Z0-9][A-Z0-9._:/-]{0,95}")
INSTANT = re.compile(
    r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-5][0-9]"
    r"(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})"
)
NUMBER = re.compile(r"[0-9]+(?:\.[0-9]+)?")
WIRE_NUMBER = re.compile(r"(?:0|[1-9][0-9]*)(?:\.[0-9]+)?")
UNITS = {"Nos": "ea", "个": "ea", "ea": "ea", "Pound": "lb", "lb": "lb"}


class InputError(Exception):
    def __init__(self, message: str, code: str = "INVALID_INPUT") -> None:
        super().__init__(message)
        self.code = code


class JsonBodyLimit(InputError):
    def __init__(self, message: str) -> None:
        super().__init__(message, "LIMIT")


class HoldingKey(TypedDict):
    placeId: str
    itemId: str
    condition: Literal["fit", "damaged"]
    lotId: str | None
    unitId: str | None


class Target(TypedDict):
    key: HoldingKey
    qty: str


def object_(value: Any, context: str) -> Object:
    if not isinstance(value, dict):
        raise InputError(f"{context} must be an object")
    return value


def array(value: Any, context: str) -> list[Any]:
    if not isinstance(value, list):
        raise InputError(f"{context} must be an array")
    return value


def records(value: Any, context: str) -> list[Object]:
    return [object_(row, context) for row in array(value, context)]


def string(value: Any, context: str) -> str:
    if not isinstance(value, str) or not value.strip() or "\x00" in value:
        raise InputError(f"{context} must be nonblank text")
    return value


def boolean(value: Any, context: str) -> bool:
    if not isinstance(value, bool):
        raise InputError(f"{context} must be a boolean")
    return value


def integer(value: Any, context: str, minimum: int = 0) -> int:
    if type(value) is not int or not minimum <= value <= MAX_INT:
        raise InputError(f"{context} must be a bounded integer")
    return value


def ident(value: Any, context: str) -> str:
    if isinstance(value, str):
        try:
            if str(UUID(value)) == value:
                return value
        except ValueError:
            pass
    raise InputError(f"{context} must be a lowercase UUID")


def digest(value: Any, context: str) -> str:
    if not isinstance(value, str) or not HEX.fullmatch(value):
        raise InputError(f"{context} must be a lowercase SHA-256 digest")
    return value


def code(value: Any) -> str:
    if not isinstance(value, str) or not CODE.fullmatch(value):
        raise InputError("an explicit canonical item code or valid alias is required")
    return value


def sha(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def file_sha(path: Path) -> str:
    with path.open("rb") as handle:
        return hashlib.file_digest(handle, "sha256").hexdigest()


def parse(data: bytes) -> Any:
    def unique(pairs: list[tuple[str, Any]]) -> Object:
        value: Object = {}
        for key, member in pairs:
            if key in value:
                raise InputError("repeated JSON member")
            value[key] = member
        return value

    def nonfinite(_: str) -> None:
        raise InputError("non-finite JSON number")

    try:
        return json.loads(
            data.decode("utf-8-sig"),
            object_pairs_hook=unique,
            parse_float=Decimal,
            parse_constant=nonfinite,
        )
    except (UnicodeError, ValueError, RecursionError) as exc:
        raise InputError("invalid UTF-8 JSON") from exc


def read_object(path: Path) -> Object:
    return object_(parse(path.read_bytes()), "JSON document")


def canonical(value: Any) -> bytes:
    """RFC 8785 for the wire's strings, booleans, null and safe integer subset."""

    def normalize(node: Any) -> Any:
        if isinstance(node, dict):
            return {
                key: normalize(node[key])
                for key in sorted(node, key=lambda key: key.encode("utf-16be"))
            }
        if isinstance(node, (list, tuple)):
            return [normalize(member) for member in node]
        if node is None or isinstance(node, (str, bool)):
            return node
        if type(node) is int and abs(node) <= 2**53 - 1:
            return node
        raise InputError(
            "canonical JSON accepts only safe integers; use decimal strings"
        )

    try:
        return json.dumps(
            normalize(value), ensure_ascii=False, separators=(",", ":")
        ).encode()
    except (UnicodeError, RecursionError) as exc:
        raise InputError("invalid Unicode or nesting in canonical JSON") from exc


def stable(kind: str, *parts: str | None) -> str:
    return str(
        uuid5(
            NAMESPACE_URL,
            "urn:kufang:intake:" + canonical([SYSTEM, kind, *parts]).decode(),
        )
    )


def normalize_review(plan: Object) -> Object:
    if plan.get("schemaVersion") == 2:
        from .transaction import normalize_transaction

        return normalize_transaction(plan)
    if "observations" not in plan:
        return plan
    rows = records(plan["observations"], "plan observations")
    return {
        **plan,
        "observations": [
            {
                **row,
                "resolveReview": boolean(
                    row.get("resolveReview", False), "review resolution flag"
                ),
            }
            for row in rows
        ],
    }


def review_digest(plan: Object) -> str:
    return sha(
        canonical(
            {
                "schemaVersion": plan.get("schemaVersion", 1),
                "plan": normalize_review(plan),
            }
        )
    )


def instant(value: Any) -> str:
    if not isinstance(value, str) or not INSTANT.fullmatch(value):
        raise InputError("an offset-bearing ISO instant with seconds is required")
    if value.endswith("-00:00") or (
        value[-1] != "Z" and (value[-2:] > "59" or value[-5:] > "14:00")
    ):
        raise InputError("invalid UTC offset")
    try:
        result = (
            datetime.fromisoformat(value)
            .astimezone(UTC)
            .isoformat(timespec="microseconds")
            .replace("+00:00", "Z")
        )
        if result < "0001-01-01T04:56:02.000000Z":
            raise InputError(
                "instant is before the supported site-date floor", "INVALID_TIME"
            )
        return result
    except (ValueError, OverflowError) as exc:
        raise InputError("invalid ISO instant") from exc


def quantity(
    value: Any, scale: int = 6, *, wire: bool = False, aggregate: bool = False
) -> Decimal:
    if isinstance(value, bool) or not isinstance(value, (str, int, Decimal)):
        raise InputError("quantity must be an exact decimal")
    spelling = str(value).strip()
    if isinstance(value, Decimal):
        if (
            not value.is_finite()
            or value.is_signed()
            or (not aggregate and value.adjusted() > 14)
        ):
            raise InputError("quantity is outside the supported range")
        if value and value.adjusted() < -scale:
            raise InputError("quantity is outside the supported scale")
        # Limit the expansion of JSON exponents before formatting.
        spelling = decimal_text(value)
    if wire and (not isinstance(value, str) or not WIRE_NUMBER.fullmatch(value)):
        raise InputError("basis quantity must be a wire decimal string")
    if not NUMBER.fullmatch(spelling):
        raise InputError("invalid nonnegative decimal quantity")
    try:
        amount = Decimal(spelling)
    except InvalidOperation as exc:
        raise InputError("invalid decimal quantity") from exc
    if (not aggregate and amount >= 10**15) or len(
        decimal_text(amount).partition(".")[2]
    ) > scale:
        raise InputError("quantity is outside the supported magnitude or scale")
    return amount


def decimal_text(amount: Decimal) -> str:
    if not amount:
        return "0"
    value = format(amount, "f")
    return value.rstrip("0").rstrip(".") if "." in value else value


def exact_sum(values: Iterable[Decimal]) -> Decimal:
    amounts = tuple(values)
    # Set enough precision for all six places and any carry across the sum.
    digits = max((value.adjusted() + 1 for value in amounts), default=1)
    with localcontext(prec=max(1, digits) + len(str(len(amounts))) + 6):
        return sum(amounts, Decimal(0))


def base_unit(value: Any) -> str:
    if not isinstance(value, str) or value not in UNITS:
        raise InputError("unknown stock unit; review the mapping")
    return UNITS[value]


def key_tuple(raw: Object) -> Key:
    condition = raw.get("condition")
    if condition not in ("fit", "damaged") or set(raw) != {
        "placeId",
        "itemId",
        "condition",
        "lotId",
        "unitId",
    }:
        raise InputError("invalid holding key")
    lot, unit = raw["lotId"], raw["unitId"]
    if lot is not None and unit is not None:
        raise InputError("holding key has both a lot and a unit")
    return (
        ident(raw["placeId"], "holding place"),
        ident(raw["itemId"], "holding item"),
        condition,
        None if lot is None else ident(lot, "holding lot"),
        None if unit is None else ident(unit, "holding unit"),
    )


def key_order(key: Key) -> tuple[str, ...]:
    return tuple(part or "" for part in key)


def wire_key(key: Key) -> HoldingKey:
    place, item, condition, lot, unit = key
    return {
        "placeId": place,
        "itemId": item,
        "condition": cast(Literal["fit", "damaged"], condition),
        "lotId": lot,
        "unitId": unit,
    }


def wire_targets(rows: dict[Key, Decimal]) -> list[Target]:
    return [
        {"key": wire_key(key), "qty": decimal_text(rows[key])}
        for key in sorted(rows, key=key_order)
        if rows[key]
    ]


def read_targets(rows: Any) -> dict[Key, Decimal]:
    result: dict[Key, Decimal] = {}
    for row in records(rows, "targets"):
        key = key_tuple(object_(row.get("key"), "holding key"))
        amount = quantity(row.get("qty"), wire=True)
        if (
            key in result
            or not amount
            or ("." in row["qty"] and row["qty"].endswith("0"))
        ):
            raise InputError("basis requires unique positive canonical target rows")
        result[key] = amount
    return result
