from contextlib import closing, nullcontext
from datetime import datetime, timezone
import fcntl
import hashlib
import io
import json
import os
import re
import signal
import socket
import sqlite3
import subprocess
import sys
import tempfile
import uuid
import unittest
from pathlib import Path
from subprocess import CompletedProcess
from unittest.mock import Mock, patch

import backup
import restore
from backup import WalDeadline, base_for, capture, db, run, scheduled_backup, verify_wal, wal_range
from media import MediaRepository, manifest_key, object_key, safe_entry, source_file, verified
from repository import pg_arguments
from settings import BackupError, media_config, pg_config, private_settings, repository_id

SHA = "a" * 64
JOB = "d4ca112b-e4e2-4c17-bfb7-091cbc79eace"
GENERATION = "5d175d1d-30f8-4afa-95cd-f60ab8f5643e"
MB = 1024 * 1024
# The production reserve, captured before any test patches it.
STATS_RESERVE = backup.WAL_STATS_RESERVE
ROOT = Path(__file__).resolve().parents[3]
WAL = tuple(f"000000010000000000000{i:03X}" for i in range(1, 5))
ARCHIVE_PATH = "archive/kufang/18-1/0000000100000000"
FULL = "20261206-070200F"
DATABASE = {"id": 1, "repo-key": 1}


class WalRepository:
    def __init__(self, segments):
        self.files = {segment: 16384 for segment in segments}
        self.reads = []

    def __call__(self, action, *args, timeout):
        if action == "repo-ls":
            bucket = args[0].rsplit("/", 1)[-1]
            return json.dumps({f"{segment}-{SHA[:40]}.gz": {"type": "file", "size": size}
                               for segment, size in self.files.items() if segment.startswith(bucket)})
        if action == "info":
            return json.dumps([{"name": "kufang", "status": {"code": 0},
                                "db": [DATABASE | {"system-id": 1234, "version": "18"}],
                                "archive": [{"id": "18-1", "database": DATABASE}],
                                "backup": [{"label": FULL, "type": "full", "database": DATABASE,
                                            "archive": {"start": WAL[0], "stop": WAL[0]}}]}])
        if action != "archive-get":
            raise AssertionError(action)
        segment, target = args
        self.reads.append(segment)
        if segment in self.files:
            with open(target, "wb") as output:
                output.truncate(MB)


class RecoveryCatalogTests(unittest.TestCase):
    def test_publication_changes_only_digest_membership_under_the_catalog_lock(self):
        with tempfile.TemporaryDirectory() as directory:
            inventory = Path(directory) / "inventory.csv"
            inventory.write_text(f"first,{SHA},blob,1\nsecond,{SHA},export,1\n")

            def inspect_sql(args, *, stdin, **_):
                sql = stdin.read()
                self.assertIn(backup.LOCK, sql)
                self.assertIn(r"\if :cutoff_conflicts", sql)
                self.assertIn("cutoff_at >= :'cutoff'::timestamptz", sql)
                self.assertIn(f"{SHA}\n{SHA}\n", sql)
                self.assertIn("INSERT INTO kufang.m6_recovery_root_span", sql)
                self.assertIn("s.until_cutoff IS NULL", sql)
                self.assertIn("SELECT DISTINCT digest FROM checkpoint_roots", sql)
                self.assertIn("UPDATE kufang.m6_recovery_root_span", sql)
                self.assertIn("max(cutoff_at)", sql)
                self.assertIn("cutoff_at < :'cutoff'::timestamptz", sql)
                self.assertLess(sql.index(backup.LOCK), sql.index("INSERT INTO kufang.m6_recovery_point"))
                self.assertLess(sql.index("UPDATE kufang.m6_recovery_root_span"), sql.index("COMMIT;"))
                return CompletedProcess(args, 0)

            with patch("backup.subprocess.run", side_effect=inspect_sql):
                backup.publish_catalog({"id": JOB, "cutoffAt": "2026-12-10T00:00:00Z", "baseLabel": FULL},
                                       inventory, "10:10:", {"repositoryId": GENERATION, "digest": SHA, "bytes": 100},
                                       GENERATION)

    def test_expiry_prunes_only_closed_spans_strictly_before_the_oldest_survivor(self):
        with patch("backup.sys.stdin", buffer=io.BytesIO(json.dumps([FULL]).encode())), \
                patch("backup.db", side_effect=["retention", None]) as database:
            backup.retention_roots(JOB)

        sql = database.call_args.args[0]
        self.assertLess(sql.index(backup.LOCK), sql.index("DELETE FROM kufang.m6_recovery_point"))
        self.assertIn("DELETE FROM kufang.m6_recovery_root_span", sql)
        self.assertLess(sql.index("DELETE FROM kufang.m6_recovery_point"),
                        sql.index("DELETE FROM kufang.m6_recovery_root_span"))
        self.assertIn("until_cutoff < (SELECT min(cutoff_at) FROM kufang.m6_recovery_point)", sql)
        self.assertIn("SELECT digest FROM kufang.m6_recovery_root_span", sql)
        self.assertIn("SELECT digest FROM kufang.m6_control_inventory", sql)
        self.assertIn("SELECT j.digest FROM kufang.m6_media_requirement", sql)


