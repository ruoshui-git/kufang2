"""Restore a pinned physical recovery point into empty, isolated volumes."""

import argparse
import csv
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timezone
from pathlib import Path

from backup import STATUS, archive_id_for, archive_inventory, base_for, physical_status, wal_range
from media import (BATCH_BYTES, BATCH_FILES, MAX_HEADER, MAX_INVENTORY, MAX_ROWS, MediaRepository, canonical,
                   directory_fd, manifest_key, object_key, safe_entry, source_file, verified)
from settings import LABEL, BackupError, media_config, pg_config, private_settings, repository_id

PGDATA = Path("/var/lib/postgresql/18/docker")
MEDIA = Path("/var/lib/kufang/private")
PRIVATE = Path("/run/kufang-recovery")
PHYSICAL = {"user": 999, "group": 999, "extra_groups": [61001]}
READ_PG = PRIVATE / "pgbackrest.conf"
READ_MEDIA = PRIVATE / "rclone.conf"


def run(argv, timeout=120, **kwargs):
    result = subprocess.run(argv, check=False, stdout=subprocess.PIPE,
                            stderr=subprocess.PIPE, timeout=timeout, **kwargs)
    if result.returncode:
        raise BackupError(f"{Path(argv[0]).name} refused recovery operation")
    return result.stdout.decode().strip()


def pg(action, *args, timeout=120):
    options = ["pgbackrest", f"--config={READ_PG}", "--stanza=kufang"]
    if action == "repo-ls":
        options.append("--output=json")
    elif action == "restore":
        options.extend([f"--pg1-path={PGDATA}", f"--lock-path={PRIVATE / 'pg'}"])
    return run([*options, action, *args], timeout=timeout, **PHYSICAL)


def protection(path, content, uid, mode=0o400):
    path.write_text(content)
    path.chmod(mode)
    os.chown(path, uid, uid)


def prepare(config):
    if list(PGDATA.parent.parent.iterdir()) or list(MEDIA.iterdir()) or list(STATUS.parent.iterdir()):
        raise BackupError("recovery requires empty DB, media, and status volumes")
    PGDATA.mkdir(parents=True, mode=0o700)
    for directory in (PGDATA.parent, PGDATA):
        os.chown(directory, 999, 999)
    os.chown(MEDIA, 33, 33)
    MEDIA.chmod(0o700)
    os.chown(STATUS.parent, 999, 33)
    STATUS.parent.chmod(0o2750)
    marker = STATUS.parent / "restore.pending"
    protection(marker, "Isolated recovery. Requires operator verification.\n", 999, 0o644)
    PRIVATE.mkdir(mode=0o711)
    os.chown(PRIVATE, 0, 0)
    for subdir in ("pg", "media"):
        path = PRIVATE / subdir
        path.mkdir(mode=0o700)
        user = 999 if subdir == "pg" else 33
        os.chown(path, user, user)
    protection(READ_PG, pg_config(config), 999)
    protection(READ_MEDIA, media_config(config), 33)
    protection(PRIVATE / "pg_hba.conf", "local kufang kufang_physical peer map=kufang_physical\nlocal all all reject\n", 999)
    protection(PRIVATE / "pg_ident.conf", "kufang_physical postgres kufang_physical\n", 999)


def read_manifest(config, pin, scratch):
    size = int(pin["manifestBytes"])
    if size <= 0 or size > MAX_INVENTORY + MAX_HEADER:
        raise BackupError("manifest length outside restore limits")
    path = scratch / "manifest"
    # The restore operator owns the scratch container. The raw POSIX
    # repository is mounted read-only, and S3 uses only the reader file.
    with path.open("wb") as output:
        MediaRepository(READ_MEDIA).copy_from_repo(manifest_key(pin["id"]), pin["manifestSha256"], size, output)
    with path.open("rb") as manifest:
        first = manifest.readline(MAX_HEADER)
        if not first.endswith(b"\n"):
            raise BackupError("invalid manifest header")
        meta = json.loads(first)
        if (meta["version"] != 1 or meta["repositoryId"] != repository_id(config)
                or meta["repositoryId"] != pin["repositoryId"]
                or meta["id"] != pin["id"] or meta["baseLabel"] != pin["baseLabel"]
                or meta["cutoffAt"] != pin["cutoffAt"] or not LABEL.fullmatch(meta["baseLabel"])
                or meta["marker"] != f"kufang-{pin['id']}" or not isinstance(meta["entries"], int)
                or not 0 <= meta["entries"] <= MAX_ROWS or not re.fullmatch(r"[0-9A-F]+/[0-9A-F]+", meta["lsn"])):
            raise BackupError("manifest does not match the pinned checkpoint")
        checksum = hashlib.sha256()
        entries = 0
        previous = ""
        while line := manifest.readline(512):
            entry = json.loads(line)
            safe_entry(entry["path"], entry["sha256"], entry["class"], entry["bytes"])
            if entry["path"] <= previous or not line.endswith(b"\n") or entries >= MAX_ROWS:
                raise BackupError("corrupt or unordered manifest inventory")
            previous = entry["path"]
            checksum.update(line)
            entries += 1
        if entries != meta["entries"] or checksum.hexdigest() != meta["inventorySha256"]:
            raise BackupError("manifest inventory proof failed")
    return meta, path


