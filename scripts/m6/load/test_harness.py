from collections import Counter
from datetime import datetime, timezone
from decimal import Decimal
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import struct
import threading
import tarfile
import tempfile
import time
import unittest
from unittest.mock import Mock, patch
import zlib

from fixture import ACTORS, HERE, Fixture, actor, cohort_holdings, core, holding, png
from http_client import LOAD_ACTOR_HEADER, Response, Session, retry_delay
from measure import Observer, THRESHOLDS, percentiles, summarize, thresholds, timed, validate_backup, verify_durable, STATS_SETTLE_SECONDS
from run import peak_medians
from stack import LOAD_CONNECTION_LIMITS, LOAD_WORKERS, Stack, image_context_entry, limits, CPUSET
from workload import MIX, Expectation, Offer, Outcome, Workload, compare_counter, offers


class ScheduleTests(unittest.TestCase):
    def test_every_full_block_and_exact_open_loop_times(self):
        for rate in (4, 12):
            with self.subTest(rate=rate):
                plan = [o for o in offers(rate, 180, rate == 12) if o.main]
                self.assertEqual(len(plan), 180 * rate)
                self.assertEqual([o.offset for o in plan], [i / rate for i in range(len(plan))])
                for offset in range(0, len(plan) - 99, 100):
                    self.assertEqual(Counter(o.operation for o in plan[offset:offset + 100]), MIX)
                self.assertEqual({o.login for o in plan}, {"admin", "west", "both", "viewer"})
                self.assertEqual(plan, [o for o in offers(rate, 180, False) if o.main])

    def test_burst_times_and_logical_counts(self):
        burst = [o for o in offers(12, 180, True) if not o.main]
        self.assertEqual([o.operation for o in burst[:4]], ["bulk", "bulk", "csv", "csv"])
        self.assertEqual([o.offset for o in burst[:4]], [5] * 4)
        self.assertEqual([o.offset for o in burst[4:]], [6 + i * .5 for i in range(20)])
        self.assertTrue(all(o.operation == "image" for o in burst[4:]))

    def test_gated_steady_runs_sample_upload_and_csv_without_changing_the_main_mix(self):
        main = offers(4, 180, False)
        sampled = offers(4, 180, False, steady_samples=True)
        self.assertEqual([offer for offer in sampled if offer.main], main)
        extras = [offer for offer in sampled if not offer.main]
        self.assertEqual(Counter(offer.operation for offer in extras), {"csv": 2, "image": 20})
        self.assertEqual(len({offer.offset for offer in extras}), len(extras))
        self.assertTrue(all(0 < offer.offset < 180 for offer in extras))

    def test_warmup_and_timed_actions_use_same_reserved_loan_pool(self):
        work = Workload(Fixture(1), {})
        for rate, seconds in ((4, 60), (12, 60), (4, 180), (12, 180)):
            expected = {o.index for o in offers(rate, seconds, False) if o.operation == "settlement"}
            self.assertLessEqual(expected, set(work.settlement_plan))

    def test_caps(self):
        for cap, backup in ((1536, False), (3072, False), (3072, True)):
            for ingress in (False, True):
                with self.subTest(cap=cap, backup=backup, load_ingress=ingress):
                    envelope = limits(cap, backup, load_ingress=ingress)
                    self.assertLessEqual(sum(ram for ram, _ in envelope.values()), cap)
                    measured = {k: v for k, v in envelope.items() if k != "backup-repository"}
                    self.assertEqual(sum(cpu for _, cpu in measured.values()), 2)
                    self.assertEqual(envelope.get("backup-repository", (128, .25)), (128, .25))
                    self.assertEqual(len(CPUSET.split(",")), 2)
                    self.assertEqual("load-ingress" in envelope, ingress)
        with tempfile.TemporaryDirectory() as temp:
            self.assertTrue(Stack(temp, "release").project.startswith("kufang2-m6-s2-"))
            with self.assertRaisesRegex(ValueError, "only for the load fixture"):
                Stack(temp, "release", load_ingress=True)

    def test_load_role_limits_cover_marker_sessions_at_full_worker_concurrency(self):
        self.assertLessEqual(sum(LOAD_CONNECTION_LIMITS.values()), 32)
        self.assertGreater(LOAD_CONNECTION_LIMITS["kufang_runtime"], 8)
        self.assertGreater(LOAD_CONNECTION_LIMITS["kufang_draft_worker"], 2 * LOAD_WORKERS)
        self.assertGreater(LOAD_CONNECTION_LIMITS["kufang_worker_runtime"], 2 * LOAD_WORKERS + 3)
        self.assertEqual(LOAD_CONNECTION_LIMITS["kufang_migration"], 0)

    def test_image_context_is_traversable_without_accepting_archive_escape(self):
        with tempfile.TemporaryDirectory() as temp:
            directory = tarfile.TarInfo("kufang/bootstrap/cache")
            directory.type = tarfile.DIRTYPE
            directory.mode = 0o700
            self.assertEqual(image_context_entry(directory, temp).mode, 0o755)
            with self.assertRaises(tarfile.OutsideDestinationError):
                image_context_entry(tarfile.TarInfo("../outside"), temp)