class WalArchiveWaitTests(unittest.TestCase):
    def setUp(self):
        self.spool = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.archive_status = self.spool / "pg_wal" / "archive_status"
        self.archive_status.mkdir(parents=True)
        self.enterContext(patch.dict(os.environ, {"PGDATA": str(self.spool)}))
        self.elapsed = 0
        self.enterContext(patch("backup.time.monotonic", side_effect=lambda: self.elapsed))
        self.sleep = self.enterContext(patch("backup.time.sleep", side_effect=self.advance_time))
        self.db = self.enterContext(patch("backup.db", return_value=""))
        # Short fixture deadlines sample stats until the end unless a test sets a reserve.
        self.enterContext(patch("backup.WAL_STATS_RESERVE", 0))

    def advance_time(self, seconds):
        self.elapsed += seconds

    def verify(self, repo):
        return verify_wal(WAL[0], WAL[-1], MB, self.spool, repo, archive_id="18-1")

    def test_waits_for_the_just_switched_segment(self):
        repo = WalRepository(WAL[:-1])
        previous = verify_wal(WAL[0], WAL[-2], MB, self.spool, repo, archive_id="18-1")
        repo.reads.clear()
        ready = self.archive_status / f"{WAL[-1]}.ready"
        ready.touch()

        def finish_archive(seconds):
            self.advance_time(seconds)
            self.assertEqual(repo.reads, [WAL[-2]])
            if self.sleep.call_count == 3:
                repo.files[WAL[-1]] = 16384
                ready.rename(ready.with_suffix(".done"))

        self.sleep.side_effect = finish_archive
        proof = verify_wal(WAL[0], WAL[-1], MB, self.spool, repo, archive_id="18-1", previous=previous)
        self.assertEqual(proof["checkedSegments"], 2)
        self.assertEqual(repo.reads, list(WAL[-2:]))
        self.assertEqual(self.sleep.call_count, 3)

    def test_missing_interior_segment_fails_without_waiting(self):
        repo = WalRepository((WAL[0], *WAL[2:]))
        (self.archive_status / f"{WAL[-1]}.done").touch()

        def command(action, *args, timeout):
            if action == "archive-get" and args[0] == WAL[1]:
                raise BackupError("pgbackup failed")
            return repo(action, *args, timeout=timeout)

        with self.assertRaisesRegex(BackupError, WAL[1]):
            self.verify(command)
        self.assertEqual(repo.reads, [WAL[0]])
        self.sleep.assert_not_called()
        self.db.assert_not_called()

    def test_checkpoint_verifies_after_archiver_retry(self):
        repo = WalRepository(WAL[:-1])
        ready = self.archive_status / f"{WAL[-1]}.ready"
        ready.touch()
        (self.spool / "repository-id").write_text(JOB)

        def db(sql, **kwargs):
            if "pg_stat_archiver" in sql:
                return self.archiver_observation(sql, WAL[-1])
            return ""

        def retry(seconds):
            self.advance_time(seconds)
            self.assertEqual(repo.reads, list(WAL[:-1]))
            repo.files[WAL[-1]] = 16384
            ready.rename(ready.with_suffix(".done"))

        def capture_checkpoint(spool, proof, checkpoint_id, hold):
            proof.update(cutoffAt="2026-12-10T00:00:00Z", lsn="0/2000100")
            return spool / "inventory.csv", "10:10:", f"kufang-{checkpoint_id}", WAL[1], WAL[-1], "1234", MB

        self.db.side_effect = db
        self.sleep.side_effect = retry
        publish_catalog = Mock()
        with (patch.dict(os.environ, {"KUFANG_BACKUP_BUILD": "fixture"}),
              patch.multiple("backup", STATE=self.spool, CONTROL=self.spool, STATUS=self.spool / "status.json",
                             WAL_PROOF=self.spool / "wal-proof.json", capture=capture_checkpoint,
                             acquire_hold=Mock(), release_hold=Mock(),
                             physical_status=Mock(return_value=json.loads(repo("info", timeout=120))[0]),
                             verify_wal=lambda *args, **kwargs: verify_wal(*args, command=repo, **kwargs),
                             publish_media=Mock(return_value={"status": "verified", "repositoryId": JOB,
                                                              "digest": SHA}),
                             publish_catalog=publish_catalog),
              patch("sys.stdout", new_callable=io.StringIO) as stdout):
            status = backup.backup_and_checkpoint(None)
        self.assertEqual(status, 0)
        self.assertEqual(json.loads(stdout.getvalue())["state"], "verified")
        publish_catalog.assert_called_once()
        self.assertFalse(any("DELETE FROM kufang.m6_recovery_catalog" in call.args[0]
                             for call in self.db.call_args_list))
        self.sleep.assert_called_once()
        self.assertEqual(repo.reads, list(WAL))

    @staticmethod
    def archiver_observation(sql, name):
        if "last_failed_time" in sql:
            return f"{name}|2026-12-10 00:00:01+00"
        return name

    def test_deadline_reports_latest_archiver_observations(self):
        repo = WalRepository(WAL[:-1])
        (self.archive_status / f"{WAL[-1]}.ready").touch()

        def db(sql, **kwargs):
            name = WAL[0] if self.elapsed < 1 else "00000002.history"
            return self.archiver_observation(sql, name)

        self.db.side_effect = db
        with patch("backup.WAL_DEADLINE", 2.5), self.assertRaises(WalDeadline) as raised:
            self.verify(repo)
        self.assertEqual(str(raised.exception),
                         f"WAL proof exceeded its deadline while waiting for WAL segment {WAL[-1]} "
                         "(archiver observations: last_failed_wal=00000002.history, "
                         "last_failed_time=2026-12-10 00:00:01+00)")
        self.assertEqual(repo.reads, list(WAL[:-1]))

    def test_wait_stops_at_the_wal_deadline(self):
        repo = WalRepository(WAL[:-1])
        (self.archive_status / f"{WAL[-1]}.ready").touch()
        with (patch("backup.WAL_DEADLINE", 2.5),
              self.assertRaisesRegex(WalDeadline, f"{WAL[-1]}.*check the PostgreSQL archiver log")):
            self.verify(repo)
        self.assertEqual(self.elapsed, 2.5)
        self.assertEqual([call.args[0] for call in self.sleep.call_args_list], [1, 1, .5])
        self.assertEqual([call.kwargs["timeout"] for call in self.db.call_args_list], [2.5, 1.5, .5])
        self.assertEqual(repo.reads, list(WAL[:-1]))

    def test_markerless_wal_already_in_repository_is_read_once(self):
        segment = WAL[-1]
        repo = WalRepository(WAL)
        (self.archive_status.parent / segment).touch()
        self.assertEqual(self.verify(repo)["checkedSegments"], len(WAL))
        self.assertEqual(repo.reads, list(WAL))
        self.sleep.assert_not_called()
        self.db.assert_not_called()
        self.assertFalse((self.spool / "archive-segment").exists())

    def test_waits_if_markers_are_absent_but_wal_is_present(self):
        segment = WAL[-1]
        repo = WalRepository(WAL[:-1])
        (self.archive_status.parent / segment).touch()

        def command(action, *args, timeout):
            result = repo(action, *args, timeout=timeout)
            if action == "archive-get" and args[0] == segment:
                if len(repo.reads) == len(WAL):
                    raise BackupError("archive-get failed")
                if self.sleep.call_count == 1:
                    Path(args[1]).write_bytes(b"truncated")
            return result

        def finish_archive(seconds):
            self.advance_time(seconds)
            self.assertEqual(repo.reads, list(WAL[:-1]) + [segment] * self.sleep.call_count)
            if self.sleep.call_count == 2:
                repo.files[segment] = 16384
                (self.archive_status / f"{segment}.done").touch()

        self.sleep.side_effect = finish_archive
        self.assertEqual(self.verify(command)["checkedSegments"], len(WAL))
        self.assertEqual(self.sleep.call_count, 2)
        self.assertEqual(repo.reads, [*WAL, segment, segment])

    def test_markerless_wal_stops_retrying_at_the_shared_deadline(self):
        segment = WAL[-1]
        repo = WalRepository(WAL[:-1])
        (self.archive_status.parent / segment).touch()
        with (patch("backup.WAL_DEADLINE", 2.5),
              self.assertRaisesRegex(WalDeadline, f"waiting for WAL segment {segment}")):
            self.verify(repo)
        self.assertEqual(self.elapsed, 2.5)
        self.assertEqual(repo.reads, [*WAL, segment, segment])

    def test_ready_marker_created_during_probe_requires_archive_completion(self):
        segment = WAL[-1]
        repo = WalRepository(WAL)
        (self.archive_status.parent / segment).touch()
        ready = self.archive_status / f"{segment}.ready"

        def command(action, *args, timeout):
            result = repo(action, *args, timeout=timeout)
            if action == "archive-get" and args[0] == segment and not self.sleep.call_count:
                ready.touch()
            return result

        def finish_archive(seconds):
            self.advance_time(seconds)
            self.assertEqual(repo.reads, list(WAL))
            ready.rename(ready.with_suffix(".done"))

        self.sleep.side_effect = finish_archive
        self.assertEqual(self.verify(command)["checkedSegments"], len(WAL))
        self.sleep.assert_called_once()
        self.assertEqual(repo.reads, [*WAL, segment])

    def test_archiver_stats_failure_logs_only_controlled_fields_and_proof_continues(self):
        segment = WAL[-1]
        repo = WalRepository(WAL)
        ready = self.archive_status / f"{segment}.ready"
        ready.touch()
        self.db.side_effect = db

        def finish_archive(seconds):
            self.advance_time(seconds)
            ready.rename(ready.with_suffix(".done"))

        self.sleep.side_effect = finish_archive
        with (patch("backup.subprocess.run", return_value=CompletedProcess(
                  backup.PSQL, 2, "", 'connection to socket "/private/socket" failed')),
              patch("sys.stderr", new_callable=io.StringIO) as stderr):
            self.assertEqual(self.verify(repo)["checkedSegments"], len(WAL))
        self.assertEqual(stderr.getvalue(), f"psql: archiver stats exited 2 for WAL segment {segment}\n")
        self.assertEqual(repo.reads, list(WAL))

    def test_archiver_stats_timeout_is_short_and_proof_continues(self):
        segment = WAL[-1]
        repo = WalRepository(WAL)
        ready = self.archive_status / f"{segment}.ready"
        ready.touch()
        self.db.side_effect = db

        def time_out(argv, *, timeout, **kwargs):
            self.assertLessEqual(timeout, 5)
            self.advance_time(timeout)
            ready.rename(ready.with_suffix(".done"))
            raise subprocess.TimeoutExpired(argv, timeout, stderr=b"/private/socket")

        with (patch("backup.subprocess.run", side_effect=time_out) as sample,
              patch("sys.stderr", new_callable=io.StringIO) as stderr):
            self.assertEqual(self.verify(repo)["checkedSegments"], len(WAL))
        sample.assert_called_once()
        self.assertEqual(stderr.getvalue(), "")
        self.assertEqual(repo.reads, list(WAL))

    def test_deadline_keeps_last_good_archiver_observation_when_samples_fail(self):
        segment = WAL[-1]
        repo = WalRepository(WAL[:-1])
        (self.archive_status / f"{segment}.ready").touch()
        self.db.side_effect = [
            self.archiver_observation("last_failed_time", WAL[0]),
            BackupError("psql failed"),
            subprocess.TimeoutExpired("psql", .5),
        ]
        with (patch("backup.WAL_DEADLINE", 2.5),
              self.assertRaisesRegex(WalDeadline, f"{segment}.*last_failed_wal={WAL[0]}")):
            self.verify(repo)
        self.assertEqual(self.elapsed, 2.5)
        self.assertEqual(repo.reads, list(WAL[:-1]))

    def test_deadline_keeps_last_failure_after_an_empty_stats_sample(self):
        segment = WAL[-1]
        repo = WalRepository(WAL[:-1])
        (self.archive_status / f"{segment}.ready").touch()
        # A stats reset returns no failure row after an observed failure.
        self.db.side_effect = [self.archiver_observation("last_failed_time", WAL[0]), "", ""]
        with (patch("backup.WAL_DEADLINE", 2.5),
              self.assertRaisesRegex(WalDeadline, f"{segment}.*last_failed_wal={WAL[0]}")):
            self.verify(repo)
        self.assertEqual(self.db.call_count, 3)

    def test_stats_sampling_leaves_the_end_of_the_deadline_for_readback(self):
        segment = WAL[-1]
        repo = WalRepository(WAL[:-1])
        ready = self.archive_status / f"{segment}.ready"
        ready.touch()

        def slow_stats(sql, *, timeout, **kwargs):
            self.advance_time(timeout)
            raise subprocess.TimeoutExpired("psql", timeout)

        def finish_archive(seconds):
            self.advance_time(seconds)
            if self.elapsed >= 10:
                repo.files[segment] = 16384
                ready.rename(ready.with_suffix(".done"))

        self.db.side_effect = slow_stats
        self.sleep.side_effect = finish_archive
        # Use the production reserve so lowering it fails this test.
        self.assertGreaterEqual(STATS_RESERVE, 10)
        with patch("backup.WAL_DEADLINE", STATS_RESERVE + 2), patch("backup.WAL_STATS_RESERVE", STATS_RESERVE):
            self.assertEqual(self.verify(repo)["checkedSegments"], len(WAL))
        # Only the first poll samples, and only within the time before the reserve.
        self.assertEqual([call.kwargs["timeout"] for call in self.db.call_args_list], [2])
        self.assertEqual(repo.reads, list(WAL))

    def test_archive_completing_during_a_stats_sample_skips_the_sleep(self):
        segment = WAL[-1]
        repo = WalRepository(WAL[:-1])
        ready = self.archive_status / f"{segment}.ready"
        ready.touch()

        def archive_during_sample(sql, **kwargs):
            repo.files[segment] = 16384
            ready.rename(ready.with_suffix(".done"))
            return ""

        self.db.side_effect = archive_during_sample
        self.assertEqual(self.verify(repo)["checkedSegments"], len(WAL))
        self.sleep.assert_not_called()
        self.assertEqual(repo.reads, list(WAL))

    def test_archive_get_failure_logs_only_controlled_fields(self):
        segment = WAL[-1]
        (self.archive_status / f"{segment}.done").touch()
        with (patch("backup.subprocess.run", return_value=CompletedProcess(
                  [backup.PG, "archive-get"], 1, "", "unable to read /private/repository/file")),
              patch("sys.stderr", new_callable=io.StringIO) as stderr,
              self.assertRaisesRegex(BackupError, f"could not read required WAL segment {segment}")):
            verify_wal(segment, segment, MB, self.spool, archive_id="18-1")
        self.assertEqual(stderr.getvalue(), f"pgbackup: archive-get exited 1 for WAL segment {segment}\n")

    def test_missing_markers_and_wal_go_straight_to_readback(self):
        repo = WalRepository(WAL[:-1])
        segment = WAL[-1]
        ready = self.archive_status / f"{segment}.ready"
        done = ready.with_suffix(".done")
        wal = self.archive_status.parent / segment
        seen = []
        stat = Path.stat

        def record_stat(path, *args, **kwargs):
            if path in (done, ready, wal):
                seen.append(path)
            return stat(path, *args, **kwargs)

        with patch.object(Path, "stat", record_stat), self.assertRaisesRegex(BackupError, segment):
            self.verify(repo)
        self.assertEqual(seen, [done, ready, done, wal])
        self.assertEqual(repo.reads, list(WAL))
        self.sleep.assert_not_called()
        self.db.assert_not_called()

    def test_checks_done_again_if_ready_disappears_during_busy_check(self):
        repo = WalRepository(WAL[:-1])
        ready = self.archive_status / f"{WAL[-1]}.ready"
        done = ready.with_suffix(".done")
        ready.touch()
        wal = self.archive_status.parent / WAL[-1]
        wal.touch()
        seen = []
        stat = Path.stat

        def finish_before_ready_stat(path, *args, **kwargs):
            if path in (done, ready, wal):
                seen.append(path)
            if path == ready:
                repo.files[WAL[-1]] = 16384
                ready.rename(done)
            return stat(path, *args, **kwargs)

        with patch.object(Path, "stat", finish_before_ready_stat):
            self.assertEqual(self.verify(repo)["checkedSegments"], len(WAL))
        self.assertEqual(seen, [done, ready, done])
        self.sleep.assert_not_called()
        self.db.assert_not_called()

    def test_archive_status_stat_errors_name_only_the_segment(self):
        repo = WalRepository(WAL)
        ready = self.archive_status / f"{WAL[-1]}.ready"
        stat = Path.stat

        def deny_stat(path, *args, **kwargs):
            if path == ready:
                raise PermissionError(13, "Permission denied", str(path))
            return stat(path, *args, **kwargs)

        with patch.object(Path, "stat", deny_stat), self.assertRaises(BackupError) as raised:
            self.verify(repo)
        self.assertEqual(str(raised.exception), f"could not inspect archive status for WAL segment {WAL[-1]}")
        self.assertEqual(repo.reads, list(WAL[:-1]))

    def test_silent_command_failure_logs_only_the_action_and_exit_code(self):
        for argv, sql, expected in (
            (["/opt/kufang-backup/pgbackup", "archive-get", WAL[-1], "/private/spool"], None,
             "pgbackup: archive-get exited 1\n"),
            (["psql", "-XwqAt", "-v", "secret=fixture"], "SELECT 'private';", "psql: query exited 1\n"),
        ):
            with (self.subTest(command=argv[0]),
                  patch("backup.subprocess.run", return_value=CompletedProcess(argv, 1, "", "")),
                  patch("sys.stderr", new_callable=io.StringIO) as stderr):
                with self.assertRaises(BackupError):
                    run(argv, sql=sql)
                self.assertEqual(stderr.getvalue(), expected)