def psql(sql, output=subprocess.PIPE):
    result = subprocess.run(
        ["psql", "-XwqAt", "-v", "ON_ERROR_STOP=1", "-h", str(PRIVATE / "pg"), "-U", "kufang_physical", "-d", "kufang"],
        input=sql, stdout=output, stderr=subprocess.PIPE, check=False, timeout=30, **PHYSICAL,
    )
    if result.returncode != 0:
        raise BackupError("restored database probe failed")
    if isinstance(result.stdout, bytes):
        return result.stdout.decode().strip()
    return None


def start_database():
    log = PRIVATE / "pg/startup.log"
    return subprocess.Popen(
        ["postgres", "-D", str(PGDATA), "-c", "listen_addresses=", "-c", f"unix_socket_directories={PRIVATE / 'pg'}",
         "-c", f"hba_file={PRIVATE / 'pg_hba.conf'}", "-c", f"ident_file={PRIVATE / 'pg_ident.conf'}",
         "-c", "archive_mode=off", "-c", "hot_standby=on", "-c", "shared_buffers=64MB"],
        stdout=log.open("wb"), stderr=subprocess.STDOUT, **PHYSICAL,
    )


def paused(process, meta, named):
    deadline = time.monotonic() + 120
    while time.monotonic() < deadline:
        if process.poll() is not None:
            startup = PRIVATE / "pg/startup.log"
            with startup.open("rb") as diagnostic:
                diagnostic.seek(max(0, startup.stat().st_size - 2000))
                tail = diagnostic.read().decode(errors="replace")
            for line in tail.splitlines():
                if "FATAL:" in line and ("recovery" in line or "WAL" in line):
                    print(line, file=sys.stderr)
            raise BackupError("PostgreSQL stopped before the requested recovery target")
        try:
            state = psql(b"SELECT pg_is_in_recovery(), pg_get_wal_replay_pause_state(), pg_last_wal_replay_lsn();")
        except BackupError:
            time.sleep(0.2)
            continue
        recovering, pause, lsn = state.split("|")
        if recovering == "t" and pause == "paused":
            if psql(b"SELECT (pg_control_system()).system_identifier;") != meta["systemIdentifier"]:
                raise BackupError("recovery system identifier differs from the manifest")
            if named and lsn != meta["lsn"]:
                raise BackupError("PostgreSQL paused at the wrong restore marker")
            if not named and psql(f"SELECT '{lsn}'::pg_lsn >= '{meta['lsn']}'::pg_lsn;".encode()) != "t":
                raise BackupError("PostgreSQL did not reach the checkpoint LSN")
            return lsn
        time.sleep(0.2)
    raise BackupError("PostgreSQL did not confirm the requested recovery target")


def restore_batch(repo, batch):
    with tempfile.TemporaryDirectory(prefix="restore-batch-") as directory:
        readback = repo.download_objects(Path(directory), {digest: size for _parts, digest, size in batch})
        for parts, digest, size in batch:
            parent = directory_fd(MEDIA, parts[:-1], create=True)
            try:
                fd = os.open(parts[-1], os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=parent)
                with os.fdopen(fd, "wb") as target, source_file(readback, object_key(digest).split("/")) as source:
                    verified(source, digest, size, target)
                    target.flush()
                    os.fsync(target.fileno())
                os.fsync(parent)
            finally:
                os.close(parent)


def restore_media(inventory_path, manifest_path):
    # Run media creation as the application filesystem identity. The
    # dedicated volume is fresh and the repository mount is read-only.
    with inventory_path.open() as inventory, manifest_path.open("rb") as manifest:
        repo = MediaRepository(READ_MEDIA)
        manifest.readline(MAX_HEADER)
        entries = iter(manifest)
        stored = None
        restored = 0
        batch = []
        batch_bytes = 0
        for path, digest, kind, size_text in csv.reader(inventory, strict=True):
            size = int(size_text)
            parts = safe_entry(path, digest, kind, size)
            while stored is None or stored["path"] < path:
                try:
                    stored = json.loads(next(entries))
                except StopIteration as exc:
                    raise BackupError("required media is missing from the pinned manifest") from exc
            if (stored["path"], stored["sha256"], stored["class"], stored["bytes"]) != (path, digest, kind, size):
                raise BackupError("required media differs from the pinned manifest")
            if batch_bytes + size > BATCH_BYTES or len(batch) >= BATCH_FILES:
                restore_batch(repo, batch)
                restored += len(batch)
                batch.clear()
                batch_bytes = 0
            batch.append((parts, digest, size))
            batch_bytes += size
        if batch:
            restore_batch(repo, batch)
            restored += len(batch)
        return restored


def media_process(inventory_path, manifest_path, result):
    for path in (inventory_path, manifest_path):
        os.chown(path, 33, 33)
        path.chmod(0o400)
    manifest_path.parent.chmod(0o711)
    with result.open("wb") as output:
        worker = subprocess.run([sys.executable, __file__, "media", str(inventory_path), str(manifest_path)],
                                stdout=output, stderr=subprocess.DEVNULL, check=False, timeout=600, user=33, group=33)
    if worker.returncode:
        raise BackupError("required media restore or digest verification failed")
    return int(result.read_text().strip())


