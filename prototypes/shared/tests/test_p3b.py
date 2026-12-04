"""Independent self-tests for functional-gate evidence and transport adapters."""

import subprocess
import tempfile
import time
import unittest
from argparse import Namespace
from contextlib import redirect_stdout
from io import StringIO
from pathlib import Path
from unittest.mock import MagicMock, patch

from p3a.__main__ import CASES, P3B_CASES, P3B_DEFERRED, P3B_REQUIREMENTS
from p3a.p3b_delivery import csv_bytes, csv_record, download, image, png_size
from p3a.oracle import Violation
from p3a.p3b_production import refusal
from p3a.p3b_support import Adapter, sha256, worker_invariants
from p3a.runner import Case, CaseReport, Exchange
from p3a.seeds import png


class P3bVerifierTests(unittest.TestCase):
    def test_gate_keeps_the_p3a_cases_and_requires_all_in_scope_ids(self):
        active = (*CASES, *P3B_CASES)
        names = [name for name, _, _ in active]
        self.assertEqual(len(CASES), 53)
        self.assertEqual(len(names), len(set(names)))
        self.assertEqual(set(P3B_REQUIREMENTS), {tag for _, tags, _ in active for tag in tags})
        self.assertEqual(len(P3B_DEFERRED), 3)
        self.assertTrue(all(reason.startswith("P3c") for _, _, reason in P3B_DEFERRED))

    def test_raw_transport_preserves_binary_and_repeated_cookie_headers(self):
        raw = png(16)
        exchange = Exchange(200, raw, (("Set-Cookie", "first"), ("Set-Cookie", "second")))
        self.assertEqual(exchange.content, raw)
        self.assertEqual(exchange.headers[1], ("Set-Cookie", "second"))
        self.assertEqual(exchange.header("SET-COOKIE"), "first")
        with self.assertRaisesRegex(AssertionError, "invalid JSON"):
            exchange.json()

    def test_terminal_thumbnail_denial_requires_exact_error_and_no_artifact(self):
        client = MagicMock()
        case = Case(CaseReport("failed-thumbnail", ()), client, None, None, None)
        client.exchange.return_value = Exchange(404, b'{"error":{"code":"NOT_FOUND","field":null}}', ())
        self.assertIsNone(download(case, "synthetic", variant="thumbnail", status=404, code="NOT_FOUND"))
        self.assertEqual(case.result.denied, 1)
        for received_status in (200, 404):
            with self.subTest(received_status=received_status):
                client.exchange.return_value = Exchange(received_status, png(16), (("Content-Type", "image/png"),))
                with self.assertRaisesRegex(AssertionError, rf"HTTP {received_status}.*image/png.*invalid JSON"):
                    download(case, "synthetic", variant="thumbnail", status=404, code="NOT_FOUND")
        self.assertEqual(case.result.denied, 1)

    def test_download_requires_private_no_store_and_rejects_cache_lifetimes(self):
        client = MagicMock()
        case = Case(CaseReport("private-original", ()), client, None, None, None)
        data = png(16)
        for header in ((), (("Cache-Control", "max-age=0"),), (("Cache-Control", "private"),),
                       (("Cache-Control", "no-store"),), (("Cache-Control", "private, no-store, max-age=60"),)):
            with self.subTest(header=header):
                client.exchange.return_value = Exchange(200, data, header)
                with self.assertRaisesRegex(AssertionError, "private and no-store"):
                    download(case, "synthetic")
        for header in ((("Cache-Control", "Private, NO-STORE"),),
                       (("Cache-Control", "private"), ("cache-control", "no-store"))):
            client.exchange.return_value = Exchange(200, data, header)
            self.assertEqual(download(case, "synthetic"), data)
        self.assertEqual(case.result.allowed, 2)

    def test_independent_png_validation_rejects_corrupt_and_oversize_thumbnails(self):
        self.assertEqual(png_size(png(16)), (1, 1))
        correct = image(256, 128)
        self.assertEqual(png_size(correct), (256, 128))
        with self.assertRaisesRegex(AssertionError, "dimensions"):
            png_size(image(320, 160))
        with self.assertRaisesRegex(AssertionError, "checksum"):
            png_size(correct[:-1] + b"\0")
        with self.assertRaisesRegex(AssertionError, "incomplete PNG"):
            png_size(correct[:-10])

    def test_expected_csv_quotes_and_escapes_formula_prefixes(self):
        cells = ["=X", "+X", "-X", "@X", "\tX", "\rX", "\nX", '  =X("Y")', " X=Y", "食材"]
        header = b'"placeId","itemId","lotId","unitId","condition","qty","baseUnit","itemCode","itemName","expiry"\n'
        for cell in cells:
            with self.subTest(cell=cell):
                expected = ("'" if cell in cells[:8] else "") + cell.replace('"', '""')
                self.assertEqual(csv_bytes([csv_record("place", "item", "CODE", cell, "2")]),
                                 header + f'"place","item","","","fit","2","ea","CODE","{expected}","none"\n'.encode())

    def test_worker_reconciliation_counts_corruption_as_failure(self):
        database = MagicMock()
        case = Case(CaseReport("offline-worker", ()), None, database, None, None)
        database.rows.return_value = []
        worker_invariants(case)
        self.assertEqual(case.result.reconciliation_failures, 0)
        database.rows.return_value = [{"id": 42}]
        with self.assertRaisesRegex(AssertionError, "no premature effects"):
            worker_invariants(case)
        self.assertEqual(case.result.reconciliation_failures, 1)

    def test_media_adapter_restores_fixture_even_when_the_case_raises(self):
        class MemoryAdapter(Adapter):
            def __init__(self, content):
                self.content = content

            def media(self, action, digest, data=None):
                if action == "read":
                    return self.content
                self.content = data

        data = png(101)
        adapter = MemoryAdapter(data)
        with self.assertRaisesRegex(RuntimeError, "synthetic interruption"):
            with adapter.missing_media(sha256(data)):
                self.assertIsNone(adapter.content)
                raise RuntimeError("synthetic interruption")
        self.assertEqual(adapter.content, data)
        with self.assertRaisesRegex(AssertionError, "differed"):
            with adapter.missing_media("a" * 64):
                self.fail("corrupt fixture must never be removed")
        self.assertEqual(adapter.content, data)

    def test_production_refusal_requires_diagnostic_nonzero_exit_and_no_remaining_containers(self):
        args = Namespace(engine_run="/synthetic/wrapper", stack_prefix="kufang2-smoke")
        diagnostic = "production refuses KUFANG_P3A_TEST_HOOKS\n"
        for exit_code, left, output, error in (
            (0, "", diagnostic, "nonzero exit"),
            (1, "kufang2-smoke-app-1", diagnostic, "left containers"),
            (1, "", "Docker daemon unavailable\n", "hook-refusal diagnostic"),
            (1, "", "KUFANG_P3A_TEST_HOOKS=1\nDocker connection refused\n", "hook-refusal diagnostic"),
            (1, "", "KUFANG_P3A_TEST_HOOKS=1: Docker connection refused\n", "hook-refusal diagnostic"),
            (1, "", "KUFANG_P3A_TEST_HOOKS must be unset\n", "hook-refusal diagnostic"),
            (1, "", "reject KUFANG_P3A_TEST_HOOKS\n", "hook-refusal diagnostic"),
            (1, "", "production refuses KUFANG_P3A_TEST_HOOK\n", "hook-refusal diagnostic"),
            (1, "another-stack-app-1", diagnostic, None),
        ):
            with (
                self.subTest(exit_code=exit_code, left=left, output=output),
                patch.dict("os.environ", {"P3B_PROFILE": "production", "KUFANG_P3A_TEST_HOOKS": "0"}),
                patch("p3a.p3b_production.Adapter") as adapter,
                patch("p3a.p3b_production.subprocess.check_output", side_effect=["", left]),
                patch("p3a.p3b_production.subprocess.run") as run,
                redirect_stdout(StringIO()),
            ):
                adapter.return_value.executable = Path(args.engine_run)
                run.return_value = subprocess.CompletedProcess([], exit_code, stdout=output)
                if error:
                    with self.assertRaisesRegex(Violation, error):
                        refusal(args)
                else:
                    refusal(args)
                self.assertEqual(run.call_args.args[0], [Path(args.engine_run), "up"])
                self.assertEqual(run.call_args.kwargs["env"]["KUFANG_P3A_TEST_HOOKS"], "1")

    def test_password_adapter_sends_both_values_through_hidden_pty(self):
        with tempfile.TemporaryDirectory() as folder:
            script = Path(folder) / "test-wrapper"
            script.write_text(
                "#!/usr/bin/env python3\n"
                "from getpass import getpass\n"
                "from sys import argv\n"
                "assert argv[1:] == ['password-reset', '--account', 'account', '--reason', 'reason']\n"
                "assert getpass('New password: ') == '  synthetic PTY value  '\n"
                "assert getpass('Confirm password: ') == '  synthetic PTY value  '\n"
            )
            script.chmod(0o700)
            started = time.monotonic()
            Adapter(script).reset("account", "reason", "  synthetic PTY value  ")
            self.assertLess(time.monotonic() - started, 10)
