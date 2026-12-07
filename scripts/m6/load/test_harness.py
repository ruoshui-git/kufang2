from collections import Counter
from datetime import datetime, timezone
from decimal import Decimal
import hashlib
import struct
import tarfile
import tempfile
import unittest
import zlib

from fixture import Fixture, cohort_holdings, core, holding, png
from measure import percentiles, validate_backup
from stack import LOAD_CONNECTION_LIMITS, LOAD_WORKERS, Stack, image_context_entry, limits
from workload import MIX, Workload, compare_counter, offers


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

    def test_warmup_and_timed_actions_use_same_reserved_loan_pool(self):
        work = Workload(Fixture(1), {})
        for rate, seconds in ((4, 60), (12, 60), (4, 180), (12, 180)):
            expected = {o.index for o in offers(rate, seconds, False) if o.operation == "settlement"}
            self.assertLessEqual(expected, set(work.settlement_plan))

    def test_caps(self):
        for cap, backup in ((1536, False), (3072, False), (3072, True)):
            envelope = limits(cap, backup)
            self.assertLessEqual(sum(ram for ram, _ in envelope.values()), cap)
            self.assertEqual(sum(cpu for _, cpu in envelope.values()), 2)
        with tempfile.TemporaryDirectory() as temp:
            self.assertTrue(Stack(temp, "release").project.startswith("kufang2-m6-s2-"))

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


if __name__ == "__main__":
    unittest.main()