class UploadRetryTests(unittest.TestCase):
    def setUp(self):
        self.client = Session.__new__(Session)
        self.attempts = []
        self.clock = 100
        self.body = b"the same upload"
        self.headers = {"Content-Type": "image/png"}
        self.busy = b'{"error":{"code":"RETRYABLE"}}'

    def upload(self, replies, *, oversleep=0):
        def request(*_, **kwargs):
            status, body, retry_after, *elapsed = next(replies)
            start = self.clock
            self.clock += elapsed[0] if elapsed else .05
            return Response(status, {"retry-after": retry_after}, body, start, self.clock)

        def advance(seconds):
            self.clock += seconds + oversleep

        with patch("http_client.time.monotonic", side_effect=lambda: self.clock), \
                patch("http_client.time.sleep", side_effect=advance) as sleep, \
                patch.object(self.client, "request", side_effect=request) as wire:
            response = self.client.upload("/uploads", self.body, "same-key", self.headers, self.attempts)
        for call in wire.call_args_list:
            self.assertEqual(call.args, ("POST", "/uploads", self.body))
            self.assertEqual(call.kwargs["key"], "same-key")
            self.assertEqual(call.kwargs["headers"], self.headers)
            self.assertNotIn("timeout", call.kwargs)
        return response, [call.args[0] for call in sleep.call_args_list]

    def test_upload_retries_then_succeeds_with_same_body_and_key(self):
        response, waits = self.upload(iter([(503, self.busy, "1"), (201, b"{}", None)]))
        self.assertEqual(response.status, 201)
        self.assertEqual(waits, [1.0])
        self.assertAlmostEqual(response.finished - self.attempts[0]["start"], 1.1)
        self.assertEqual([a["status"] for a in self.attempts], [503, 201])

    def test_upload_exhausts_after_four_attempts(self):
        response, waits = self.upload(iter([(503, self.busy, "invalid")] * 4))
        self.assertEqual(response.error(), "RETRYABLE")
        self.assertEqual(waits, [.25, .5, 1])
        self.assertEqual(len(self.attempts), 4)

    def test_no_retry_for_other_errors_or_when_hint_exceeds_budget(self):
        for status, code, after in [(503, "REQUEST_FAILED", None), (429, "THROTTLED", "1"),
                                    (503, "RETRYABLE", "11")]:
            with self.subTest(status=status, code=code, after=after):
                self.attempts.clear()
                response, waits = self.upload(iter([(status, json.dumps({"error": {"code": code}}).encode(), after)]))
                self.assertEqual(response.error(), code)
                self.assertEqual(waits, [])
                self.assertEqual(len(self.attempts), 1)

    def test_uses_complete_response_even_after_retry_budget(self):
        for status, body in ((201, b"{}"), (422, b'{"error":{"code":"LIMIT"}}'), (503, self.busy)):
            with self.subTest(status=status):
                self.attempts.clear()
                response, waits = self.upload(iter([(status, body, None, 12)]))
                self.assertEqual((response.status, response.body, waits), (status, body, []))
                self.assertEqual(len(self.attempts), 1)

    def test_retry_started_within_budget_can_finish_after_it(self):
        response, waits = self.upload(iter([(503, self.busy, "9"), (201, b"{}", None, 2)]))
        self.assertEqual((response.status, waits), (201, [9]))
        self.assertEqual(len(self.attempts), 2)

    def test_does_not_start_retry_when_the_sleep_overshoots(self):
        response, waits = self.upload(iter([(503, self.busy, "9")]), oversleep=1)
        self.assertEqual((response.error(), waits), ("RETRYABLE", [9]))
        self.assertEqual(len(self.attempts), 1)

    def test_retry_after_accepts_http_dates(self):
        with patch("http_client.time.time", return_value=1445412479):
            self.assertEqual(retry_delay("Wed, 21 Oct 2015 07:28:01 GMT", 1), 2)


