import hashlib
import io
import json
import unittest
from datetime import timedelta
from pathlib import Path
from unittest.mock import MagicMock, patch

from p3a import goldens
from p3a.__main__ import CASES
from p3a.counts import opening_evidence
from p3a.db import validate_url
from p3a.generated import SEEDS, trace
from p3a.oracle import (Event, Interval, Key, LegacyRow, Loan, Obligation, Stock, StockModel, Use,
                        Violation, converted, fold, legacy_balance, minor, ordinal, quantity)
from p3a.runner import ADV, INV, Case, CaseReport, Client, Report, Response
from p3a.seeds import arena, cohort, history, key, manifest, png
from p3a.wire import (CLOCK, SITE, SITE_INSTANT_CEILING, SITE_INSTANT_FLOOR, SiteDateRangeError,
                      civil_date, decimal_input, instant, instant_text, site_civil)


class Checks(unittest.TestCase):
    def equal(self, actual, expected, label):
        self.assertEqual(actual, expected, label)


class WireTests(Checks):
    def test_frozen_vectors(self):
        goldens.offline(self)

    def test_quantity_syntax_and_precision(self):
        for value, expected in (("2.0100", "2.01"), ("-0.000", "0"), ("0.0000010", "0.000001")):
            self.assertEqual(quantity(minor(decimal_input(value))), expected)
        for value in ("01", "1e0", ".5", 1.0, "+1", "0.0000001", "1000000000000000"):
            with self.subTest(value=value), self.assertRaises(ValueError):
                decimal_input(value)

    def test_date_offset_and_site_gap(self):
        self.assertEqual(str(civil_date("2028-02-29")), "2028-02-29")
        with self.assertRaises(ValueError):
            civil_date("2026-02-29")
        for offset, hour in (("-04:00", "05"), ("-05:00", "06")):
            self.assertEqual(instant_text(site_civil(f"2026-11-01T01:30:00{offset}")),
                             f"2026-11-01T{hour}:30:00.000000Z")
            with self.assertRaises(ValueError):
                site_civil(f"2026-03-08T02:30:00{offset}")
        self.assertEqual(instant_text(instant("2026-10-15T18:00:00+02:00")), CLOCK)
        for value in ("2026-10-15T16:00:00-00:00", "0001-01-01T00:00:00+14:00",
                      "2026-10-15T16:00:00+14:01", "2026-10-15T16:00:60Z"):
            with self.subTest(value=value), self.assertRaises(ValueError):
                instant(value)

    def test_literal_instant_site_bounds_and_normalization(self):
        floor = instant(SITE_INSTANT_FLOOR)
        self.assertEqual(floor.astimezone(SITE).date().isoformat(), "0001-01-01")
        self.assertEqual(instant_text(instant("0001-01-01T00:00:02-04:56")), SITE_INSTANT_FLOOR)
        self.assertEqual(instant_text(instant(SITE_INSTANT_CEILING)), SITE_INSTANT_CEILING)
        for value in ("0001-01-01T04:56:01.999999Z", "0001-01-01T00:00:00-04:56"):
            with self.subTest(value=value), self.assertRaises(SiteDateRangeError):
                instant(value)
        for value in ("0001-01-01T00:00:00+14:00", "9999-12-31T23:59:59-00:01"):
            with self.subTest(value=value), self.assertRaises(ValueError) as result:
                instant(value)
            self.assertNotIsInstance(result.exception, SiteDateRangeError)

    def test_exact_conversion(self):
        self.assertEqual(converted("2", "1.005", 0, 2), 2010000)
        self.assertEqual(converted("0.000001", "1", 6, 6), 1)
        for qty in ("1", "1.5", "-2"):
            with self.subTest(qty=qty), self.assertRaisesRegex(Violation, "UNREPRESENTABLE_QTY"):
                converted(qty, "1.005", 0, 2)

    def test_d025_opening_evidence_detects_shape_and_order_drift(self):
        first = key(goldens.P, goldens.ITEM)
        second = key(goldens.Q, goldens.ITEM)
        targets = [(second, "1.00"), (first, "2")]
        correct = [{"key": first, "qty": "2"}, {"key": second, "qty": "1"}]
        db = MagicMock()
        record = CaseReport("test opening", ("INV-21",))
        case = Case(record, None, db, None, None)
        db.one.return_value = {"basis_revision": 0, "before_rows": [], "target_rows": correct}
        opening_evidence(case, "42", 0, [(second, "0")], targets)
        self.assertEqual(len(record.opening_evidence), 1)
        for wrong in (correct[::-1], [correct[0] | {"qty": 2}, correct[1]]):
            with self.subTest(wrong=wrong), self.assertRaisesRegex(AssertionError, "D-025 target rows"):
                db.one.return_value["target_rows"] = wrong
                opening_evidence(case, "42", 0, [], targets)