class WalRegressionTests(unittest.TestCase):
    def test_restore_metadata_commands_use_repository_options_only(self):
        with patch("restore.run") as run:
            restore.pg("info", "--output=json")
            self.assertEqual(run.call_args.args[0][3:], ["info", "--output=json"])
            restore.pg("repo-ls", ARCHIVE_PATH)
            self.assertEqual(run.call_args.args[0][3:], ["--output=json", "repo-ls", ARCHIVE_PATH])

    def test_checkpoint_rejects_lost_interior_wal_after_a_verified_prefix(self):
        repo = WalRepository(WAL[:3])
        with tempfile.TemporaryDirectory() as directory:
            spool = Path(directory)
            previous = verify_wal(WAL[0], WAL[2], MB, spool, repo, archive_id="18-1")
            self.assertEqual(repo.reads, list(WAL[:3]))
            del repo.files[WAL[1]]
            repo.files[WAL[3]] = 16192
            with self.assertRaisesRegex(BackupError, WAL[1]):
                verify_wal(WAL[0], WAL[3], MB, spool, repo, archive_id="18-1", previous=previous)
            self.assertEqual(repo.reads[3:], list(WAL[2:]))

    def test_checkpoint_rejects_a_truncated_archived_wal_object(self):
        repo = WalRepository(WAL)
        with tempfile.TemporaryDirectory() as directory:
            spool = Path(directory)
            previous = verify_wal(WAL[0], WAL[2], MB, spool, repo, archive_id="18-1")
            for truncated, error in ((0, WAL[1]), (16383, "metadata changed")):
                with self.subTest(truncated=truncated), self.assertRaisesRegex(BackupError, error):
                    repo.files[WAL[1]] = truncated
                    verify_wal(WAL[0], WAL[3], MB, spool, repo, archive_id="18-1", previous=previous)

    def test_checkpoint_rejects_an_oversize_range_even_with_an_endpoint(self):
        # 4097 segments at a one-MiB segment size.
        end = "000000010000000100000000"
        repo = WalRepository((end,))
        with tempfile.TemporaryDirectory() as directory, self.assertRaisesRegex(BackupError, "range exceeds"):
            verify_wal("000000010000000000000000", end, MB, Path(directory), repo,
                       archive_id="18-1", previous={"end": end})
        self.assertEqual(repo.reads, [])

    def capture_at_wal_positions(self, insert_lsn, switch_lsn):
        segment_bytes = 16 * MB
        switches = []

        def database(sql, output=None, **variables):
            if output is not None:
                if "REPEATABLE READ" in sql:
                    output.write("10:10:\n")
                return
            if "pg_create_restore_point" in sql:
                return f"2026-12-10T00:00:00.000000Z|0/2000100|{WAL[1]}|1234|{segment_bytes}"
            if "pg_walfile_name" in sql:
                if "pg_switch_wal()" in sql:
                    switches.extend(re.findall(r"pg_switch_wal\(\)", sql))
                    self.assertEqual(" ".join(sql.split()),
                                     "SELECT pg_walfile_name(lsn - CASE "
                                     "WHEN (pg_walfile_name_offset(lsn)).file_offset = 40 "
                                     "THEN 40 ELSE 0 END - 1) "
                                     "FROM (SELECT pg_switch_wal() AS lsn OFFSET 0) switched;")
                    offset = switch_lsn % segment_bytes
                    lsn = switch_lsn - (40 if offset == 40 else 0) - 1
                else:
                    subtraction = re.search(r"pg_current_wal_insert_lsn\(\) - (\d+)", sql)
                    lsn = insert_lsn - int(subtraction[1])
                # PostgreSQL 18.7 pg_walfile_name() names the segment containing
                # the given byte; the SQL's own "- 1" selects the closed segment.
                return f"0000000100000000{lsn // segment_bytes:08X}"
            if "pg_snapshot_xip" in sql:
                return "t"
            return "10:10:"

        with tempfile.TemporaryDirectory() as directory, patch("backup.db", side_effect=database):
            end = capture(Path(directory), {}, JOB, GENERATION)[4]
        self.assertEqual(len(switches), 1)
        return end

    def test_capture_uses_closed_segment_if_timed_switch_already_closed_fence(self):
        # A timed switch between the sample and explicit switch returns the next boundary.
        self.assertEqual(self.capture_at_wal_positions(0x2000200, 0x3000000), WAL[1])
        # A switch that inserts its own record returns the end of that record.
        self.assertEqual(self.capture_at_wal_positions(0x2000200, 0x2000218), WAL[1])

    def test_capture_uses_closed_segment_if_timed_switch_precedes_fence_sample(self):
        # WAL after the long header really is in the next segment.
        with self.assertRaisesRegex(BackupError, "time fence"):
            self.capture_at_wal_positions(0x3000048, 0x3000000)
        # PostgreSQL 18.7 reports the end of the 40-byte header in empty S+1.
        # The subsequent no-op switch returns the start of S+1, proving S.
        self.assertEqual(self.capture_at_wal_positions(0x3000028, 0x3000000), WAL[1])

    def test_capture_uses_closed_segment_if_switch_record_exactly_fills_it(self):
        self.assertEqual(self.capture_at_wal_positions(0x2FFFFE8, 0x3000028), WAL[1])
        # A switch record that continues after the long header closes both segments.
        self.assertEqual(self.capture_at_wal_positions(0x2FFFFF0, 0x3000030), WAL[2])

    def test_endpoint_does_not_require_a_new_migration(self):
        self.assertFalse(any((ROOT / "kufang/database/migrations").glob("*backup_wal_endpoint.php")))

    def test_restore_base_is_latest_compatible_full_or_diff(self):
        backups = [
            {"label": FULL, "type": "full", "database": DATABASE, "archive": {"start": WAL[0], "stop": WAL[0]}},
            {"label": FULL + "_20261207-070200D", "type": "diff", "database": DATABASE,
             "archive": {"start": WAL[1], "stop": WAL[1]}, "prior": FULL, "reference": [FULL]},
            {"label": FULL + "_20261207-080200I", "type": "incr", "database": DATABASE,
             "archive": {"start": WAL[2], "stop": WAL[2]}},
        ]
        stanza = {"backup": backups, "db": [DATABASE | {"system-id": 1234, "version": "18"}]}
        self.assertEqual(base_for(stanza, "1234", WAL[3]), backups[1])
        self.assertEqual(base_for(stanza, "1234", WAL[3], label=backups[1]["label"]), backups[1])

    def incompatible_differential_parents(self):
        fallback = {"label": "20261129-070200F", "type": "full", "database": DATABASE,
                    "archive": {"start": WAL[0], "stop": WAL[0]}}
        full = fallback | {"label": FULL}
        diff = {"label": FULL + "_20261207-070200D", "type": "diff", "database": DATABASE,
                "archive": {"start": WAL[1], "stop": WAL[1]}, "prior": FULL, "reference": [FULL]}
        other_db = {"id": 2, "repo-key": 1}
        other_repo = {"id": 1, "repo-key": 2}
        other_system = {"id": 3, "repo-key": 1}
        databases = [database | {"system-id": 1234, "version": "18"}
                     for database in (DATABASE, other_db, other_repo)]
        databases.append(other_system | {"system-id": 5678, "version": "18"})
        for problem, parents, differential, expected in (
            ("missing full", [], diff, fallback),
            ("full in error", [full | {"error": True}], diff, fallback),
            ("prior is not full", [full | {"type": "incr"}], diff, fallback),
            ("different DB ID", [full | {"database": other_db}], diff, full | {"database": other_db}),
            ("different repository", [full | {"database": other_repo}], diff, full | {"database": other_repo}),
            ("different system", [full | {"database": other_system}], diff, fallback),
            ("missing prior", [full], diff | {"prior": None}, full),
            ("inconsistent references", [full], diff | {"reference": [fallback["label"]]}, full),
        ):
            yield problem, {"backup": [fallback, *parents, differential], "db": databases}, expected

    def test_latest_base_skips_differentials_without_a_compatible_parent_full(self):
        for problem, stanza, expected in self.incompatible_differential_parents():
            with self.subTest(problem=problem):
                self.assertEqual(base_for(stanza, "1234", WAL[3]), expected)

    def test_pinned_base_refuses_differentials_without_a_compatible_parent_full(self):
        for problem, stanza, _ in self.incompatible_differential_parents():
            with self.subTest(problem=problem), self.assertRaisesRegex(BackupError, "no compatible preceding"):
                base_for(stanza, "1234", WAL[3], label=stanza["backup"][-1]["label"])

    def test_restore_checks_pinned_archive_before_pgbackrest_restore(self):
        meta = {"wal": {"start": WAL[0], "end": WAL[2], "segmentBytes": MB, "segments": 3},
                "timeline": 1, "marker": f"kufang-{JOB}", "baseLabel": "20261206-070200F",
                "systemIdentifier": "1234"}
        with tempfile.TemporaryDirectory() as directory:
            pin = Path(directory) / "pin.json"
            pin.write_text(json.dumps({"id": JOB}))
            repo = WalRepository((WAL[0], WAL[2]))
            with (patch.object(sys, "argv", ["restore", "--pin", str(pin)]),
                  patch("restore.private_settings"), patch("restore.prepare"),
                  patch("restore.read_manifest", return_value=(meta, pin)),
                  patch("restore.pg", side_effect=lambda action, *args, timeout=120: repo(action, *args, timeout=timeout)) as pg,
                  patch("restore.start_database", side_effect=AssertionError("replay must not start")),
                  patch("sys.stdout", new_callable=io.StringIO) as output,
                  self.assertRaises(SystemExit)):
                restore.main()
            self.assertEqual(json.loads(output.getvalue())["phase"], "archive")
            self.assertIn("repo-ls", [call.args[0] for call in pg.call_args_list])
            self.assertNotIn("restore", [call.args[0] for call in pg.call_args_list])

    def test_archive_timeout_rejects_invalid_values_before_database_setup(self):
        script = ROOT / "kufang/ops/backup/db-start"
        with tempfile.TemporaryDirectory() as directory:
            stub = Path(directory) / "install"
            stub.write_text("#!/bin/sh\nexit 86\n")
            stub.chmod(0o700)
            env = os.environ | {"PATH": directory + ":" + os.environ["PATH"]}
            env.pop("KUFANG_BACKUP_ARCHIVE_TIMEOUT", None)
            for value in (None, "60", "300", "147", "0", "59", "301", "60s", "1min", "2.5", "-60", " 60", ""):
                with self.subTest(value=value):
                    result = subprocess.run(
                        ["sh", script], capture_output=True, text=True, check=False,
                        env=env if value is None else env | {"KUFANG_BACKUP_ARCHIVE_TIMEOUT": value},
                    )
                    self.assertEqual(result.returncode, 86 if value in (None, "60", "300", "147") else 2)

    def test_posix_role_files_must_agree_on_retention(self):
        script = ROOT / "scripts/m6/recovery/staging.sh"
        settings = {"type": "posix", "repositoryId": JOB, "dbCipherPass": "fixture",
                    "mediaCryptPass": "fixture", "mediaCryptSalt": "fixture"}
        with tempfile.TemporaryDirectory() as directory:
            roles = [Path(directory) / role for role in ("writer", "retention", "reader")]
            for days, allowed in (((None, None, None), True), ((14, 14, 14), True), ((14, 35, 14), False),
                                  ((None, 14, 14), False), ((14, 14, True), False)):
                with self.subTest(days=days):
                    for path, day in zip(roles, days, strict=True):
                        path.write_text(json.dumps(settings if day is None else settings | {"retentionFullDays": day}))
                        path.chmod(0o600)
                    result = subprocess.run(
                        ["bash", "-c", 'source "$1"; shift; staging_settings "$@"', "bash", script, *roles],
                        capture_output=True, text=True, check=False,
                    )
                    self.assertEqual(result.returncode == 0, allowed, result.stderr)



