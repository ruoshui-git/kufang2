import hashlib
import io
import json
import tempfile
import unittest
from dataclasses import replace
from datetime import timedelta
from functools import partial
from pathlib import Path
from unittest.mock import MagicMock, patch
from urllib.parse import parse_qs, urlsplit

from p3a import __main__ as cli, goldens
from p3a.__main__ import CASES
from p3a.commands import time_at
from p3a.counts import opening_evidence
from p3a.db import validate_url
from p3a.generated import (STOCK_CUTOFFS, CustodyHistory, SEEDS, WORKFLOW_COHORTS, observed_cutoffs,
                           stock_history, trace, workflow)
from p3a.oracle import (Event, Interval, Key, LegacyRow, Loan, Obligation, Recovery, Stock, StockModel, Use,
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
        self.assertEqual(converted("2", "2", 0, 0), minor(4))
        with self.assertRaisesRegex(Violation, "UNREPRESENTABLE_QTY"):
            converted("1.5", "2", 0, 0)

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
        start = Event(1, self.at, (Stock(k, minor(1)),), kind="receipt")
        check = Event(2, self.at, (Stock(k, minor(-1)),),
                      (Obligation("loan", minor(1), "checkout"),), kind="checkout")
        done = Event(3, self.at, (), (Obligation("loan", minor(-1), "lost"),), kind="settle")
        first, second, third = [ordinal(self.at, i) for i in (1, 2, 3)]
        self.assertEqual(fold([done, check, start], [l]).intervals,
                         [Interval("unit", k, 1, 2, first, second), Interval("unit", "loan", 2, 3, second, third)])
        with self.assertRaisesRegex(Violation, "simultaneous serial custody"):
            fold([start, replace(check, stock=())], [l])
        with self.assertRaisesRegex(Violation, "no prior checkout"):
            fold([start, done], [l])

    def test_forged_serial_counts_and_out_of_custody_credits(self):
        k = Key("A", "tracked", unit="unit")
        elsewhere = k._replace(place="B")
        damaged = k._replace(condition="damaged")
        received = Event(1, self.at, (Stock(k, minor(1)),), kind="receipt")
        debit = Stock(k, minor(-1))
        first_count = replace(received, kind="count")
        self.assertEqual(fold([first_count]).stock[k], minor(1))
        distributed = Event(2, self.at, (debit,), kind="issue")
        lost = replace(distributed, loss_keys=(k,))
        counted_zero = replace(distributed, kind="count")
        loan = Loan("loan", k, minor(1), 2)
        checked = Event(2, self.at, (debit,), (Obligation(loan.id, minor(1), "checkout"),), kind="checkout")
        lost_loan = Event(3, self.at, loans=(Obligation(loan.id, minor(-1), "lost"),), kind="settle")
        added = Event(4, self.at, (Stock(elsewhere, minor(1)),), kind="count")
        for history in ((received, distributed), (received, lost), (received, counted_zero),
                        (received, checked), (received, checked, lost_loan)):
            with self.subTest(history=history), self.assertRaisesRegex(Violation, "serial custody"):
                fold([*history, added], [loan])
        for kind in ("receipt", "correction", "transfer"):
            with self.subTest(kind=kind), self.assertRaisesRegex(Violation, "serial custody"):
                fold([received, distributed, replace(added, kind=kind)])
        reconditioned = Event(2, self.at, (debit, Stock(damaged, minor(1), id=11)), kind="count")
        with self.assertRaisesRegex(Violation, "serial custody"):
            fold([received, reconditioned])
        self.assertEqual(fold([received, replace(reconditioned, kind="damage")]).stock[damaged], minor(1))

    def test_serial_commissioning_and_exact_issue_inverse(self):
        a = Key("A", "tracked", unit="unit")
        b = a._replace(place="B")
        room = {"kind": "opening", "opening_room": "AB", "opening_places": frozenset({"A", "B"})}
        opening = Event(1, self.at, (Stock(a, minor(1)),), **room)
        relocation = Event(2, self.at, (Stock(a, minor(-1)), Stock(b, minor(1))), **room)
        removed = Event(3, self.at, (Stock(b, minor(-1)),), **room)
        restored = Event(4, self.at, (Stock(a, minor(1)),), **room)
        issue = Event(5, self.at, (Stock(a, minor(-1)),), kind="issue")
        inverse = Event(6, self.at, (Stock(a, minor(1)),), kind="reverse", original=5)
        self.assertEqual(fold([inverse, removed, opening, issue, restored, relocation]).stock[a], minor(1))
        forged = replace(restored, opening_room="A", opening_places=frozenset({"A"}))
        with self.assertRaisesRegex(Violation, "serial custody"):
            fold([opening, relocation, removed, forged])
        with self.assertRaisesRegex(Violation, "exact inverse"):
            fold([opening, relocation, removed, restored, issue, replace(inverse, stock=(Stock(b, minor(1)),))])
        with self.assertRaisesRegex(Violation, "serial custody"):
            fold([opening, relocation, removed, restored, issue, replace(restored, id=6)])
        undone_receipt = Event(2, self.at, (Stock(a, minor(-1)),), kind="reverse", original=1)
        initial_receipt = replace(opening, kind="receipt", opening_room=None, opening_places=frozenset())
        redo = replace(initial_receipt, id=3)
        self.assertEqual(fold([initial_receipt, undone_receipt, redo]).stock[a], minor(1))

    def test_recovery_rebuild_checks_source_destination_and_exact_effects(self):
        a = Key("A", "tracked", unit="unit")
        b = a._replace(place="B")
        loan = Loan("loan", a, minor(1), 2)
        received = Event(1, self.at, (Stock(a, minor(1)),), kind="receipt")
        lent = Event(2, self.at, (Stock(a, minor(-1)),), (Obligation(loan.id, minor(1), "checkout"),),
                     kind="checkout")
        lost_loan = Event(3, self.at, loans=(Obligation(loan.id, minor(-1), "lost"),), kind="settle")
        physical_loss = Event(2, self.at, (Stock(a, minor(-1)),), kind="issue", loss_keys=(a,))
        credit = Stock(b, minor(1))
        for history, state, allocation, obligations in (
            ((received, lent), "on_loan", loan.id, (Obligation(loan.id, minor(-1), "recovered_by_staff"),)),
            ((received, lent, lost_loan), "lost", loan.id, ()),
            ((received, physical_loss), "lost", None, ()),
        ):
            source = history[-1].id
            row = Recovery(a.unit, source, allocation, a.place, b.place, state)
            recovered = Event(4, self.at, (credit,), obligations, kind="custody_recovery", original=source,
                              recovery=row, places=frozenset({a.place, b.place}))
            definitions = [loan] if allocation else []
            with self.subTest(state=state, allocation=allocation):
                projection = fold([*history, recovered], definitions)
                self.assertEqual((projection.stock[b], projection.loans[loan.id]), (minor(1), 0))
                reversal_loans = tuple(Obligation(leg.id, -leg.qty, "reverse") for leg in obligations)
                reversed_event = Event(5, self.at, (Stock(b, minor(-1)),), reversal_loans, kind="reverse", original=4)
                again = replace(recovered, id=6, original=5, recovery=replace(row, source=5))
                replayed = fold([*history, recovered, reversed_event, again], definitions)
                self.assertEqual((replayed.stock[b], replayed.loans[loan.id]), (minor(1), 0))
                for forged in (None, replace(row, unit="other"), replace(row, source=1),
                               replace(row, loan="other"), replace(row, origin="B"), replace(row, destination="A"),
                               replace(row, state="lost" if state == "on_loan" else "on_loan")):
                    with self.subTest(forged=forged), self.assertRaisesRegex(Violation, "recovery"):
                        fold([*history, replace(recovered, recovery=forged)], definitions)
                with self.assertRaisesRegex(Violation, "recovery"):
                    fold([*history, replace(recovered, original=1)], definitions)
                with self.assertRaisesRegex(Violation, "recovery"):
                    fold([*history, replace(recovered, stock=(credit, Stock(self.a, minor(1))))], definitions)
                with self.assertRaisesRegex(Violation, "custody|recovery"):
                    fold([*history, recovered, reversed_event, replace(recovered, id=6)], definitions)
        physical_recovery = Event(4, self.at, (credit,), kind="custody_recovery", original=2,
                                  recovery=Recovery(a.unit, 2, None, "A", "B", "lost"),
                                  places=frozenset({"A", "B"}))
        with self.assertRaisesRegex(Violation, "lost custody"):
            fold([received, replace(physical_loss, loss_keys=()), physical_recovery])
        with self.assertRaisesRegex(Violation, "recovery|custody"):
            no_loan_debit = replace(physical_recovery, recovery=Recovery(a.unit, 2, loan.id, "A", "B", "on_loan"))
            fold([received, lent, no_loan_debit], [loan])
        undo_recovery = Event(5, self.at, (Stock(b, minor(-1)),), kind="reverse", original=4)
        undo_loss = Event(6, self.at, (Stock(a, minor(1)),), kind="reverse", original=2)
        restored = fold([received, physical_loss, physical_recovery, undo_recovery, undo_loss])
        self.assertEqual((restored.stock[a], restored.stock[b]), (minor(1), 0))

    def test_rediscovery_uses_restored_loss_origin_and_new_destination(self):
        a = Key("A", "tracked", unit="unit")
        b, c = (a._replace(place=place) for place in ("B", "C"))
        history = [
            Event(1, self.at, (Stock(a, minor(1)),), kind="receipt"),
            Event(2, self.at, (Stock(a, minor(-1)),), kind="issue", loss_keys=(a,)),
            Event(3, self.at, (Stock(b, minor(1)),), kind="custody_recovery", original=2,
                  recovery=Recovery(a.unit, 2, None, "A", "B", "lost"), places=frozenset({"A", "B"})),
            Event(4, self.at, (Stock(b, minor(-1)),), kind="reverse", original=3, places=frozenset({"A", "B"})),
        ]
        discovery = Event(5, self.at, (Stock(c, minor(1)),), kind="custody_recovery", original=4,
                          recovery=Recovery(a.unit, 4, None, "A", "C", "lost"), places=frozenset({"A", "C"}))
        projection = fold([*history, discovery])
        self.assertEqual((projection.stock[a], projection.stock[b], projection.stock[c]), (0, 0, minor(1)))
        self.assertEqual(projection.intervals[-1].position, c)
        for forged in (
            replace(discovery, places=frozenset({"A", "B", "C"})),
            replace(discovery, places=frozenset({"B", "C"}), recovery=replace(discovery.recovery, origin="B")),
            replace(discovery, stock=(Stock(b, minor(1)),)),
        ):
            with self.subTest(forged=forged), self.assertRaisesRegex(Violation, "recovery"):
                fold([*history, forged])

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
        allowed = denied = prefix_reads = 0
        for seed in SEEDS:
            for cohort_no in range(32):
                events = list(trace(seed, cohort_no, (self.a, self.b)))
                self.assertEqual(events, list(trace(seed, cohort_no, (self.a, self.b))))
                model = StockModel()
                seen = {CLOCK}
                for event, _, _, _, when in events:
                    checked = observed_cutoffs(seen, when)
                    prefix_reads += len(checked)
                    prior = model
                    model, result = model.post(event)
                    if result:
                        self.assertIs(model, prior)
                        denied += 1
                    else:
                        self.assertEqual(fold(model.events).stock, fold(reversed(model.events)).stock)
                        allowed += 1
                prefix_reads += len(set(STOCK_CUTOFFS) - seen)
        self.assertEqual(allowed + denied, 1024)
        self.assertEqual(prefix_reads, 2341)
        self.assertGreater(allowed, 0)
        self.assertGreater(denied, 0)

    def test_stock_history_rechecks_1550_after_seed_101_cohort_0_step_2(self):
        first_cutoff = time_at(-10)
        b = key("B", "item") | {"qty": "1"}
        for corrupt in (False, True):
            with self.subTest(corrupt=corrupt):
                client, db = MagicMock(), MagicMock()
                case = Case(CaseReport("seeded-model-histories", ()), client, db, None, None)
                db.item_rows.side_effect = lambda place, item: [b] if place == "B" else []
                step = 0

                def respond(method, path, *_args, **_options):
                    nonlocal step
                    if method == "POST":
                        step += 1
                        if path == "/receipts":
                            return Response(201, {"data": {"eventId": "42"}}, False)
                        return Response(409, {"error": {"code": "INSUFFICIENT_STOCK", "field": "/lines/0"}}, False)
                    url = urlsplit(path)
                    self.assertEqual(url.path, "/holdings")
                    cutoff, = parse_qs(url.query)["asOf"]
                    rows = [b | {"qty": "2"}] if corrupt and (step, cutoff) == (2, first_cutoff) else [b]
                    return Response(200, {"data": {"rows": rows, "nextCursor": None}}, False)

                client.send.side_effect = respond
                with patch.object(case, "posted"), patch("p3a.generated.trace", partial(trace, depth=2)):
                    if corrupt:
                        with self.assertRaisesRegex(AssertionError, r"seed=101, history=0, step=2: .*15:50:00"):
                            stock_history(case, 101, 0, (self.a, self.b))
                    else:
                        stock_history(case, 101, 0, (self.a, self.b))

    def test_custody_history_rechecks_b_settlement_prefix_after_late_damage_at_a(self):
        receipt_at, checkout_at, settlement_at = [time_at(offset) for offset in (-20, -19, -18)]
        damage_at = time_at(-20, microseconds=1)
        a = key("A", "item")
        damaged = a | {"condition": "damaged"}
        b = key("B", "item")
        for corrupt in (False, True):
            with self.subTest(corrupt=corrupt):
                client, db = MagicMock(), MagicMock()
                case = Case(CaseReport("seeded-custody-and-count-histories", ()), client, db, None, None)
                history = CustodyHistory(case, a, "loan", 2)

                def respond(method, path, **_options):
                    self.assertEqual(method, "GET")
                    url = urlsplit(path)
                    query = parse_qs(url.query)
                    cutoff, = query["asOf"]
                    step = len(history.events)
                    lent = step >= 2 and cutoff >= checkout_at
                    returned = step >= 3 and cutoff >= settlement_at
                    damage = int(step == 4 and cutoff >= damage_at)
                    fit_a = 5 - 2 * lent - damage
                    fit_b = int(returned)
                    if url.path == "/holdings":
                        rows = [position | {"qty": str(qty)}
                                for position, qty in ((a, fit_a), (damaged, damage), (b, fit_b)) if qty]
                        return Response(200, {"data": {"rows": rows, "nextCursor": None}}, False)
                    self.assertEqual(url.path, "/balances")
                    place, = query["placeId"]
                    if place == "A":
                        fit, damaged_qty, outstanding = fit_a, damage, 2 * lent - returned
                    else:
                        self.assertEqual(place, "B")
                        wrong = corrupt and step == 4 and cutoff == settlement_at
                        fit, damaged_qty, outstanding = fit_b + wrong, 0, 0
                    balance = {"itemId": "item", "baseUnit": "ea", "fit": str(fit), "damaged": str(damaged_qty),
                               "onHand": str(fit + damaged_qty), "outstanding": str(outstanding),
                               "accounted": str(fit + damaged_qty + outstanding)}
                    return Response(200, {"data": balance}, False)

                def post_damage():
                    history.posted({}, "damage", ("A",), ((Key.wire(a), minor(-1)), (Key.wire(damaged), minor(1))),
                                   when=damage_at)

                client.send.side_effect = respond
                with patch.object(case, "posted", side_effect=["42", "43", "44", "45"]):
                    history.posted({}, "receipt", ("A",), ((Key.wire(a), minor(5)),), when=receipt_at)
                    db.rows.return_value = [{"id": "loan", "qty": 2, "outcome": "checkout"}]
                    history.posted({}, "checkout", ("A",), ((Key.wire(a), minor(-2)),),
                                   when=checkout_at, loan_change=(2, "checkout"))
                    db.rows.return_value = [{"id": "loan", "qty": -1, "outcome": "returned"}]
                    history.posted({}, "settle", ("A", "B"), ((Key.wire(b), minor(1)),),
                                   when=settlement_at, loan_change=(-1, "returned"))
                    if corrupt:
                        with self.assertRaisesRegex(AssertionError, r"balance prefix at .*15:42:00.* in B"):
                            post_damage()
                    else:
                        post_damage()

    def test_generated_workflows_are_bounded_and_cover_both_settlement_conditions(self):
        plans = [workflow(seed, cohort) for seed in SEEDS for cohort in range(WORKFLOW_COHORTS)]
        self.assertEqual(len(plans), 8)
        self.assertEqual(plans, [workflow(seed, cohort) for seed in SEEDS for cohort in range(WORKFLOW_COHORTS)])
        self.assertEqual({plan.damaged_return for plan in plans}, {False, True})
        self.assertEqual({plan.count_difference for plan in plans}, {-1, 0, 1})
        for plan in plans:
            self.assertTrue(0 < plan.partial < plan.lent and 0 < plan.repaired <= plan.damage)


class RunnerTests(Checks):
    def test_empty_active_case_fails_report_and_contract_exit(self):
        empty = CaseReport("empty", ("INV-06",))
        skipped = CaseReport("declared skip", ("INV-06",), skip="later phase")
        report = Report(cases=[empty, skipped]).results()
        self.assertEqual((report["passed"], report["failed"], report["skipped"]), (0, 1, 1))
        self.assertEqual(report["coverage"]["INV-06"]["failed"], ["empty"])
        self.assertEqual(report["cases"][0]["failure"], "Active case completed without assertions")
        with tempfile.TemporaryDirectory() as directory, (
            patch.multiple(cli, CASES=(("empty", (*INV, *ADV), lambda _: None),), DEFERRED=(), Client=MagicMock(),
                           Reader=MagicMock(), connect=MagicMock(), prepare=MagicMock(),
                           server_identity=MagicMock(return_value=()))
        ), patch("sys.stderr", new_callable=io.StringIO) as stderr, patch("sys.stdout", new_callable=io.StringIO):
            cli.Reader.return_value.version = "180007"
            self.assertEqual(cli.main([
                "contract", "--base-url", "http://localhost", "--read-dsn", "read", "--seed-dsn", "seed",
                "--report-dir", directory,
            ]), 1)
            self.assertEqual(stderr.getvalue(), "FAIL empty\n")
            results = json.loads((Path(directory) / "contract.json").read_text())
            self.assertEqual((results["passed"], results["failed"]), (0, 1))
            self.assertGreaterEqual(results["cases"][0]["elapsed_seconds"], 0)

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
            conn.getresponse.return_value.getheaders.return_value = [("Idempotency-Replayed", "true")]
            conn.getresponse.return_value.read.return_value = b'{"data":{"eventId":"42"}}'
            response = Client("http://127.0.0.1:8301").send(
                "POST", "/receipts", {"note": "a\x00b"}, request_key="key")
            self.assertEqual(response, Response(201, {"data": {"eventId": "42"}}, True))
            method, path, body, headers = conn.request.call_args.args
            self.assertEqual((method, path, json.loads(body)), ("POST", "/api/v1/receipts", {"note": "a\x00b"}))
            self.assertIn("kufang_session=", headers["Cookie"])
            self.assertIn("X-CSRF-Token", headers)
            self.assertEqual(headers["Idempotency-Key"], "key")

            conn.getresponse.return_value.status = 200
            conn.getresponse.return_value.getheader.return_value = None
            conn.getresponse.return_value.read.return_value = b'{"data":{"rows":[],"nextCursor":null}}'
            case = Case(CaseReport("clocked-read", ()), Client("http://127.0.0.1:8301"), None, None, None)
            case.get("/holdings", headers={"X-P3A-Clock": time_at(1)}, itemId="item")
            method, path, body, headers = conn.request.call_args.args
            self.assertEqual((method, path, body), ("GET", "/api/v1/holdings?itemId=item", None))
            self.assertEqual(headers["X-P3A-Clock"], time_at(1))
        with self.assertRaises(ValueError):
            validate_url("https://example.com")