class SeedTests(Checks):
    def test_manifest_is_reproducible(self):
        stream = io.BytesIO()
        first = manifest(1, stream=stream)
        self.assertEqual(first, manifest(1))
        self.assertEqual(hashlib.sha256(stream.getvalue()).hexdigest(), first["fixtureSha256"])
        self.assertEqual(first["counts"], {
            "core.items": 559, "core.places": 112, "core.lots": 6, "core.holdings": 733,
            "core.openings": 51, "core.attachments": 2992, "core.positiveHoldings": 655,
            "core.zeroHoldings": 78, "core.openingLines": 655, "core.lotItems": 4,
            "core.fractionalHoldings": 6, "core.wholeHoldings": 649, "core.groupingPlaces": 61,
            "core.storablePlaces": 51, "accounts": 7, "arena.rooms": 8, "arena.items": 5,
            "arena.lots": 4, "arena.units": 2, "arena.holdings": 25, "arena.members": 4,
            "arena.receiptPools": 2, "arena.mix": 100, "arena.receiptPoolItems": 2000,
        })
        self.assertEqual(first["images"]["dedupRatio"], {"associations": 2992, "blobs": 6})
        self.assertTrue(png(0).startswith(b"\x89PNG\r\n\x1a\n"))

    def test_published_counts_at_all_three_scales(self):
        folder = Path(__file__).resolve().parents[1] / "manifests"
        expected_hash = manifest(1)["generatorSha256"]
        for scale in (1, 10, 100):
            published = json.loads((folder / f"core-{scale}x.json").read_text())
            self.assertEqual(published["generatorSha256"], expected_hash)
            self.assertEqual(published["counts"]["core.items"], 559 * scale)
            self.assertEqual(published["counts"]["core.holdings"], 733 * scale)
            self.assertEqual(published["counts"]["core.openingLines"], 655 * scale)
            self.assertEqual(published["counts"]["core.attachments"], 2992 * scale)
            self.assertEqual(published["counts"]["arena.receiptPoolItems"], 2000)
            deep = json.loads((folder / f"history-{scale}x.json").read_text())
            self.assertEqual(deep["generatorSha256"], expected_hash)
            self.assertEqual(deep["counts"]["history.events"], 20000 * scale)
            self.assertEqual(deep["counts"]["history.stockDeltas"], 40000 * scale)

    def test_stable_namespace_and_history_conservation(self):
        first, second = cohort(0), cohort(1)
        self.assertFalse({item["id"] for item in first["items"]} & {item["id"] for item in second["items"]})
        self.assertEqual(len({json.dumps(row["key"], sort_keys=True) for row in first["holdings"]}), 733)
        events = list(history(0))
        self.assertEqual(len(events), 20000)
        self.assertEqual(len({event["effectiveAt"][:10] for event in events}), 20)
        for outbound, inbound in zip(events[::2], events[1::2]):
            self.assertEqual((outbound["from"], outbound["to"]), (inbound["to"], inbound["from"]))
        self.assertFalse(set(arena()["receiptPools"][0]) & set(arena()["receiptPools"][1]))
        with self.assertRaises(ValueError):
            list(manifest(2))


