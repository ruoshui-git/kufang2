import json
import os
import re
import unittest
from datetime import datetime
from pathlib import Path
from unittest.mock import patch

from p3a_django import reads, wire

FIXED = "2026-10-15T16:00:00.000000Z"
COUNT_GOLDEN = "30ca1e34774c376007778ec590efb48ba49a63b5a0e8774605e8193ecaf642ec"


def golden_id(n: int) -> str:
    return f"00000000-0000-4000-8000-{n:012d}"


class WireTests(unittest.TestCase):
    def test_frozen_request_hashes(self):
        contract = Path(__file__).resolve().parents[3] / "docs/project/CONTRACTS.md"
        tested = 0
        pattern = r"(?m)(?:^|`)([a-f0-9]{64})\|([0-9]{3})\|(\{[^`\n]+\})(?=$|`)"
        for match in re.finditer(pattern, contract.read_text()):
            expected, _, raw = match.groups()
            envelope = json.loads(raw)
            if envelope["command"] not in wire.WRITES:
                continue
            with self.subTest(command=envelope["command"], digest=expected):
                schema = wire.WRITES[envelope["command"]]
                envelope["input"] = wire.normalized(schema, envelope["input"])
                self.assertEqual(wire.canonical(envelope), raw.encode())
                self.assertEqual(wire.digest(envelope), expected)
            tested += 1
        self.assertEqual(tested, 26)

    def test_alternate_wire_count_spelling(self):
        places = [golden_id(1), golden_id(2)]
        raw = {
            "id": golden_id(7),
            "placeIds": places[::-1],
            "observedAt": "2026-10-15T12:00:00-04:00",
            "observations": [
                {
                    "key": {"itemId": golden_id(3), "placeId": places[1], "condition": "fit"},
                    "qty": "2.0",
                    "reason": "Found",
                },
                {"key": {"itemId": golden_id(3), "placeId": places[0], "condition": "fit"}, "qty": "-0.000"},
            ],
        }
        normalized = wire.normalized(wire.WRITES["POST /counts"], raw)
        self.assertEqual(normalized["placeIds"], places)
        self.assertEqual(normalized["observedAt"], FIXED)
        self.assertEqual(normalized["observations"][0]["qty"], "0")
        envelope = {"target": {}, "command": "POST /counts", "contractVersion": 1, "input": normalized}
        self.assertEqual(
            wire.digest(envelope), "7ae7a83e657dbdbdf2b0baa4cd3eeda36b74b9e4f22b296bf60d8e8241ccf205"
        )

    def test_query_normalization_and_cursor_vector(self):
        filters = wire.normalized(wire.obj(**wire.FILTER_FIELDS), {})
        encoded = (
            "eyJhY3RvciI6IjAwMDAwMDAwLTAwMDAtNDAwMC04MDAwLTAwMDAwMDAwMDAwNyIsImZpbHRlciI6ImNmNDc0MTM0NjlkZGQ5"
            "OTU4NDU4NDliMjRmNDFmMWYxOWU5OGU2NjEzMzk2NDZhODU3NGU2MmE1MTM3ZDcxMDYiLCJrZXkiOlsiMDAwMDAwMDAtMDAw"
            "MC00MDAwLTgwMDAtMDAwMDAwMDAwMDAxIiwiMDAwMDAwMDAtMDAwMC00MDAwLTgwMDAtMDAwMDAwMDAwMDAzIiwiZml0Iixu"
            "dWxsLG51bGwsIjQyIl0sInYiOjF9.RpJz3Dv-0vCak3VXYxIp3IVG_nRQI9vKjU6F40YrDHQ"
        )
        key = [golden_id(1), golden_id(3), "fit", None, None, "42"]
        normalized = wire.normalized(wire.obj(**wire.FILTER_FIELDS), {"q": " AZ_%Ñ "})
        self.assertEqual(normalized["q"], " az_%Ñ ")
        with patch.dict(os.environ, KUFANG_CURSOR_KEY_HEX="0" * 64):
            self.assertEqual(reads.encode_cursor(golden_id(7), filters, key), encoded)
            self.assertEqual(reads.decode_cursor(golden_id(7), filters, encoded), (*key[:3], "", "", 42))
            for actor, query, candidate in (
                (golden_id(6), filters, encoded),
                (golden_id(7), normalized, encoded),
                (golden_id(7), filters, encoded + "x"),
            ):
                with self.assertRaises(wire.Error) as caught:
                    reads.decode_cursor(actor, query, candidate)
                self.assertEqual(
                    (caught.exception.code, caught.exception.field), ("INVALID_FIELD", "/cursor")
                )

    def test_invalid_json(self):
        for raw in (b'{"a":0,"a":1}', b'{"a":NaN}', b'{"a":"\\ud800"}', b'"\xff"', b"[] []"):
            with self.subTest(raw=raw), self.assertRaises(wire.Error) as caught:
                wire.parse_json(raw)
            self.assertEqual(caught.exception.code, "BAD_JSON")

    def test_scalar_rejections_and_numeric_pointer_sort(self):
        for value in ["01", "1e0", ".5", "0.0000001", 1.0, "1000000000000000", "+1"]:
            with self.subTest(value=value), self.assertRaises(wire.Error):
                wire.normalized(wire.QTY, value)
        for value in ["-0", "-1", "0.0", "2e0", "2147483648", "true"]:
            with self.subTest(value=value), self.assertRaises(wire.Error):
                wire.normalized(wire.REV, wire.parse_json(value.encode()))
        sequential = [str(n) for n in range(12)]
        sequential[2] = sequential[10] = "broken"
        with self.assertRaises(wire.Error) as caught:
            wire.normalized(wire.obj(rows=wire.array(wire.QTY)), {"rows": sequential})
        self.assertEqual(caught.exception.field, "/rows/2")
        with self.assertRaises(wire.Error) as caught_field:
            wire.normalized(wire.obj(), {"weird~/field": 1})
        self.assertEqual(caught_field.exception.field, "/weird~0~1field")

    def test_dates_and_temporal_boundaries(self):
        self.assertEqual(wire.normalized(wire.DATE, "0001-01-01"), "0001-01-01")
        self.assertEqual(wire.normalized(wire.DATE, "2024-02-29"), "2024-02-29")
        for value in ["0000-01-01", "2025-02-29", "2026-1-02", "2026-01-32"]:
            with self.subTest(value=value), self.assertRaises(wire.Error):
                wire.normalized(wire.DATE, value)
        for value in [
            "2026-11-01T01:30:00-00:00",
            "2026-11-01T01:30:00+14:01",
            "2026-11-01T01:30:60Z",
            "0001-01-01T00:00:00+01:00",
            "9999-12-31T23:59:59-01:00",
            "2026-11-01T01:30:00.0000001Z",
        ]:
            with self.subTest(value=value), self.assertRaises(wire.Error):
                wire.normalized(wire.INSTANT, value)
        self.assertEqual(
            wire.normalized(wire.INSTANT, "2026-11-01T01:30:00-04:00"), "2026-11-01T05:30:00.000000Z"
        )
        self.assertEqual(
            wire.normalized(wire.INSTANT, "2026-11-01T01:30:00-05:00"), "2026-11-01T06:30:00.000000Z"
        )
        now = datetime.fromisoformat(FIXED)
        self.assertEqual(wire.applied_time("2026-10-15T16:05:00Z", now), (now, False))
        with self.assertRaises(wire.Error) as caught:
            wire.applied_time("2026-10-15T16:05:00.000001Z", now)
        self.assertEqual(caught.exception.code, "INVALID_TIME")

    def test_d023_site_date_bounds_and_error_order(self):
        schema = wire.obj(effectiveAt=wire.INSTANT, note=wire.TEXT)
        floor = "0001-01-01T04:56:02.000000Z"
        ceiling = "9999-12-31T23:59:59.999999Z"
        for value in (floor, ceiling):
            self.assertEqual(
                wire.normalized(schema, {"effectiveAt": value, "note": ""})["effectiveAt"], value
            )
        for value, code in (
            ("0001-01-01T04:56:01.999999Z", "INVALID_TIME"),
            ("0001-01-01T00:00:00-04:56", "INVALID_TIME"),
            ("0001-01-01T00:00:00+01:00", "INVALID_FIELD"),
        ):
            with self.subTest(value=value), self.assertRaises(wire.Error) as caught:
                wire.normalized(schema, {"effectiveAt": value, "note": 42})
            self.assertEqual((caught.exception.code, caught.exception.field), (code, "/effectiveAt"))