class UploadMeasurementTests(unittest.TestCase):
    def test_direct_fixture_offer_has_no_pool_queue_time(self):
        work = Workload(Fixture(1), {})
        offer = Offer(1, 0, "holdings", "admin")
        with patch.object(work, "read") as read, patch("workload.time.monotonic", return_value=12):
            outcome = work.run(offer, 10)
        read.assert_called_once_with(outcome, offer)
        self.assertEqual((outcome.offered, outcome.completed, outcome.queue_seconds), (10, 12, None))

    def test_gates_upload_from_scheduled_offer_and_reports_pool_queue_time(self):
        session = Mock()
        work = Workload(Fixture(1), {"admin": session})
        payload = b"synthetic image"
        digest = hashlib.sha256(payload).hexdigest()
        offer = Offer(11000, 3, "image", "admin")

        def upload(_path, _body, _key, _headers, attempts):
            attempts.append({"start": 16, "status": 201, "code": None})
            body = {"data": {"uploadId": "upload", "digest": digest, "bytes": len(payload)}}
            return Response(201, {}, json.dumps(body).encode(), 16, 18)

        session.upload.side_effect = upload
        session.request.return_value = Response(201, {}, b'{"data":{"attachmentIds":["fixture"]}}', 18, 19)
        with patch("workload.png", return_value=payload), \
                patch("workload.time.monotonic", side_effect=[15, 18, 19]):
            outcome = work.run(offer, 10, 14)
        report = summarize({offer: outcome}, [offer], 10, 20, 20, True)
        self.assertEqual(report["budgetClasses"]["upload"]["p95"], 5)
        self.assertEqual(report["requestTimeByOperation"]["upload"]["p95"], 2)
        self.assertEqual(report["queueTimeByOperation"]["image"]["p95"], 1)
        self.assertEqual(report["budgetClasses"]["ordinary"]["p95"], 1)


class MedianTests(unittest.TestCase):
    def test_10x_percentiles_gate_on_medians_and_require_all_three_samples(self):
        peaks = [{"scale": 10, "rate": 12, "budgetClasses": {
            name: {"p95": (p95 - .5, p95, p95 + 1)[i], "p99": (p99 + 1, p99 - .5, p99)[i]}
            for name, (p95, p99) in THRESHOLDS.items()},
        } for i in range(3)]
        report = peak_medians(peaks)
        self.assertEqual(report["budgetClasses"]["current"], {"p95": 1, "p99": 2})
        self.assertEqual(report["failures"], [])
        self.assertTrue(peak_medians(peaks[:2])["failures"])