class RecoveryTests(unittest.TestCase):
    def test_physical_schedule_runs_only_off_hours_once_per_utc_day(self):
        status = {"lastSuccessfulBackupAt": "2026-12-05T02:00:00+00:00"}
        for day, hour, expected in ((6, 1, None), (6, 2, "full"), (6, 4, None),
                                    (7, 2, "diff"), (5, 3, None)):
            with self.subTest(day=day, hour=hour):
                self.assertEqual(scheduled_backup(status, datetime(2026, 12, day, hour, tzinfo=timezone.utc)),
                                 expected)

    def test_export_layouts_and_blob(self):
        paths = (SHA, f".exports/{JOB}/{SHA}", f".exports/{JOB}/{GENERATION}/{SHA}")
        self.assertEqual(safe_entry(paths[0], SHA, "blob", 1), [SHA])
        self.assertEqual(safe_entry(paths[1], SHA, "export", 1), [".exports", JOB, SHA])
        self.assertEqual(safe_entry(paths[2], SHA, "export", 1), [".exports", JOB, GENERATION, SHA])

    def test_path_refuses_staging_and_traversal(self):
        for path in (f"../{SHA}", f"/{SHA}", f".exports/staging/{SHA}", f".exports/{JOB}/../{SHA}"):
            with self.subTest(path=path), self.assertRaises(BackupError):
                safe_entry(path, SHA, "export", 1)
        for size in (0, 129 * MB):
            with self.assertRaises(BackupError):
                safe_entry(SHA, SHA, "blob", size)

    def test_source_refuses_symlinks(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "target").write_bytes(b"fixture")
            (root / SHA).symlink_to(root / "target")
            with self.assertRaises(OSError):
                source_file(root, [SHA])
            (root / "child").symlink_to(root)
            with self.assertRaises(OSError):
                source_file(root, ["child", "target"])
            with source_file(root, ["target"]) as source:
                self.assertEqual(source.read(), b"fixture")

    def test_stream_requires_expected_length_and_digest(self):
        digest = "f16d05ec6b29248d2c61adb1e9263f78e4f7bace1b955014a2d17872cfe4064d"
        self.assertEqual(digest, hashlib.sha256(b"fixture").hexdigest())
        target = io.BytesIO()
        verified(io.BytesIO(b"fixture"), digest, 7, target)
        self.assertEqual(target.getvalue(), b"fixture")
        for data, size in ((b"fixtur", 7), (b"fixture\n", 7), (b"Fixture", 7)):
            with self.assertRaises(BackupError):
                verified(io.BytesIO(data), digest, size)

    def test_wal_range_rolls_into_next_log(self):
        self.assertEqual(list(wal_range("0000000100000000000000FE", "000000010000000100000001", 16 * MB)), [
            "0000000100000000000000FE", "0000000100000000000000FF", "000000010000000100000000",
            "000000010000000100000001",
        ])

    def test_wal_range_refuses_wrong_timeline_and_segment(self):
        for last, size in (("000000020000000000000000", 16 * MB), ("000000010000000000000100", 16 * MB),
                           ("000000010000000100000000", 17 * MB)):
            with self.assertRaises(BackupError):
                list(wal_range("000000010000000000000001", last, size))

    def test_wal_proof_extends_an_old_verified_prefix(self):
        repo = WalRepository(WAL)
        with tempfile.TemporaryDirectory() as directory:
            spool = Path(directory)
            previous = verify_wal(WAL[0], WAL[1], MB, spool, repo, archive_id="18-1")
            repo.reads.clear()
            proof = verify_wal(WAL[0], WAL[3], MB, spool, repo, archive_id="18-1", previous=previous)
        self.assertEqual(repo.reads, list(WAL[1:]))
        self.assertEqual(proof["start"], WAL[0])
        self.assertEqual(proof["end"], WAL[3])
        self.assertEqual(proof["segments"], 4)
        self.assertEqual(proof["checkedSegments"], 3)

    def test_wal_proof_fails_when_the_endpoint_cannot_be_revalidated(self):
        repo = WalRepository(WAL)
        with tempfile.TemporaryDirectory() as directory:
            spool = Path(directory)
            previous = verify_wal(WAL[0], WAL[1], MB, spool, repo, archive_id="18-1")
            repo.reads.clear()
            del repo.files[WAL[1]]
            with self.assertRaisesRegex(BackupError, "missing or invalid"):
                verify_wal(WAL[0], WAL[3], MB, spool, repo, archive_id="18-1", previous=previous)
        self.assertEqual(repo.reads, [WAL[1]])

    def test_wal_proof_rejects_a_gap_after_the_endpoint(self):
        repo = WalRepository((WAL[0], WAL[1], WAL[3]))
        with tempfile.TemporaryDirectory() as directory:
            spool = Path(directory)
            previous = verify_wal(WAL[0], WAL[1], MB, spool, repo, archive_id="18-1")
            repo.reads.clear()
            with self.assertRaisesRegex(BackupError, WAL[2]):
                verify_wal(WAL[0], WAL[3], MB, spool, repo, archive_id="18-1", previous=previous)
        self.assertEqual(repo.reads, list(WAL[1:3]))

    def test_wal_proof_ignores_an_endpoint_on_an_old_timeline(self):
        start = "000000020000000000000001"
        end = "000000020000000000000002"
        repo = WalRepository((start, end))
        with tempfile.TemporaryDirectory() as directory:
            proof = verify_wal(start, end, MB, Path(directory), repo, archive_id="18-1",
                               previous={"end": WAL[1]})
        self.assertEqual(repo.reads, [start, end])
        self.assertEqual(proof["checkedSegments"], 2)

    def test_wal_proof_keeps_the_segment_bound_without_an_endpoint(self):
        command = Mock()
        with tempfile.TemporaryDirectory() as directory, self.assertRaisesRegex(BackupError, "WAL proof range"):
            verify_wal("000000010000000000000000", "000000010000000100000000", MB, Path(directory), command,
                       archive_id="18-1")
        command.assert_not_called()

    def test_wal_proof_caps_each_read_by_the_remaining_deadline(self):
        segment = "000000010000000000000001"
        command = Mock(side_effect=subprocess.TimeoutExpired("archive-get", 1))
        with (tempfile.TemporaryDirectory() as directory,
              patch("backup.time.monotonic", side_effect=[0, 239]),
              self.assertRaisesRegex(BackupError, "WAL proof exceeded its deadline")):
            verify_wal(segment, segment, MB, Path(directory), command, archive_id="18-1")
        self.assertEqual(command.call_args.kwargs["timeout"], 1)

    def test_physical_retention_days_are_configurable(self):
        config = {"type": "posix", "dbCipherPass": "fixture"}
        self.assertIn("repo1-retention-full=35\n", pg_config(config))
        self.assertIn("repo1-retention-full=14\n", pg_config(config | {"retentionFullDays": 14}))

    def test_physical_retention_days_reject_invalid_settings(self):
        config = {"type": "posix", "dbCipherPass": "fixture"}
        for invalid in (0, -1, 366, True, "14", 14.0, None):
            with self.subTest(invalid=invalid), self.assertRaisesRegex(BackupError, "retentionFullDays"):
                pg_config(config | {"retentionFullDays": invalid})

    MISSING = ((3, b""), (4, b""), (0, b"null"), (0, b""), (0, b"null\n"))

    def test_s3_broker_publishes_only_after_a_missing_manifest_stat(self):
        for missing in self.MISSING:
            with self.subTest(missing=missing), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                (root / "media").mkdir()
                config = root / "rclone.conf"
                config.write_text("type = s3\n")
                repository = MediaRepository(config)
                stored = {}

                def rclone(_config, action, *args, stdin=None, pass_fds=()):
                    if action == "lsjson":
                        if args[-1] in stored:
                            return CompletedProcess([], 0, stdout=b'{"Name": "manifest", "IsDir": false}')
                        return CompletedProcess([], missing[0], stdout=missing[1])
                    self.assertEqual(action, "rcat")
                    stored[args[0]] = stdin.read()
                    return CompletedProcess([], 0)

                with patch("media.REPOSITORY", root), patch("media.rclone", side_effect=rclone), \
                        patch.object(repository, "copy_from_repo"), patch.object(repository, "list_objects", return_value=()):
                    repository.publish({"id": JOB, "repositoryId": JOB}, io.StringIO())
                    key = "media:" + manifest_key(JOB)
                    first = stored[key]
                    with self.assertRaisesRegex(BackupError, "manifest already exists"):
                        repository.publish({"id": JOB, "repositoryId": JOB, "changed": True}, io.StringIO())
                    self.assertEqual(stored, {key: first})

    def test_s3_broker_refuses_to_publish_after_a_failed_lookup(self):
        for failure in ((5, b""), (1, b""), (0, b"not json"), (0, b"[]")):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                (root / "media").mkdir()
                config = root / "rclone.conf"
                config.write_text("type = s3\n")
                repository = MediaRepository(config)
                with patch("media.REPOSITORY", root), \
                        patch("media.rclone", return_value=CompletedProcess([], *failure)) as lookup, \
                        patch.object(repository, "list_objects", return_value=()):
                    with self.assertRaisesRegex(BackupError, "could not check repository object"):
                        repository.publish({"id": JOB, "repositoryId": JOB}, io.StringIO())
                    lookup.assert_called_once()
                    self.assertEqual(lookup.call_args.args, (config, "lsjson", "--stat", "media:" + manifest_key(JOB)))

    def test_s3_manifest_upload_requests_conditional_create_after_a_missing_lookup(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "media").mkdir()
            config = root / "rclone.conf"
            config.write_text("type = s3\n")
            repository = MediaRepository(config)
            # Simulate another writer creating the manifest after the lookup.
            stored = b"other manifest"

            def rclone(_config, action, *args, stdin=None, pass_fds=()):
                nonlocal stored
                if action == "lsjson":
                    return CompletedProcess([], 4, stdout=b"")
                self.assertEqual(action, "rcat")
                self.assertIn("--s3-upload-cutoff", args)
                self.assertEqual(args[args.index("--s3-upload-cutoff") + 1], "1Gi")
                for flag in ("--s3-no-head-object", "--s3-no-head", "--s3-no-check-bucket"):
                    self.assertIn(flag, args)
                if "--header" in args and args[args.index("--header") + 1] == "If-None-Match: *":
                    return CompletedProcess([], 1)
                stored = stdin.read()
                return CompletedProcess([], 0)

            with patch("media.REPOSITORY", root), patch("media.rclone", side_effect=rclone), \
                    patch.object(repository, "copy_from_repo"), patch.object(repository, "list_objects", return_value=()):
                with self.assertRaisesRegex(BackupError, "media write failed"):
                    repository.publish({"id": JOB, "repositoryId": JOB}, io.StringIO())
            self.assertEqual(stored, b"other manifest")

    def test_mutating_child_keeps_publication_lock_after_publisher_is_killed(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "media").mkdir()
            config = root / "rclone.conf"
            config.write_text("type = s3\n")
            ready, child = socket.socketpair()
            with ready, child:
                ready.settimeout(5)
                pid = os.fork()
                if pid == 0:
                    ready.close()

                    def rclone(_config, _action, **kwargs):
                        return subprocess.run(
                            [sys.executable, "-c", "import os; os.write(1, b'x'); os.read(0, 1)"],
                            stdin=child, stdout=child, timeout=8, **kwargs,
                        )

                    try:
                        repo = MediaRepository(config)
                        with patch("media.REPOSITORY", root), patch("media.rclone", side_effect=rclone), \
                                patch.object(repo, "publish_locked", side_effect=lambda *_args: repo.run("rcat")):
                            repo.publish({}, io.StringIO())
                    finally:
                        os._exit(0)
                child.close()
                try:
                    self.assertEqual(ready.recv(1), b"x")
                finally:
                    os.kill(pid, signal.SIGKILL)
                    os.waitpid(pid, 0)
                lock = os.open(root / "media", os.O_RDONLY | os.O_DIRECTORY)
                try:
                    with self.assertRaises(BlockingIOError):
                        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    ready.sendall(b"x")
                    self.assertEqual(ready.recv(1), b"")
                    fcntl.flock(lock, fcntl.LOCK_EX)
                finally:
                    os.close(lock)

    def test_repository_broker_admits_only_expected_writer_commands(self):
        remote = ("pgbackrest --config=/run/kufang-backup/pgbackrest.conf --remote-type=repo --repo=1 "
                  "--stanza=kufang --repo1-path=/var/lib/kufang-backup-repository/db ")
        self.assertEqual(pg_arguments(remote + "backup:remote")[-1], "backup:remote")
        self.assertTrue(all(not option.startswith("--repo1-path") for option in pg_arguments(remote + "backup:remote")))
        self.assertEqual(pg_arguments(f"repo-ls {ARCHIVE_PATH}")[-3:], ["repo-ls", "--output=json", ARCHIVE_PATH])
        for request in ("expire:remote", "restore:remote", "repo-rm:remote", "--stanza=other backup:remote",
                        "--repo1-path=/unbound backup:remote", "--remote-type=pg backup:remote", "repo-ls:remote"):
            with self.subTest(request=request), self.assertRaises(BackupError):
                pg_arguments(remote + request)
        for request in ("repo-ls backup/kufang", f"repo-ls {ARCHIVE_PATH} --recurse", "repo-ls /etc",
                        "repo-ls archive/kufang/18-1/../../backup"):
            with self.subTest(request=request), self.assertRaises(BackupError):
                pg_arguments(request)

    def test_fixture_keys_are_private_and_s3_requires_tls(self):
        config = {"type": "s3", "repositoryId": JOB, "dbCipherPass": "fixture",
                  "mediaCryptPass": "fixture", "mediaCryptSalt": "fixture",
                  "prefix": "isolated-fixture", "bucket": "fixture-bucket", "endpoint": "s3.invalid:8733",
                  "region": "fixture", "accessKey": "fixture", "secretKey": "fixture"}
        self.assertEqual(repository_id(config), JOB)
        self.assertIn("repo1-storage-verify-tls=y", pg_config(config))
        self.assertIn("endpoint = https://s3.invalid:8733", media_config(config))
        with self.assertRaises(BackupError):
            pg_config(config | {"endpoint": "http://s3.invalid"})
        with tempfile.TemporaryDirectory() as directory:
            file = Path(directory) / "file"
            file.write_text('{"type":"posix"}')
            file.chmod(0o644)
            with self.assertRaises(BackupError):
                private_settings(file)
            file.chmod(0o600)
            self.assertEqual(private_settings(file), {"type": "posix"})