class OracleTests(Checks):
    at = instant(CLOCK)
    a, b = Key("A", "item"), Key("B", "item")

    def test_negative_history_despite_positive_final_stock(self):
        one = StockModel()
        for id_, minutes, qty in ((1, -10, 5), (2, -5, -4), (3, 0, 5)):
            one, reason = one.post(Event(id_, self.at + timedelta(minutes=minutes), (Stock(self.a, minor(qty)),)))
            self.assertIsNone(reason)
        late = Event(4, self.at - timedelta(minutes=7), (Stock(self.a, minor(-2)),))
        self.assertEqual(one.post(late), (one, "NEGATIVE_PREFIX"))
        gross = Event(5, self.at, (Stock(self.a, minor(8)), Stock(self.a, minor(-7))))
        self.assertEqual(one.post(gross), (one, "INSUFFICIENT_STOCK"))
        self.assertEqual(fold(reversed(one.events)).stock[self.a], minor(6))
        self.assertEqual(fold(one.events, recorded_ids={1, 2}).stock[self.a], minor(1))

    def test_serial_intervals_check_both_custody_kinds(self):
        k = Key("A", "tracked", unit="unit")
        l = Loan("loan", k, minor(1), 2)
        start = Event(1, self.at, (Stock(k, minor(1)),))
        check = Event(2, self.at, (Stock(k, minor(-1)),), (Obligation("loan", minor(1)),), kind="checkout")
        done = Event(3, self.at, (), (Obligation("loan", minor(-1)),), kind="settle")
        first, second, third = [ordinal(self.at, i) for i in (1, 2, 3)]
        self.assertEqual(fold([done, check, start], [l]).intervals,
                         [Interval("unit", k, 1, 2, first, second), Interval("unit", "loan", 2, 3, second, third)])
        with self.assertRaisesRegex(Violation, "simultaneous serial custody"):
            fold([start, Event(2, self.at, (), check.loans)], [l])
        with self.assertRaisesRegex(Violation, "no prior checkout"):
            fold([start, done], [l])

    def test_damage_conservation_and_exact_undo(self):
        k = Key("A", "item", "damaged")
        first = Event(1, self.at, (Stock(k, minor(2), 1),), kind="damage")
        second = Event(2, self.at, (Stock(k, minor(1), 2),), kind="damage")
        repair = Event(3, self.at, (Stock(k, minor(-3), 3),), uses=(
            Use(3, 1, minor(2)), Use(3, 2, minor(1))), kind="repair")
        undo = Event(4, self.at, (Stock(k, minor(3), 4),), uses=(
            Use(4, 1, minor(-2), 3), Use(4, 2, minor(-1), 3)), kind="reverse", original=3)
        self.assertEqual(fold([first, second, repair, undo]).stock[k], minor(3))
        early = Event(3, self.at - timedelta(microseconds=1), repair.stock, uses=repair.uses)
        with self.assertRaisesRegex(Violation, "does not precede"):
            fold([first, second, early])
        forged = Event(5, self.at, (Stock(k, minor(-1), 5),), uses=(Use(5, 4, minor(1)),))
        with self.assertRaisesRegex(Violation, "invalid damage arrival"):
            fold([first, second, repair, undo, forged])

    def test_legacy_zero_anchor_retained(self):
        rows = [LegacyRow(self.a, self.at, self.at, 1, 6, 6),
                LegacyRow(self.a, self.at, self.at, 2, 0, 0),
                LegacyRow(self.a, self.at, self.at, 3, 9, 9, True)]
        self.assertEqual(legacy_balance(reversed(rows), self.at), {self.a: 0})

    def test_128_model_histories_are_repeatable_and_cover_denials(self):
        allowed = denied = 0
        for seed in SEEDS:
            for cohort_no in range(32):
                events = list(trace(seed, cohort_no, (self.a, self.b)))
                self.assertEqual(events, list(trace(seed, cohort_no, (self.a, self.b))))
                model = StockModel()
                for event, *_ in events:
                    prior = model
                    model, result = model.post(event)
                    if result:
                        self.assertIs(model, prior)
                        denied += 1
                    else:
                        self.assertEqual(fold(model.events).stock, fold(reversed(model.events)).stock)
                        allowed += 1
        self.assertEqual(allowed + denied, 1024)
        self.assertGreater(allowed, 0)
        self.assertGreater(denied, 0)


class RunnerTests(Checks):
    def test_coverage_registry(self):
        self.assertEqual(set((*INV, *ADV)), {item for _, covers, _ in CASES for item in covers})
        self.assertEqual(len({name for name, _, _ in CASES}), len(CASES))

    def test_denial_and_replay_counters_and_database_stability(self):
        from unittest.mock import Mock
        client = Mock()
        database = Mock()
        entry = CaseReport("retry", ("INV-06",))
        case = Case(entry, client, database, None, None)
        database.state_hash.return_value = "same synthetic digest"
        client.send.return_value = Response(409, {"error": {"code": "KEY_CONFLICT", "field": None}}, False)
        case.mutate("/receipts", {}, status=409, code="KEY_CONFLICT")
        client.send.return_value = Response(201, {"data": {"eventId": "1"}}, True)
        case.mutate("/receipts", {}, replay=True)
        self.assertEqual((entry.allowed, entry.denied, entry.assertions), (1, 1, 11))
        database.state_hash.side_effect = ["before", "after"]
        with self.assertRaisesRegex(AssertionError, "leaves committed"):
            case.mutate("/receipts", {}, replay=True)
        report = Report(cases=[entry, CaseReport("declared skip", ("INV-06",), skip="phase")])
        self.assertEqual(report.results()["coverage"]["INV-06"]["skipped"], ["declared skip"])

    def test_local_http_transport_preserves_real_headers_and_json(self):
        with patch("http.client.HTTPConnection") as http:
            conn = http.return_value
            conn.getresponse.return_value.status = 201
            conn.getresponse.return_value.getheader.return_value = "true"
            conn.getresponse.return_value.read.return_value = b'{"data":{"eventId":"42"}}'
            response = Client("http://127.0.0.1:8301").send(
                "POST", "/receipts", {"note": "a\x00b"}, request_key="key")
        self.assertEqual(response, Response(201, {"data": {"eventId": "42"}}, True))
        method, path, body, headers = conn.request.call_args.args
        self.assertEqual((method, path, json.loads(body)), ("POST", "/api/v1/receipts", {"note": "a\x00b"}))
        self.assertIn("kufang_session=", headers["Cookie"])
        self.assertIn("X-CSRF-Token", headers)
        self.assertEqual(headers["Idempotency-Key"], "key")
        with self.assertRaises(ValueError):
            validate_url("https://example.com")