class IngressTests(unittest.TestCase):
    def test_each_load_session_sends_its_selector_at_login_and_after_login(self):
        config = (HERE / "ingress.conf").read_text()
        block = re.search(r"map \$http_x_kufang_load_actor \$load_client \{([^}]+)\}", config)[1]
        mapping = dict(row.strip().removesuffix(";").split() for row in block.strip().splitlines())
        self.assertEqual(mapping, {"default": '""'} | {
            name: f"192.0.2.{index}" for index, name in enumerate(ACTORS, 11)
        })
        with patch("http_client.HTTPConnection") as connect:
            connection = connect.return_value
            response = connection.getresponse.return_value
            response.status = 200
            response.getheaders.return_value = [("Set-Cookie", "session=synthetic; Secure")]
            response.read.return_value = b'{"data":{"csrfToken":"synthetic"}}'
            for name in ACTORS:
                with self.subTest(actor=name):
                    connection.request.reset_mock()
                    session = Session("http://127.0.0.1:8310", name, "fixture", load_ingress=True)
                    session.request("GET", "/session")
                    login, followup = [call.args[3] for call in connection.request.call_args_list]
                    self.assertEqual(login[LOAD_ACTOR_HEADER], name)
                    self.assertEqual(followup[LOAD_ACTOR_HEADER], name)
                    self.assertEqual(followup["Cookie"], "session=synthetic")
                    self.assertEqual(followup["X-CSRF-Token"], "synthetic")
            with self.assertRaisesRegex(ValueError, "Unknown load ingress actor"):
                Session("http://127.0.0.1:8310", "outside", "fixture", load_ingress=True)
            self.assertNotIn(LOAD_ACTOR_HEADER, Session("http://127.0.0.1:8314", "admin", "fixture").headers)

    def test_rendered_compose_requires_loopback_ingress_and_exact_unpublished_app_peer(self):
        for block in ("8310", "8340"):
            with self.subTest(block=block), patch.dict(os.environ, {"KUFANG_M6_PORT_BLOCK": block}), \
                    tempfile.TemporaryDirectory() as temp:
                stack = Stack(temp, "load", load_ingress=True)
                ingress_config = Path(stack.env["KUFANG_M6_INGRESS_CONF"])
                self.assertEqual(ingress_config.read_bytes(), (HERE / "ingress.conf").read_bytes())
                self.assertEqual(stat.S_IMODE(ingress_config.stat().st_mode), 0o644)
                peer = stack.env["KUFANG_NETWORK_PREFIX"] + ".4"
                http_port = {"host_ip": "127.0.0.1", "published": block, "target": 8320, "protocol": "tcp"}
                app = {"environment": {"KUFANG_TRUSTED_PROXIES": peer}}
                ingress = {"networks": {"default": {"ipv4_address": peer}}, "ports": [http_port]}
                services = {"app": app, "load-ingress": ingress}
                stack.compose = Mock(return_value=Mock(stdout=json.dumps({"services": services, "volumes": {}})))
                stack.configure("fixture-image")
                self.assertIn(HERE / "ingress.compose.yml", stack.compose_files)
                overrides = json.loads(stack.override.read_text())["services"]
                self.assertEqual(overrides["load-ingress"], {
                    "mem_limit": "32m", "memswap_limit": "32m", "cpuset": CPUSET, "cpus": .0625,
                    "image": "fixture-image", "pull_policy": "never",
                })
                self.assertEqual(overrides["app"]["cpus"], 0)
                self.assertEqual(overrides["app"]["cpu_period"], 100_000)
                self.assertEqual(overrides["app"]["cpu_quota"], 68_750)
                stack.start_app()
                stack.compose.assert_called_with("up", "-d", "--wait", "--no-build", "app", "load-ingress")
                app["environment"]["KUFANG_TRUSTED_PROXIES"] = peer + "/24"
                with self.assertRaisesRegex(RuntimeError, "exact disposable ingress peer"):
                    stack.validate_load_ingress(services)
                app["environment"]["KUFANG_TRUSTED_PROXIES"] = peer
                app["ports"] = [http_port]
                with self.assertRaisesRegex(RuntimeError, "unpublished app"):
                    stack.validate_load_ingress(services)
                del app["ports"]
                http_port["host_ip"] = "0.0.0.0"
                with self.assertRaisesRegex(RuntimeError, "Unexpected S2 load ingress port"):
                    stack.validate_load_ingress(services)