class CheckpointTests(unittest.TestCase):
    def setUp(self):
        directory = self.enterContext(tempfile.TemporaryDirectory())
        self.root = Path(directory)
        (self.root / "media").mkdir()
        source = self.root / "source"
        source.mkdir()
        self.enterContext(patch("media.REPOSITORY", self.root))
        self.enterContext(patch("media.SOURCE", source))
        self.config = self.root / "rclone.conf"
        self.config.write_text("type = local\n")
        self.index_path = self.root / "media" / "verified-objects.sqlite3"
        self.live = {}
        self.remote = {}
        self.replacements = []
        self.readbacks = []
        self.manifests = []
        for payload in (b"synthetic one", b"synthetic two", b"synthetic three"):
            digest = hashlib.sha256(payload).hexdigest()
            (source / digest).write_bytes(payload)
            self.live[digest] = payload

    def publish(self, *, interrupt_download=False, scrub=False, faulty_repair=None):
        repo = MediaRepository(self.config)
        inventory = io.StringIO("".join(f"{digest},{digest},blob,{len(payload)}\n"
                                        for digest, payload in sorted(self.live.items())))

        def list_objects(selection=None):
            selected = selection.read_text().splitlines() if selection else None
            return [(digest, len(payload), "opaque-" + digest, stamp) for digest, (payload, stamp) in self.remote.items()
                    if selected is None or object_key(digest) in selected]

        def download(root, sizes, *, repairable=False):
            if interrupt_download:
                raise BackupError("interrupted repair")
            self.readbacks.extend(sizes)
            readback = root / "readback"
            readback.mkdir()
            for digest in sizes:
                target = readback / object_key(digest)
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(self.remote[digest][0])
            return readback

        def upload(root, entries):
            (root / "verified-source").mkdir()
            for digest, (parts, size) in entries.items():
                with source_file(self.root / "source", parts) as stream:
                    verified(stream, digest, size)
                self.replacements.append(digest)
                payload = b"x" * size if digest == faulty_repair else self.live[digest]
                self.remote[digest] = (payload, str(uuid.uuid4()))

        with patch.object(repo, "list_objects", side_effect=list_objects), \
                patch.object(repo, "upload_objects", side_effect=upload), \
                patch.object(repo, "download_objects", side_effect=download), \
                patch.object(repo, "run", return_value=CompletedProcess([], 0)), \
                patch.object(repo, "upload_manifest", side_effect=lambda *_args: self.manifests.append(True)), \
                (nullcontext() if scrub else patch.object(repo, "scrub_batch", return_value={})), \
                patch.object(repo, "copy_from_repo"):
            return repo.publish({"id": str(uuid.uuid4()), "repositoryId": JOB}, inventory)

    def test_checkpoints_reuse_durable_readback_evidence(self):
        self.assertEqual(self.publish()["copied"], 3)
        self.assertCountEqual(self.readbacks, self.live)
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 0)
        self.assertEqual(self.readbacks, [])
        self.assertEqual(len(self.manifests), 2)

    def test_repairs_missing_truncated_and_changed_same_size_objects(self):
        self.publish()
        missing, truncated, changed = self.live
        del self.remote[missing]
        self.remote[truncated] = (b"x", self.remote[truncated][1])
        self.remote[changed] = (b"x" * len(self.live[changed]), "changed")
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 3)
        self.assertCountEqual(self.readbacks, [missing, truncated, changed, changed])
        self.assertEqual({digest: data for digest, (data, _stamp) in self.remote.items()}, self.live)

    def test_interrupted_seed_keeps_completed_batches_but_never_trusts_unread_objects(self):
        completed, interrupted, last = sorted(self.live)
        verify = MediaRepository.verify_batch

        def stop_before(digest):
            def stop(repo, index, batch):
                if digest in batch:
                    raise BackupError("between batches")
                return verify(repo, index, batch)
            return stop

        with patch("media.BATCH_FILES", 1), patch.object(MediaRepository, "verify_batch", stop_before(interrupted)):
            with self.assertRaisesRegex(BackupError, "between batches"):
                self.publish()
        self.assertEqual(self.readbacks, [completed])
        self.assertEqual(self.replacements, [completed])

        def interrupt(repo, index, batch):
            if interrupted not in batch:
                return verify(repo, index, batch)
            # This leaves bytes at the final key but interrupts before readback.
            with patch.object(repo, "download_objects", side_effect=BackupError("interrupted")):
                return verify(repo, index, batch)

        self.readbacks.clear()
        with patch("media.BATCH_FILES", 1), patch.object(MediaRepository, "verify_batch", interrupt):
            with self.assertRaisesRegex(BackupError, "interrupted"):
                self.publish()
        self.assertEqual(self.readbacks, [])
        self.assertEqual(self.manifests, [])
        self.assertEqual(self.replacements, [completed, interrupted])

        with patch("media.BATCH_FILES", 1), patch.object(MediaRepository, "verify_batch", stop_before(last)):
            with self.assertRaisesRegex(BackupError, "between batches"):
                self.publish()
        self.assertEqual(self.readbacks, [interrupted])
        self.assertEqual(self.manifests, [])
        self.assertEqual(self.replacements, [completed, interrupted])
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 1)
        self.assertEqual(self.readbacks, [last])
        self.assertEqual(len(self.manifests), 1)

    def test_interrupted_repair_invalidates_the_previous_proof_even_if_identity_matches_again(self):
        self.publish()
        digest = next(iter(self.live))
        original_stamp = self.remote[digest][1]
        self.remote[digest] = (b"x", original_stamp)
        with self.assertRaisesRegex(BackupError, "interrupted repair"):
            self.publish(interrupt_download=True)

        # Model an object at the previous size and timestamp after the failure.
        self.remote[digest] = (b"x" * len(self.live[digest]), original_stamp)
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 1)
        self.assertEqual(self.readbacks, [digest, digest])

    def test_s3_never_reuses_a_proof_for_the_same_timestamp_and_size(self):
        self.config.write_text("type = s3\n")
        self.publish()
        digest = next(iter(self.live))
        data, stamp = self.remote[digest]
        self.remote[digest] = (b"x" * len(data), stamp)
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 1)
        self.assertCountEqual(self.readbacks, [*self.live, digest])
        self.assertEqual(self.remote[digest][0], data)

    def test_quarantines_a_corrupt_index_and_rebuilds_from_readback(self):
        self.publish()
        damaged = b"not a database" * 64
        self.index_path.write_bytes(damaged)
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 0)
        self.assertCountEqual(self.readbacks, self.live)
        self.assertEqual([file.read_bytes() for file in self.index_path.parent.glob("*.corrupt-*")], [damaged])
        self.readbacks.clear()
        self.publish()
        self.assertEqual(self.readbacks, [])

    def test_integrity_check_rebuilds_when_only_the_verified_primary_key_index_is_corrupt(self):
        self.publish()
        digest = min(self.live)
        with closing(sqlite3.connect(self.index_path)) as index:
            page_size, = index.execute("PRAGMA page_size").fetchone()
            root_page, = index.execute("""
                SELECT rootpage FROM sqlite_schema WHERE type = 'index' AND tbl_name = 'verified'
                """).fetchone()
        # Change the key bytes on the autoindex page without touching table rows.
        with self.index_path.open("r+b") as file:
            start = (root_page - 1) * page_size
            file.seek(start)
            key = f"opaque-{digest}".encode()
            offset = file.read(page_size).index(key) + len(key) - 1
            file.seek(start + offset)
            file.write(b"z")
        damaged = self.index_path.read_bytes()
        with closing(sqlite3.connect(self.index_path)) as index:
            self.assertEqual(index.execute("PRAGMA quick_check(1)").fetchone(), ("ok",))
            self.assertIn("sqlite_autoindex_verified_1", index.execute("PRAGMA integrity_check(1)").fetchone()[0])
        # Pruning this object would otherwise try to remove the corrupt key.
        del self.remote[digest]
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 1)
        self.assertCountEqual(self.readbacks, self.live)
        self.assertEqual([file.read_bytes() for file in self.index_path.parent.glob("*.corrupt-*")], [damaged])

    def test_corruption_during_publication_quarantines_the_index_and_sidecars_before_retry(self):
        self.publish()
        suffixes = ("-journal", "-wal", "-shm")
        rename = Path.rename

        def quarantine(source, target):
            lock = os.open(self.root / "media", os.O_RDONLY | os.O_DIRECTORY)
            try:
                with self.assertRaises(BlockingIOError):
                    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            finally:
                os.close(lock)
            return rename(source, target)

        for code in (sqlite3.SQLITE_CORRUPT_INDEX, sqlite3.SQLITE_NOTADB):
            with self.subTest(code=code):
                error = sqlite3.DatabaseError("index became corrupt during publication")
                error.sqlite_errorcode = code

                def fail(_index):
                    for suffix in suffixes:
                        self.index_path.with_name(self.index_path.name + suffix).write_text(suffix)
                    raise error

                old = set(self.index_path.parent.glob("*.corrupt-*"))
                with patch.object(MediaRepository, "verify_required", side_effect=fail), \
                        patch.object(Path, "rename", quarantine), \
                        self.assertRaisesRegex(sqlite3.DatabaseError, "index became corrupt"):
                    self.publish()
                self.assertFalse(self.index_path.exists())
                quarantined = set(self.index_path.parent.glob("*.corrupt-*")) - old
                database, = [file for file in quarantined if not file.name.endswith(suffixes)]
                for suffix in suffixes:
                    self.assertFalse(self.index_path.with_name(self.index_path.name + suffix).exists())
                    self.assertEqual(database.with_name(database.name + suffix).read_text(), suffix)
                self.readbacks.clear()
                self.assertEqual(self.publish()["copied"], 0)
                self.assertCountEqual(self.readbacks, self.live)

    def test_index_io_failure_does_not_quarantine_the_database(self):
        self.publish()
        before = self.index_path.read_bytes()
        for code in (sqlite3.SQLITE_IOERR, sqlite3.SQLITE_PERM):
            with self.subTest(code=code):
                error = sqlite3.OperationalError("synthetic index failure")
                error.sqlite_errorcode = code
                index = Mock()
                index.execute.side_effect = error
                with patch("media.sqlite3.connect", return_value=index) as connect:
                    with self.assertRaisesRegex(sqlite3.OperationalError, "synthetic index failure"):
                        self.publish()
                    connect.assert_called_once_with(self.index_path)
                with patch.object(MediaRepository, "verify_required", side_effect=error), \
                        self.assertRaisesRegex(sqlite3.OperationalError, "synthetic index failure"):
                    self.publish()
                self.assertEqual(self.index_path.read_bytes(), before)
                self.assertEqual(list(self.index_path.parent.glob("*.corrupt-*")), [])

    def test_checkpoint_scrub_is_byte_bounded_and_rotates_oldest_first(self):
        self.publish()
        with closing(sqlite3.connect(self.index_path)) as index, index:
            index.execute("ALTER TABLE verified DROP COLUMN checked_at")
        order = sorted(self.live)
        with patch("media.SCRUB_BYTES", 14):
            for digest in (*order, order[0]):
                self.readbacks.clear()
                proof = self.publish(scrub=True)
                self.assertEqual(proof["scrubbed"], 1)
                self.assertEqual(proof["scrubbedBytes"], len(self.live[digest]))
                self.assertEqual(self.readbacks, [digest])
                self.assertEqual(proof["copied"], 0)

    def test_checkpoint_scrub_limits_object_count_below_the_byte_budget(self):
        self.publish()
        self.readbacks.clear()
        with patch("media.BATCH_FILES", 2):
            proof = self.publish(scrub=True)
        self.assertEqual(proof["scrubbed"], 2)
        self.assertEqual(len(self.readbacks), 2)
        self.assertEqual(proof["copied"], 0)

    def test_scrub_repairs_corruption_under_the_same_stamp(self):
        self.publish()
        digest = min(self.live)
        data, stamp = self.remote[digest]
        self.remote[digest] = (b"x" * len(data), stamp)
        self.readbacks.clear()
        with patch("media.SCRUB_BYTES", 1):
            self.assertEqual(self.publish(scrub=True)["copied"], 1)
        self.assertEqual(self.readbacks, [digest, digest])
        self.assertEqual(self.remote[digest][0], data)

    def test_checkpoint_rejects_a_repair_with_the_expected_size_but_wrong_readback_digest(self):
        self.publish()
        digest = next(iter(self.live))
        data, _stamp = self.remote[digest]
        self.remote[digest] = (b"?" * len(data), "changed")
        self.readbacks.clear()
        with self.assertRaisesRegex(BackupError, "checksum mismatch"):
            self.publish(faulty_repair=digest)
        self.assertEqual(self.readbacks, [digest, digest])
        self.assertEqual(len(self.manifests), 1)
        with closing(sqlite3.connect(self.index_path)) as index:
            self.assertIsNone(index.execute("SELECT 1 FROM verified WHERE encrypted = ?",
                                            (f"opaque-{digest}",)).fetchone())

    def test_scrub_refuses_the_checkpoint_and_invalidates_proof_if_live_bytes_are_corrupt(self):
        self.publish()
        digest = min(self.live)
        data, stamp = self.remote[digest]
        damaged = b"x" * len(data)
        self.remote[digest] = (damaged, stamp)
        live = self.root / "source" / digest
        live.write_bytes(damaged)
        with patch("media.SCRUB_BYTES", 1), self.assertRaisesRegex(BackupError, "checksum mismatch"):
            self.publish(scrub=True)
        self.assertEqual(len(self.manifests), 1)
        live.write_bytes(data)
        self.readbacks.clear()
        self.assertEqual(self.publish()["copied"], 1)
        self.assertEqual(self.readbacks, [digest, digest])

    def posix_object_paths(self, pending, digest):
        attempt = uuid.UUID(pending.removeprefix("media:pending/"))
        root = self.root / "media"
        final = Path("o" * 26, digest[:2].zfill(26), digest.zfill(128))
        return root / ("p" * 26) / attempt.hex.zfill(77) / final, root / final

    def posix_rclone(self, _config, action, *args, **_kwargs):
        if action == "copy":
            pending = args[1].removesuffix("/objects")
            for source in Path(args[0]).glob("*/*"):
                staged, _final = self.posix_object_paths(pending, source.name)
                staged.parent.mkdir(parents=True, exist_ok=True)
                staged.write_bytes(b"encrypted:" + source.read_bytes())
        elif action == "backend":
            self.assertEqual(args[:3], ("encode", "media:", "--json"))
            encrypted = []
            for path in args[3:]:
                pending, _objects, _prefix, digest = path.rsplit("/", 3)
                staged, _final = self.posix_object_paths("media:" + pending, digest)
                encrypted.append(staged.relative_to(self.root / "media").as_posix())
            return CompletedProcess([], 0, stdout=json.dumps(encrypted).encode())
        else:
            self.assertIn(action, ("purge", "rcat", "moveto"))
        return CompletedProcess([], 0)

    def test_posix_object_stays_readable_when_publication_stops_at_rename(self):
        repo = MediaRepository(self.config)
        repo.pending = f"media:pending/{JOB}"
        digest, data = next(iter(self.live.items()))
        staged, target = self.posix_object_paths(repo.pending, digest)
        target.parent.mkdir(parents=True)
        target.write_bytes(b"previous ciphertext")
        with patch("media.rclone", side_effect=self.posix_rclone), patch("media.sync_repository"), \
                patch("media.os.rename", side_effect=InterruptedError("before rename")), \
                self.assertRaisesRegex(InterruptedError, "before rename"):
            repo.upload_objects(self.root, {digest: ([digest], len(data))})
        self.assertEqual(target.read_bytes(), b"previous ciphertext")
        self.assertEqual(staged.read_bytes(), b"encrypted:" + data)

    def test_posix_publish_atomically_replaces_an_existing_object(self):
        repo = MediaRepository(self.config)
        repo.pending = f"media:pending/{JOB}"
        digest, data = next(iter(self.live.items()))
        staged, target = self.posix_object_paths(repo.pending, digest)
        target.parent.mkdir(parents=True)
        target.write_bytes(b"previous ciphertext")
        rename = os.rename

        def replace(*args, **kwargs):
            self.assertEqual(target.read_bytes(), b"previous ciphertext")
            self.assertEqual(staged.read_bytes(), b"encrypted:" + data)
            rename(*args, **kwargs)

        with target.open("rb") as original, patch("media.rclone", side_effect=self.posix_rclone), \
                patch("media.sync_repository"), patch("media.os.rename", side_effect=replace) as replacement:
            repo.upload_objects(self.root, {digest: ([digest], len(data))})
            self.assertEqual(original.read(), b"previous ciphertext")
        replacement.assert_called_once()
        self.assertEqual(target.read_bytes(), b"encrypted:" + data)
        self.assertFalse(staged.exists())

    def test_posix_rejects_missing_and_nonregular_staged_objects_before_publication(self):
        digest, data = next(iter(self.live.items()))
        for symlink in (False, True):
            with self.subTest(symlink=symlink), tempfile.TemporaryDirectory(dir=self.root) as directory:
                repo = MediaRepository(self.config)
                repo.pending = f"media:pending/{uuid.uuid4()}"
                staged, target = self.posix_object_paths(repo.pending, digest)
                if symlink:
                    staged.parent.mkdir(parents=True)
                    staged.symlink_to(self.root / "source" / digest)

                def rclone(config, action, *args, **kwargs):
                    if action == "copy":
                        return CompletedProcess([], 0)
                    return self.posix_rclone(config, action, *args, **kwargs)

                with patch("media.rclone", side_effect=rclone), patch("media.sync_repository"), \
                        self.assertRaisesRegex(BackupError, "missing or not a regular file"):
                    repo.upload_objects(Path(directory), {digest: ([digest], len(data))})
                self.assertFalse(target.exists())

    def test_posix_staging_is_attempt_specific_and_only_purged_under_lock(self):
        repo = MediaRepository(self.config)
        calls = []

        def rclone(config, action, *args, **kwargs):
            with self.assertRaises(BlockingIOError):
                lock = os.open(self.root / "media", os.O_RDONLY | os.O_DIRECTORY)
                try:
                    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                finally:
                    os.close(lock)
            calls.append((action, *args))
            return self.posix_rclone(config, action, *args, **kwargs)

        def transfer(*_args):
            with tempfile.TemporaryDirectory() as directory:
                digest, data = next(iter(self.live.items()))
                repo.upload_objects(Path(directory), {digest: ([digest], len(data))})
                repo.upload_manifest(io.BytesIO(b"manifest"), manifest_key(JOB), 8)

        attempts = []
        with patch("media.rclone", side_effect=rclone), patch("media.sync_repository"), \
                patch.object(repo, "publish_locked", side_effect=transfer):
            for _ in range(2):
                calls.clear()
                repo.publish({}, io.StringIO())
                self.assertEqual([call[0] for call in calls], ["purge", "copy", "backend", "rcat", "moveto"])
                self.assertEqual(calls[0][1], "media:pending")
                pending = calls[1][2].removesuffix("/objects")
                uuid.UUID(pending.removeprefix("media:pending/"))
                digest = next(iter(self.live))
                self.assertEqual(calls[2][4:], (pending.removeprefix("media:") + "/" + object_key(digest),))
                self.assertEqual(calls[3][1], pending + "/manifest")
                self.assertEqual(calls[4][1], pending + "/manifest")
                attempts.append(pending)
        self.assertNotEqual(*attempts)


if __name__ == "__main__":
    unittest.main()
