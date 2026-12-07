from datetime import datetime, timezone
import hashlib
import io
import tempfile
import unittest
from pathlib import Path
from subprocess import CompletedProcess
from unittest.mock import patch

from backup import scheduled_backup, wal_range
from media import MediaRepository, manifest_key, safe_entry, source_file, verified
from repository import pg_arguments
from settings import BackupError, media_config, pg_config, private_settings, repository_id

SHA = "a" * 64
JOB = "d4ca112b-e4e2-4c17-bfb7-091cbc79eace"
GENERATION = "5d175d1d-30f8-4afa-95cd-f60ab8f5643e"
MB = 1024 * 1024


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

                def rclone(_config, action, *args, stdin=None):
                    if action == "lsjson":
                        if args[-1] in stored:
                            return CompletedProcess([], 0, stdout=b'{"Name": "manifest", "IsDir": false}')
                        return CompletedProcess([], missing[0], stdout=missing[1])
                    self.assertEqual(action, "rcat")
                    stored[args[0]] = stdin.read()
                    return CompletedProcess([], 0)

                with patch("media.REPOSITORY", root), patch("media.rclone", side_effect=rclone), \
                        patch.object(repository, "copy_from_repo"):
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
                        patch("media.rclone", return_value=CompletedProcess([], *failure)) as lookup:
                    with self.assertRaisesRegex(BackupError, "could not check repository object"):
                        repository.publish({"id": JOB, "repositoryId": JOB}, io.StringIO())
                    lookup.assert_called_once_with(config, "lsjson", "--stat", "media:" + manifest_key(JOB))

    def test_live_copy_treats_a_missing_object_stat_as_absent(self):
        payload = b"synthetic media"
        digest = hashlib.sha256(payload).hexdigest()
        for missing in self.MISSING:
            with self.subTest(missing=missing), tempfile.TemporaryDirectory() as directory:
                config = Path(directory) / "rclone.conf"
                config.write_text("type = s3\n")
                repository = MediaRepository(config)
                with patch("media.safe_entry", return_value=[digest]), \
                        patch("media.rclone", return_value=CompletedProcess([], missing[0], stdout=missing[1])), \
                        patch("media.source_file", return_value=io.BytesIO(payload)), \
                        patch.object(repository, "upload") as upload, patch.object(repository, "copy_from_repo") as readback:
                    self.assertTrue(repository.copy_from_live(digest, digest, "blob", len(payload)))
                    upload.assert_called_once()
                    readback.assert_called_once()

    def test_repository_broker_admits_only_expected_writer_commands(self):
        remote = ("pgbackrest --config=/run/kufang-backup/pgbackrest.conf --remote-type=repo --repo=1 "
                  "--stanza=kufang --repo1-path=/var/lib/kufang-backup-repository/db ")
        self.assertEqual(pg_arguments(remote + "backup:remote")[-1], "backup:remote")
        self.assertTrue(all(not option.startswith("--repo1-path") for option in pg_arguments(remote + "backup:remote")))
        for request in ("expire:remote", "restore:remote", "repo-rm:remote", "--stanza=other backup:remote",
                        "--repo1-path=/unbound backup:remote", "--remote-type=pg backup:remote"):
            with self.subTest(request=request), self.assertRaises(BackupError):
                pg_arguments(remote + request)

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


if __name__ == "__main__":
    unittest.main()