def gate_report():
    return {
        "offered": {}, "unplannedErrors": {}, "unfinishedOffers": 0, "queueDrained": True,
        "observations": {
            "dbMax": {"connections": 1, "application_connections": 1, "failed": 7, "deadlocks": 12},
            "samples": 90, "expectedSamples": 100, "aliveAtStop": True, "errors": [], "services": {},
        },
        "counterDeltas": {"failedOutbox": 0, "timedDeadlocks": 0, "runDeadlocks": 0},
        "budgetClasses": {kind: {"p95": 0, "p99": 0} for kind in THRESHOLDS},
        "completedFractionInWindow": 1, "drainSeconds": 0,
    }


class GateTests(unittest.TestCase):
    def test_only_counter_increases_fail_the_gate(self):
        report = gate_report()
        self.assertEqual(thresholds(report, True, performance=True, per_run_percentiles=True), [])
        report["counterDeltas"] = {"failedOutbox": 1, "timedDeadlocks": 1, "runDeadlocks": 1}
        self.assertEqual(thresholds(report, True, performance=False, per_run_percentiles=False), [
            "failed outbox jobs increased during the run",
            "PostgreSQL deadlocks increased during the timed window or drain",
        ])
        report["counterDeltas"] = {"failedOutbox": 0, "timedDeadlocks": 0, "runDeadlocks": 1}
        self.assertEqual(thresholds(report, True, performance=False, per_run_percentiles=False), [
            "PostgreSQL deadlocks increased during the timed window or drain",
        ])
        report["counterDeltas"] = {"failedOutbox": 0, "timedDeadlocks": 0}
        self.assertEqual(thresholds(report, True, performance=False, per_run_percentiles=False), [
            "post-drain deadlock measurement is missing",
        ])

    def test_timed_gate_uses_a_pre_window_baseline_and_drains_every_topic(self):
        stack = Mock()
        stack.rows.side_effect = [
            [{"failed": 7, "deadlocks": 12}],
            [{"failed": 7, "deadlocks": 14}],
            [{"pending": 1, "failed": 7}],
            [{"pending": 0, "failed": 8}],
            [{"failed": 8, "deadlocks": 15}],
        ]
        observer = Mock(samples=[])
        offer = Offer(1, 0, "holdings", "admin")
        work = Mock(run=lambda offer, start, submitted: Outcome(offer.operation, start, start + 1))
        stopped_before_settle = []

        def sleep_hook(seconds):
            if seconds == STATS_SETTLE_SECONDS:
                stopped_before_settle.append(observer.stop_sampling.called)

        with patch("measure.until"), patch("measure.time.sleep", side_effect=sleep_hook) as sleep:
            report = timed(stack, work, [offer], 3, observer=observer)
        stopped_before_settle = stopped_before_settle == [True]
        sleep.assert_any_call(STATS_SETTLE_SECONDS)
        self.assertTrue(report["queueDrained"])
        self.assertEqual(report["counterDeltas"], {"failedOutbox": 1, "timedDeadlocks": 2, "runDeadlocks": 3})
        self.assertEqual(stack.rows.call_count, 5)
        for call in stack.rows.call_args_list:
            self.assertNotIn("topic", call.args[0])
        # Coverage stops at the drain snapshot, before the statistics settle wait; the
        # finally block may call it again, which the real observer ignores.
        self.assertTrue(stopped_before_settle)

    def test_needs_all_classes_in_each_gated_run_before_computing_medians(self):
        report = gate_report()
        del report["budgetClasses"]["upload"]
        report["offered"]["bulk"] = 2
        for per_run in (True, False):
            with self.subTest(per_run=per_run):
                self.assertEqual(thresholds(report, True, performance=True, per_run_percentiles=per_run),
                                 ["M6-01 missing latency samples for bulk, upload"])
        self.assertEqual(thresholds(report, True, performance=False, per_run_percentiles=False), [])

    def test_durability_checks_other_topics_and_accepts_baseline_failures(self):
        work = Mock(image_intents={}, report_intents={})
        stack = Mock()
        report = {"clock": {"utcEpochStart": 0, "monotonicStart": 0}}
        other = {"topic": "notification_push", "effect_key": "synthetic", "tries": 1}
        for state, durable in (("ready", False), ("leased", False), ("done", False)):
            with self.subTest(state=state, durable=durable):
                stack.rows.return_value = [other | {"state": state, "durable": durable}]
                with self.assertRaisesRegex(AssertionError, "undrained work or a completed job"):
                    verify_durable(stack, work, [], report)
        stack.rows.return_value = [
            other | {"state": "done", "durable": True},
            other | {"state": "failed", "durable": False, "effect_key": "prior"},
        ]
        self.assertEqual(verify_durable(stack, work, [], report)[1]["checkedIntents"], 2)
        self.assertNotIn("WHERE o.topic", stack.rows.call_args.args[0])