def main():
    if len(sys.argv) == 4 and sys.argv[1] == "media" and os.geteuid() == 33:
        print(restore_media(Path(sys.argv[2]), Path(sys.argv[3])))
        return
    parser = argparse.ArgumentParser()
    parser.add_argument("--pin", required=True, type=Path)
    parser.add_argument("--target-time")
    parser.add_argument("--synthetic-promote", action="store_true")
    args = parser.parse_args()
    pin = json.loads(args.pin.read_bytes())
    started = time.monotonic()
    proof = {"state": "failed", "checkpoint": pin.get("id"), "hold": pin.get("hold"), "phase": "initialize"}
    try:
        config = private_settings("/run/secrets/kufang-backup-reader.json")
        prepare(config)
        with tempfile.TemporaryDirectory(prefix="kufang-restore-") as directory:
            scratch = Path(directory)
            scratch.chmod(0o711)
            proof["phase"] = "manifest"
            meta, manifest = read_manifest(config, pin, scratch)
            if args.target_time is not None and args.target_time != meta["cutoffAt"]:
                raise BackupError("requested UTC target lacks an individually verified checkpoint")
            proof["phase"] = "archive"
            wal = meta["wal"]
            segments = list(wal_range(wal["start"], wal["end"], wal["segmentBytes"]))
            if int(wal["start"][:8], 16) != meta["timeline"]:
                raise BackupError("manifest timeline differs from its archive range")
            if wal["segments"] != len(segments):
                raise BackupError("manifest WAL segment count differs from its archive range")
            stanza = physical_status(pg)
            base = base_for(stanza, meta["systemIdentifier"], wal["end"], label=meta["baseLabel"])
            if base["archive"]["start"] != wal["start"]:
                raise BackupError("manifest archive start differs from the pinned physical backup")
            archive_sha = archive_inventory(segments, archive_id_for(stanza, base), pg, time.monotonic())
            if "archiveSha256" in wal and wal["archiveSha256"] != archive_sha:
                raise BackupError("pinned WAL archive metadata has changed")
            proof["phase"] = "database"
            target_type = "name" if args.target_time is None else "time"
            target = meta["marker"]
            if args.target_time is not None:
                # The public proof uses RFC 3339 UTC. PostgreSQL 18's recovery
                # GUC parser expects a SQL-style timestamp with a fixed offset.
                target = datetime.fromisoformat(args.target_time).astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:%S.%f+00")
            pg("restore", f"--set={meta['baseLabel']}", f"--type={target_type}", f"--target={target}",
               f"--target-timeline={meta['timeline']}", "--target-action=pause", "--archive-mode=off")
            # PostgreSQL checks the required WAL records while replaying from the
            # pinned base to the exact target. Missing WAL prevents that pause.
            proof["phase"] = "archive"
            replay_started = time.monotonic()
            process = start_database()
            try:
                proof["replayLsn"] = paused(process, meta, named=args.target_time is None)
                proof["replaySeconds"] = round(time.monotonic() - replay_started, 3)
                inventory = scratch / "inventory"
                proof["phase"] = "media"
                with inventory.open("wb") as rows:
                    psql(
                        f"""COPY (
                            SELECT * FROM kufang.m6_control_inventory('{meta["cutoffAt"]}'::timestamptz)
                            ORDER BY path COLLATE "C", digest, kind, bytes
                        ) TO STDOUT (FORMAT csv);""".encode(), rows,
                    )
                proof["files"] = media_process(inventory, manifest, scratch / "media-count")
                if args.synthetic_promote:
                    if psql(b"SELECT to_regnamespace('kufang_disposable') IS NOT NULL;") != "t":
                        raise BackupError("promotion is limited to synthetic drill databases")
                    run(["pg_ctl", "-D", str(PGDATA), "-w", "-t", "30", "promote"], timeout=40, **PHYSICAL)
                    if psql(b"SELECT pg_is_in_recovery();") != "f":
                        raise BackupError("isolated synthetic promotion did not finish")
                    proof["syntheticPromoted"] = True
            finally:
                if process.poll() is None:
                    run(["pg_ctl", "-D", str(PGDATA), "-w", "-t", "25", "-m", "fast", "stop"],
                        timeout=30, **PHYSICAL)
                    process.wait(timeout=5)
            proof.update({"state": "verified", "phase": "isolated", "build": meta["build"],
                          "cutoffAt": meta["cutoffAt"], "timeline": meta["timeline"]})
    except (BackupError, OSError, subprocess.SubprocessError, ValueError, TypeError, KeyError) as exc:
        print(f"restore {proof['phase']}: {exc}", file=sys.stderr)
    proof["seconds"] = round(time.monotonic() - started, 3)
    print(canonical(proof).decode(), end="")
    if proof["state"] != "verified":
        raise SystemExit(1)


if __name__ == "__main__":
    main()
