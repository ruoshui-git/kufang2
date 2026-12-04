"""Independent wire primitives and executable frozen vectors (contract §3)."""

import base64
import hashlib
import hmac
import json
import re
from datetime import date, datetime, timezone
from decimal import Decimal
from pathlib import Path
from zoneinfo import ZoneInfo

import rfc8785

ROOT = Path(__file__).resolve().parents[4]
CONTRACT = ROOT / "docs/project/CONTRACTS.md"
UTC = timezone.utc
SITE = ZoneInfo("America/New_York")
CLOCK = "2026-10-15T16:00:00.000000Z"
SITE_INSTANT_FLOOR = "0001-01-01T04:56:02.000000Z"
SITE_INSTANT_CEILING = "9999-12-31T23:59:59.999999Z"
_MIN_INSTANT = datetime.fromisoformat(SITE_INSTANT_FLOOR)
_MAX_INSTANT = datetime.fromisoformat(SITE_INSTANT_CEILING)
FILTER = dict.fromkeys(("asOf", "condition", "expiry", "itemId", "lotId", "placeId", "q", "unitId"))
ZERO_KEY = bytes(32)

_DECIMAL = re.compile(r"-?(?:0|[1-9][0-9]*)(?:[.][0-9]+)?", re.ASCII)
_DATE = re.compile(r"[0-9]{4}-[0-9]{2}-[0-9]{2}")
_INSTANT = re.compile(
    r"[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]"
    r"(?:[.][0-9]{1,6})?(?P<offset>Z|[+-](?:(?:0[0-9]|1[0-3]):[0-5][0-9]|14:00))"
)


def decimal_text(value):
    text = format(value, "f")
    if "." in text:
        text = text.rstrip("0").rstrip(".")
    return "0" if text == "-0" else text


def decimal_input(value, *, factor=False):
    if not isinstance(value, str) or not _DECIMAL.fullmatch(value):
        raise ValueError("invalid decimal syntax")
    number = Decimal(value)
    places = len(decimal_text(number).partition(".")[2])
    domain = 0 < number < 10**9 if factor else abs(number) < 10**15
    if not domain or places > (12 if factor else 6):
        raise ValueError("decimal outside wire domain")
    return number


def civil_date(value):
    if not isinstance(value, str) or not _DATE.fullmatch(value):
        raise ValueError("invalid date syntax")
    return date.fromisoformat(value)


class SiteDateRangeError(ValueError):
    """A valid normalized UTC instant falls outside the contract range."""


def instant(value):
    match = _INSTANT.fullmatch(value) if isinstance(value, str) else None
    if not match or match["offset"] == "-00:00":
        raise ValueError("invalid instant syntax")
    try:
        normalized = datetime.fromisoformat(value.replace("Z", "+00:00")).astimezone(UTC)
    except OverflowError as error:
        raise ValueError("normalized year outside wire domain") from error
    if not _MIN_INSTANT <= normalized <= _MAX_INSTANT:
        raise SiteDateRangeError("normalized instant outside site date range")
    return normalized


def instant_text(value):
    return value.astimezone(UTC).isoformat(timespec="microseconds").replace("+00:00", "Z")


def site_civil(value):
    utc = instant(value)
    local = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if utc.astimezone(SITE).replace(tzinfo=None) != local.replace(tzinfo=None):
        raise ValueError("wall time and offset disagree with site timezone")
    return utc


def digest(value):
    return hashlib.sha256(rfc8785.dumps(value)).hexdigest()


def request_digest(command, body, target=None):
    return digest({"contractVersion": 1, "command": command, "input": body, "target": target or {}})


def b64(data):
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode("ascii")


def cursor(actor, filters, key, secret=ZERO_KEY):
    payload = rfc8785.dumps({"actor": actor, "filter": digest(filters), "key": key, "v": 1})
    return b64(payload) + "." + b64(hmac.digest(secret, payload, "sha256"))


def unique_sorted(values, key=lambda value: value):
    keys = [key(value) for value in values]
    if len(keys) != len(set(keys)):
        raise ValueError("duplicate unordered key")
    return sorted(values, key=key)


def holding_order(key):
    return (key["placeId"], key["itemId"], key["condition"], key["lotId"] or "", key["unitId"] or "")


def normalize_count(body):
    observed = body.get("observedAt")
    rows = []
    for row in body["observations"]:
        uses = [
            {"deltaId": use["deltaId"], "qty": decimal_text(decimal_input(use["qty"]))}
            for use in row.get("damageFrom", [])
        ]
        rows.append({
            "key": row["key"],
            "qty": decimal_text(decimal_input(row["qty"])),
            "reason": row.get("reason"),
            "damageFrom": unique_sorted(uses, lambda use: int(use["deltaId"])),
        })
    return {
        "id": body["id"],
        "observedAt": None if observed is None else instant_text(instant(observed)),
        "observations": unique_sorted(rows, lambda row: holding_order(row["key"])),
        "placeIds": unique_sorted(body["placeIds"]),
    }


def frozen_vectors():
    pattern = r"(?m)(?:^|`)([a-f0-9]{64})\|([0-9]{3})\|(\{[^`\n]+\})(?=$|`)"
    for match in re.finditer(pattern, CONTRACT.read_text(encoding="utf-8")):
        expected, status, canonical = match.groups()
        yield expected, int(status), canonical.encode(), json.loads(canonical)


def frozen_cursor():
    return next(
        line for line in CONTRACT.read_text(encoding="utf-8").splitlines()
        if line.startswith("eyJhY3RvciI6")
    )


def count_basis(count_id, applied_at, explicitly_historical, revisions, rows):
    return {
        "id": count_id, "observedAt": applied_at, "explicitBackdate": explicitly_historical,
        "scope": [{"placeId": place, "revision": revisions[place]} for place in sorted(revisions)],
        "rows": sorted(rows, key=lambda row: holding_order(row["key"])),
    }


def frozen_bases():
    path = Path(__file__).with_name("basis-vectors.txt")
    for line in path.read_text(encoding="utf-8").splitlines():
        expected, canonical = line.split("|", 1)
        yield expected, canonical.encode(), json.loads(canonical)