class ObserverTests(unittest.TestCase):
    def test_records_an_unexpected_exception_in_the_sampling_thread(self):
        observer = Observer.__new__(Observer)
        observer.stop = threading.Event()
        observer.errors = []
        observer.samples = []
        observer.stack = Mock(rows=Mock(return_value=[]))
        observer.thread = threading.Thread(target=observer.observe)
        with patch.object(observer.stop, "wait", side_effect=lambda _: observer.stop.set()):
            observer.start_sampling()
            observer.thread.join(timeout=2)
        self.assertFalse(observer.thread.is_alive())
        self.assertEqual(len(observer.errors), 1)
        self.assertIn("IndexError", observer.errors[0])

    def test_records_thread_liveness_before_signalling_stop(self):
        observer = Observer.__new__(Observer)
        observer.started = 10
        observer.errors = []
        observer.stop = threading.Event()
        observer.thread = Mock()
        observer.thread.is_alive.side_effect = lambda: not observer.stop.is_set()
        with patch("measure.time.monotonic", return_value=110):
            observer.stop_sampling()
        self.assertTrue(observer.alive_at_stop)
        self.assertEqual(observer.expected_samples, 100)
        self.assertTrue(observer.stop.is_set())

    def test_sample_coverage_and_liveness_gate_the_run(self):
        report = gate_report()
        self.assertEqual(thresholds(report, True, performance=False, per_run_percentiles=False), [])
        for change in ({"samples": 89}, {"aliveAtStop": False}, {"errors": ["observer: IndexError"]}):
            with self.subTest(change=change):
                incomplete = report | {"observations": report["observations"] | change}
                self.assertEqual(thresholds(incomplete, True, performance=False, per_run_percentiles=False),
                                 ["resource/DB measurements are incomplete"])

    def test_reads_oom_counter_again_after_the_last_sample(self):
        observer = Observer.__new__(Observer)
        observer.containers = {"app": "fixture"}
        observer.cgroups = {"app": Path("/synthetic-cgroup")}
        observer.states = {"app": ("fixture-start", 0)}
        observer.actual_caps = {}
        observer.errors = []
        observer.expected_samples = 1
        observer.alive_at_stop = True
        state = {"OOMKilled": False, "Running": True, "StartedAt": "fixture-start"}
        observer.stack = Mock(docker=Mock(return_value=Mock(stdout=json.dumps([
            {"State": state, "RestartCount": 0},
        ]))))
        observer.samples = [{
            "db": gate_report()["observations"]["dbMax"] | dict.fromkeys(
                ("ready", "leased", "expired", "oldest_ready_s", "lock_waiters", "locks_not_granted"), 0),
            "resources": {"app": {"current": 1, "cpu": {}, "swap": 0, "peak": 1, "anon": 1,
                                  "summedRss": 1, "memoryEvents": {"oom": 0, "oom_kill": 0}}},
        }]
        with patch.object(observer, "metrics", return_value={"oom": 1, "oom_kill": 1}) as read:
            report = gate_report() | {"observations": observer.summary()}
        read.assert_called_once_with(Path("/synthetic-cgroup/memory.events"))
        self.assertEqual(report["observations"]["services"]["app"]["oomKills"], 1)
        self.assertEqual(thresholds(report, True, performance=False, per_run_percentiles=False),
                         ["primary service OOM, loss or restart"])

    def test_summed_rss_handles_task_exit_without_hiding_other_errors(self):
        group = Path("/synthetic-cgroup")
        with patch.object(Path, "read_text", side_effect=[
            "10001 10002 10003", FileNotFoundError(), ProcessLookupError(), "VmRSS:\t 32 kB\n",
        ]):
            self.assertEqual(Observer.rss(group), 32 * 1024)
        with patch.object(Path, "read_text", side_effect=["10001", PermissionError()]):
            with self.assertRaises(PermissionError):
                Observer.rss(group)


class OracleTests(unittest.TestCase):
    def test_core_scale_and_full_key_zeros(self):
        for scale in (1, 10, 100):
            with self.subTest(scale=scale):
                entries = [entry for i in range(scale) for entry in cohort_holdings(i)]
                self.assertEqual(len(dict(entries)), 733 * scale)
                self.assertEqual(sum(qty == 0 for _, qty in entries), 78 * scale)
                self.assertEqual(sum(qty % 1 != 0 for _, qty in entries), 6 * scale)
                self.assertEqual(sum(key[2] is not None for key, _ in entries), 6 * scale)
        self.assertIn(holding(core(0, "shelf", 0), core(0, "item", 0), core(0, "lot", 0)),
                      dict(cohort_holdings(0)))

    def test_missing_leg_and_extra_effect_falsify_reconciliation(self):
        expected = Counter({(1, 1, holding("room", "item"), Decimal("3")): 1,
                            (1, 1, holding("other", "item"), Decimal("-3")): 1})
        compare_counter(expected, expected.copy(), "legs")
        missing = expected.copy()
        missing.pop(next(iter(missing)))
        with self.assertRaisesRegex(AssertionError, "legs: 1 absent, 0 extra"):
            compare_counter(missing, expected, "legs")
        with self.assertRaisesRegex(AssertionError, "effects: 0 absent, 1 extra"):
            compare_counter(Counter({"job": 2}), Counter({"job": 1}), "effects")

    def test_receipt_identity_difference_counts_keys_only(self):
        work = Workload(Mock(scale=0, holdings={}), {})
        work.remember(Expectation("admin", "shared", "POST /uploads", 201, receipt={"bytes": 10}))
        work.remember(Expectation("admin", "missing", "POST /uploads", 201))
        shared = {"actor_id": actor("admin"), "command": "POST /uploads", "request_key": "shared",
                  "http_status": 201, "data": {"bytes": 10}}
        stack = Mock()
        stack.rows.side_effect = [[], [shared, shared | {"request_key": "extra"}]]
        with self.assertRaises(AssertionError) as error:
            work.reconcile(stack)
        self.assertEqual(str(error.exception), "receipt identities: 1 absent, 1 extra")

        stack.rows.side_effect = [[], [shared | {"data": {"bytes": 11}}, shared | {"request_key": "missing"}]]
        with self.assertRaisesRegex(AssertionError, "Durable receipt/outcome mismatch"):
            work.reconcile(stack)

    def test_distinct_512k_pngs_have_valid_chunk_crcs_and_pixels(self):
        seen = set()
        for i in range(20):
            data = png(11_000 + i, 512 * 1024)
            self.assertEqual(len(data), 512 * 1024)
            self.assertEqual(data[:8], b"\x89PNG\r\n\x1a\n")
            seen.add(hashlib.sha256(data).hexdigest())
            offset = 8
            decoded = None
            while offset < len(data):
                length, kind = struct.unpack_from(">I4s", data, offset)
                end = offset + 8 + length
                self.assertEqual(struct.unpack_from(">I", data, end)[0], zlib.crc32(data[offset + 4:end]))
                if kind == b"IDAT":
                    decoded = zlib.decompress(data[offset + 8:end])
                offset = end + 4
            self.assertEqual(len(decoded), 384 * (384 * 3 + 1))
        self.assertEqual(len(seen), 20)

    def test_nearest_rank_percentiles_keep_sample_size(self):
        self.assertEqual(percentiles(range(1, 101)), {"n": 100, "p50": 50, "p95": 95, "p99": 99, "max": 100})
        self.assertIsNone(percentiles([])["p95"])


class BackupTests(unittest.TestCase):
    def setUp(self):
        def stamp(t):
            return datetime.fromtimestamp(t, timezone.utc).isoformat()
        self.valid = {"state": "verified",
                      "backup": {"status": "verified", "type": "diff", "startedAt": stamp(105.2),
                                 "finishedAt": stamp(120), "label": "synthetic"},
                      "archive": {"status": "verified", "verifiedAt": stamp(126)},
                      "media": {"status": "verified", "verifiedAt": stamp(127)},
                      "checkpoint": {"method": "writer-barrier", "startedAt": stamp(120),
                                     "finishedAt": stamp(122), "cutoffAt": stamp(121),
                                     "barrierHeldMs": 2000, "lsn": "0/1337"}}

    def test_only_verified_inside_peak_with_bounded_writer_hold(self):
        self.assertEqual(validate_backup(self.valid, 0, 105.01, 128, 100, 280), self.valid)
        self.valid["checkpoint"].update(method="equivalent-capture", barrierHeldMs=0)
        self.assertEqual(validate_backup(self.valid, 0, 105.01, 128, 100, 280), self.valid)
        self.valid["checkpoint"].update(method="writer-barrier", barrierHeldMs=2001)
        with self.assertRaisesRegex(ValueError, "2 s bound"):
            validate_backup(self.valid, 0, 105.01, 128, 100, 280)

    def test_checkpoint_only_requires_a_skipped_physical_backup(self):
        self.valid["checkpoint"].update(method="equivalent-capture", barrierHeldMs=0)
        with self.assertRaisesRegex(ValueError, "Unexpected S1 backup type"):
            validate_backup(self.valid, 0, 105.01, 128, 100, 280, backup_type=None)
        self.valid["backup"] = dict(status="skipped", type=None, label=None, startedAt=None, finishedAt=None)
        self.assertEqual(validate_backup(self.valid, 0, 105.01, 128, 100, 280, backup_type=None), self.valid)
        self.valid["backup"]["label"] = "synthetic"
        with self.assertRaisesRegex(ValueError, "included a physical backup"):
            validate_backup(self.valid, 0, 105.01, 128, 100, 280, backup_type=None)

    def test_failed_no_overlap_missing_media_and_missing_wal_are_denied(self):
        with self.assertRaisesRegex(ValueError, "did not verify"):
            validate_backup(self.valid, 1, 105.01, 128, 100, 280)
        with self.assertRaisesRegex(ValueError, "wholly inside"):
            validate_backup(self.valid, 0, 105.01, 281, 100, 280)
        for key in ("media", "archive"):
            self.valid[key]["status"] = "failed"
            with self.assertRaisesRegex(ValueError, "proof is incomplete"):
                validate_backup(self.valid, 0, 105.01, 128, 100, 280)
            self.valid[key]["status"] = "verified"


class ObserverStopTests(unittest.TestCase):
    def test_stop_sampling_is_idempotent_and_keeps_the_first_window(self):
        observer = Observer.__new__(Observer)
        observer.stop = threading.Event()
        observer.thread = threading.Thread(target=lambda: None)
        observer.thread.start()
        observer.errors = []
        observer.started = time.monotonic() - 10
        observer.stop_sampling()
        first = observer.expected_samples
        observer.started -= 100
        observer.stop_sampling()
        self.assertEqual(observer.expected_samples, first)
        self.assertEqual(observer.errors, [])

if __name__ == "__main__":
    unittest.main()

