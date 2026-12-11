"""Coordinate physical backup and conservative PostgreSQL/media checkpoints."""

import argparse
import csv
import fcntl
import hashlib
import heapq
import itertools
import json
import os
import re
import socket
import subprocess
import sys
import tempfile
import time
import uuid
from datetime import datetime, timezone
from pathlib import Path

from media import canonical
from settings import DIGEST, LABEL, UUID, BackupError, repository_id

STATUS = Path("/var/lib/kufang-backup-status/status.json")
WAL_PROOF = STATUS.with_name("wal-proof.json")
STATE = Path("/run/kufang-backup-db")
CONTROL = Path("/run/kufang-backup-control")
PG = "/opt/kufang-backup/pgbackup"
PSQL = ["psql", "-XwqAt", "-v", "ON_ERROR_STOP=1", "-U", "kufang_physical", "-d", "kufang"]
LOCK = "SELECT pg_advisory_xact_lock(hashtextextended('recovery:admission', 0));"
STATUS_FIELDS = (
    "lastFullAt", "lastDifferentialAt", "lastSuccessfulBackupAt", "walVerifiedAt", "mediaVerifiedAt",
    "combinedAt", "oldestRecoverableAt", "lastDrillAt",
)
UTC_SQL = "to_char(clock_timestamp() AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')"
TS_FORMAT = "YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\""
WAL_NAME = re.compile(r"[0-9A-F]{24}\Z")
# PostgreSQL 18 SizeOfXLogLongPHD (access/xlog_internal.h).
WAL_LONG_PAGE_HEADER_BYTES = 40
WAL_OBJECT = re.compile(r"([0-9A-F]{24})-[0-9a-f]{40}(?:\.(?:bz2|gz|lz4|zst))?\Z")
WAL_DEADLINE = 240
WAL_MAX_SEGMENTS = 4096
# Advisory archiver stats samples: per-query cap and the final part of the WAL
# deadline in which no sample starts.
WAL_STATS_TIMEOUT = 5
WAL_STATS_RESERVE = 10


class WalDeadline(BackupError):
    pass


def now():
    return datetime.now(timezone.utc).isoformat(timespec="microseconds").replace("+00:00", "Z")


def run(argv, *, sql=None, output=subprocess.PIPE, timeout=300, wal_diagnostic=None):
    result = subprocess.run(argv, input=sql, stdout=output, stderr=subprocess.PIPE, text=True, timeout=timeout)
    if result.returncode:
        # Logs are private and SQL input, credentials, and row-level media paths
        # are excluded. pgBackRest redacts its own configured secrets.
        subject = Path(argv[0]).name
        if wal_diagnostic is not None:
            action, segment = wal_diagnostic
            print(f"{subject}: {action} exited {result.returncode} for WAL segment {segment}", file=sys.stderr)
        elif subject in ("psql", "pgbackup"):
            diagnostic = (result.stderr or result.stdout or "").splitlines()
            if diagnostic:
                print(f"{subject}: {diagnostic[0]}", file=sys.stderr)
            else:
                action = argv[1] if subject == "pgbackup" else "query"
                print(f"{subject}: {action} exited {result.returncode}", file=sys.stderr)
        raise BackupError(f"{subject} failed")
    return result.stdout.strip() if isinstance(result.stdout, str) else None


def db(sql, output=subprocess.PIPE, *, timeout=35, wal_diagnostic=None, **variables):
    options = [part for key, value in variables.items() for part in ("-v", f"{key}={value}")]
    return run(PSQL + options, sql=sql, output=output, timeout=min(35, timeout), wal_diagnostic=wal_diagnostic)


def pg(action, *args, timeout=None):
    if timeout is None:
        timeout = 900 if action == "backup" else 120
    if action == "repo-ls":
        return run([str(Path(PG).with_name("repo-transport")), "kufang-repository@kufang-repository",
                    f"repo-ls {args[0]}"], timeout=timeout)
    wal_diagnostic = (action, args[0]) if action == "archive-get" else None
    return run([PG, action, *args], timeout=timeout, wal_diagnostic=wal_diagnostic)


def read_status():
    status = dict.fromkeys(STATUS_FIELDS)
    status["state"] = "unknown"
    try:
        stored = json.loads(STATUS.read_bytes())
        if set(stored) == set(status) and stored["state"] in ("verified", "failed", "unknown"):
            status.update(stored)
    except (OSError, ValueError, TypeError):
        pass
    return status


def atomic_status(status):
    atomic_json(STATUS, status, 0o640)


def atomic_json(target, data, mode):
    fd, path = tempfile.mkstemp(prefix=f".{target.stem}-", dir=target.parent)
    try:
        os.fchmod(fd, mode)
        with os.fdopen(fd, "wb") as output:
            output.write(canonical(data))
            output.flush()
            os.fsync(output.fileno())
        os.replace(path, target)
        directory = os.open(target.parent, os.O_DIRECTORY | os.O_RDONLY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    finally:
        Path(path).unlink(missing_ok=True)


def physical_status(command=pg):
    stanzas = json.loads(command("info", "--output=json"))
    if len(stanzas) != 1 or stanzas[0]["name"] != "kufang" or stanzas[0]["status"]["code"]:
        raise BackupError("no valid physical backup")
    return stanzas[0]


def base_for(stanza, system, wal, *, label=None):
    for backup in reversed(stanza["backup"]):
        if label is not None:
            if backup["label"] != label:
                continue
        elif backup["type"] not in ("full", "diff"):
            continue
        database = backup.get("database", {})
        matching = [row for row in stanza["db"] if row["id"] == database.get("id")
                    and row["repo-key"] == database.get("repo-key")]
        if (LABEL.fullmatch(backup["label"]) and not backup.get("error") and matching
                and str(matching[0]["system-id"]) == system and matching[0]["version"] == "18"
                and backup["archive"]["start"][:8] == backup["archive"]["stop"][:8] == wal[:8]
                and backup["archive"]["stop"] <= wal):
            if backup["type"] == "diff":
                prior = backup["label"].partition("_")[0]
                if backup.get("prior") != prior or backup.get("reference") != [prior]:
                    continue
                # The full supplies files to the differential. Its database
                # identity resolves to the same system, even across timelines.
                if not any(parent["label"] == prior and parent["type"] == "full"
                           and parent.get("database") == database and not parent.get("error")
                           for parent in stanza["backup"]):
                    continue
            return backup
    raise BackupError("no compatible preceding physical backup on checkpoint timeline")


def archive_id_for(stanza, base):
    for archive in stanza["archive"]:
        if archive["database"] == base["database"] and re.fullmatch(r"18-[1-9][0-9]*", archive["id"]):
            return archive["id"]
    raise BackupError("no archive history matches the physical backup")


def wal_bounds(first, last, segment_size):
    if not WAL_NAME.fullmatch(first) or not WAL_NAME.fullmatch(last) or first[:8] != last[:8]:
        raise BackupError("invalid or unsupported WAL timeline range")
    if segment_size < 1024 * 1024 or segment_size > 1024 ** 3 or segment_size & (segment_size - 1):
        raise BackupError("invalid WAL segment size")
    segments_per_log = (1 << 32) // segment_size

    def ordinal(segment):
        sequence = int(segment[16:], 16)
        if sequence >= segments_per_log:
            raise BackupError("invalid segment number")
        return int(segment[8:16], 16) * segments_per_log + sequence

    begin, end = ordinal(first), ordinal(last)
    if begin > end:
        raise BackupError("invalid WAL segment order")
    return begin, end, segments_per_log


def wal_range(first, last, segment_size):
    begin, end, segments_per_log = wal_bounds(first, last, segment_size)
    if end - begin >= WAL_MAX_SEGMENTS:
        raise BackupError("WAL proof range exceeds configured bound")
    for position in range(begin, end + 1):
        yield f"{first[:8]}{position // segments_per_log:08X}{position % segments_per_log:08X}"


def wal_time_remaining(started):
    remaining = WAL_DEADLINE - (time.monotonic() - started)
    if remaining <= 0:
        raise WalDeadline("WAL proof exceeded its deadline")
    return remaining


def within_wal_deadline(started, command, action, *args):
    remaining = wal_time_remaining(started)
    try:
        return command(action, *args, timeout=min(120, remaining))
    except subprocess.TimeoutExpired as exc:
        raise WalDeadline("WAL proof exceeded its deadline") from exc


def wal_path_exists(path, segment):
    try:
        path.stat()
    except FileNotFoundError:
        return False
    except OSError:
        raise BackupError(f"could not inspect archive status for WAL segment {segment}") from None
    return True


def wal_archive_state(archive_status, segment):
    # Follow PostgreSQL 18 XLogArchiveIsBusy(). The archiver may rename .ready
    # to .done between checks, or a checkpoint may remove an archived WAL file.
    done = archive_status / f"{segment}.done"
    ready = archive_status / f"{segment}.ready"
    if wal_path_exists(done, segment):
        return "archived"
    if wal_path_exists(ready, segment):
        return "ready"
    if not wal_path_exists(done, segment) and wal_path_exists(archive_status.parent / segment, segment):
        return "markerless"
    return "archived"


def read_wal_segment(segment, segment_size, output, command, started):
    output.unlink(missing_ok=True)
    try:
        within_wal_deadline(started, command, "archive-get", segment, str(output))
    except WalDeadline as exc:
        raise WalDeadline(f"{exc} while reading WAL segment {segment}") from exc
    except (BackupError, OSError, UnicodeError):
        raise BackupError(f"could not read required WAL segment {segment}") from None
    if not output.is_file() or output.stat().st_size != segment_size:
        raise BackupError(f"missing or invalid required WAL segment {segment}")


def verify_wal_segment(archive_status, segment, segment_size, output, command, started):
    observation = ""
    try:
        while (state := wal_archive_state(archive_status, segment)) != "archived":
            if state == "markerless":
                # After a crash the repository may have the bytes even when
                # PostgreSQL has lost both archive status markers.
                try:
                    read_wal_segment(segment, segment_size, output, command, started)
                except BackupError:
                    pass
                else:
                    if wal_archive_state(archive_status, segment) != "ready":
                        return

            # Stats are advisory. An older WAL segment or timeline history
            # file may be blocking the queue, and PostgreSQL retries failures.
            # Stop sampling near the deadline so a slow query cannot consume
            # the time left for the readback after the archiver finishes.
            spare = wal_time_remaining(started) - WAL_STATS_RESERVE
            if spare > 0:
                try:
                    sample = db("""
                        SELECT last_failed_wal, last_failed_time
                        FROM pg_catalog.pg_stat_archiver WHERE failed_count > 0;
                        """, timeout=min(WAL_STATS_TIMEOUT, spare), wal_diagnostic=("archiver stats", segment))
                except (BackupError, OSError, subprocess.SubprocessError, UnicodeError):
                    sample = ""
                # A stats reset must not erase an earlier observed failure.
                observation = sample or observation
                if wal_archive_state(archive_status, segment) == "archived":
                    break
            time.sleep(min(1, wal_time_remaining(started)))
            wal_time_remaining(started)
    except WalDeadline as exc:
        if observation:
            failed_wal, _, failed_time = observation.partition("|")
            detail = f"archiver observations: last_failed_wal={failed_wal}, last_failed_time={failed_time}"
        else:
            detail = "no archiver failure recorded, check the PostgreSQL archiver log"
        raise WalDeadline(f"{exc} while waiting for WAL segment {segment} ({detail})") from exc
    read_wal_segment(segment, segment_size, output, command, started)


def archive_inventory(segments, archive_id, command, started, *, anchor=None, previous_sha=None):
    """Verify stored object metadata and fingerprint the ordered WAL range."""
    digest = hashlib.sha256()
    for bucket, group in itertools.groupby(segments, key=lambda segment: segment[:16]):
        wanted = set(group)
        path = f"archive/kufang/{archive_id}/{bucket}"
        listing = json.loads(within_wal_deadline(started, command, "repo-ls", path))
        if not isinstance(listing, dict):
            raise BackupError("invalid WAL archive listing")
        available = {}
        for name, metadata in listing.items():
            match = WAL_OBJECT.fullmatch(name)
            if not match or match[1] not in wanted:
                continue
            segment = match[1]
            if not isinstance(metadata, dict):
                raise BackupError(f"invalid required WAL archive metadata {segment}")
            size = metadata.get("size")
            if segment in available or metadata.get("type") != "file" or type(size) is not int or size <= 0:
                raise BackupError(f"invalid required WAL archive object {segment}")
            available[segment] = f"{name}:{size}\n".encode("ascii")
        for segment in sorted(wanted):
            if segment not in available:
                raise BackupError(f"missing required WAL archive object {segment}")
            digest.update(available[segment])
            if segment == anchor and digest.hexdigest() != previous_sha:
                raise BackupError(f"WAL archive metadata changed through verified endpoint {anchor}")
    if time.monotonic() - started >= WAL_DEADLINE:
        raise WalDeadline("WAL proof exceeded its deadline")
    return digest.hexdigest()


def verify_wal(first, last, segment_size, spool, command=pg, *, archive_id, previous=None):
    started = time.monotonic()
    segments = list(wal_range(first, last, segment_size))
    archive_status = Path(os.environ.get("PGDATA", "/var/lib/postgresql/18/docker")) / "pg_wal" / "archive_status"
    output = spool / "archive-segment"
    anchor = None
    if previous and previous["end"] in segments:
        anchor = previous["end"]
    checked_from = anchor or first
    tail = segments[segments.index(checked_from):]
    try:
        for segment in tail:
            verify_wal_segment(archive_status, segment, segment_size, output, command, started)
        archive_sha = archive_inventory(segments, archive_id, command, started,
                                        anchor=anchor, previous_sha=previous["archiveSha256"] if anchor else None)
        elapsed = time.monotonic() - started
    finally:
        output.unlink(missing_ok=True)
    return {"start": first, "end": last, "segmentBytes": segment_size, "segments": len(segments),
            "checkedFrom": checked_from, "checkedSegments": len(tail), "archiveSha256": archive_sha,
            "seconds": round(elapsed, 3)}


def previous_wal_proof(scope):
    try:
        with WAL_PROOF.open("rb") as source:
            previous = json.loads(source.read(4096))
        if (previous["scope"] != scope or not UUID.fullmatch(previous["id"])
                or not WAL_NAME.fullmatch(previous["end"]) or not DIGEST.fullmatch(previous["archiveSha256"])
                or not DIGEST.fullmatch(previous["manifestSha256"])):
            return None
    except (OSError, ValueError, KeyError, TypeError):
        return None
    registered = db("""
        SELECT EXISTS (
            SELECT 1 FROM kufang.m6_recovery_point
            WHERE id = :'id'::uuid AND repository_id = :'repository_id'::uuid
              AND base_label = :'base_label' AND manifest_digest = :'digest'
        );
        """, id=previous["id"], repository_id=scope["repositoryId"], base_label=scope["baseLabel"],
        digest=previous["manifestSha256"])
    return previous if registered == "t" else None


def acquire_hold(hold, kind, point=""):
    active = db(f"""
        BEGIN;
        {LOCK}
        INSERT INTO kufang.m6_recovery_hold (id, kind, point_id)
        SELECT :'hold'::uuid, :'kind', nullif(:'point','')::uuid
        WHERE NOT EXISTS (
            SELECT 1 FROM kufang.m6_recovery_hold
            WHERE kind = 'retention' OR :'kind' = 'retention'
        )
        RETURNING id;
        COMMIT;
        """, hold=hold, kind=kind, point=point)
    if active != hold:
        raise BackupError("an existing recovery hold prevents admission")


def release_hold(hold):
    db(f"""
        BEGIN;
        {LOCK}
        DELETE FROM kufang.m6_recovery_hold WHERE id = :'hold'::uuid;
        COMMIT;
        """, hold=hold)


def capture(spool, proof, checkpoint_id, hold):
    proof["startedAt"] = now()
    previous = db("SELECT before_snapshot FROM kufang.m6_recovery_point ORDER BY cutoff_at DESC LIMIT 1;")
    live = spool / "live.csv"
    with live.open("w") as output:
        db(f"""
            BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
            SELECT pg_current_snapshot();
            COPY (
                SELECT * FROM kufang.m6_control_inventory(clock_timestamp())
                ORDER BY path COLLATE "C", digest, kind, bytes
            ) TO STDOUT (FORMAT csv);
            COMMIT;
            """, output=output)
    with live.open() as input_rows:
        before = input_rows.readline().strip()
        if not before:
            raise BackupError("failed to seed checkpoint snapshot")
    marker = f"kufang-{checkpoint_id}"
    cutoff, lsn, segment, system, segment_size = db(f"""
        SELECT {UTC_SQL}, x.lsn, pg_walfile_name(x.lsn),
            (pg_control_system()).system_identifier, pg_size_bytes(current_setting('wal_segment_size'))
        FROM (SELECT pg_create_restore_point(:'marker') AS lsn OFFSET 0) x;
        """, marker=marker).split("|")
    proof.update({"cutoffAt": cutoff, "lsn": lsn})

    # A commit record can precede the marker while ProcArray still lists its
    # top-level XID. Repeatedly observe a fresh snapshot until all XIDs from
    # the first post-marker snapshot are visible as ended. pg_xact_status alone
    # cannot establish visibility, since CLOG can advance before ProcArray.
    boundary = db("SELECT pg_current_snapshot();")
    # Writers continue during this wait. A concurrent large receipt may
    # legitimately run longer than the frozen two-second writer-hold budget.
    deadline = time.monotonic() + 30
    while db("""
        SELECT NOT EXISTS (
            SELECT 1 FROM pg_snapshot_xip(:'boundary'::pg_snapshot) x
            WHERE NOT pg_visible_in_snapshot(x, pg_current_snapshot())
        );
        """, boundary=boundary) != "t":
        if time.monotonic() >= deadline:
            raise BackupError("post-marker transaction drain timed out")
        time.sleep(0.025)
    proof["finishedAt"] = now()

    journal = spool / "journal.csv"
    with journal.open("w") as output:
        db("""
            COPY (
                SELECT DISTINCT path COLLATE "C", digest, kind, bytes FROM kufang.m6_media_requirement
                WHERE nullif(:'floor', '') IS NULL
                   OR (xact >= pg_snapshot_xmin(nullif(:'floor', '')::pg_snapshot)
                       AND NOT pg_visible_in_snapshot(xact, nullif(:'floor', '')::pg_snapshot))
                ORDER BY 1, 2, 3, 4
            ) TO STDOUT (FORMAT csv);
            """, output=output, floor=previous)
    inventory = spool / "inventory.csv"
    with live.open() as first, journal.open() as second, inventory.open("w") as output:
        first.readline()
        writer = csv.writer(output, lineterminator="\n")
        previous_row = None
        for row in heapq.merge(csv.reader(first), csv.reader(second), key=lambda item: item[0]):
            if row != previous_row:
                if previous_row is not None and previous_row[0] == row[0]:
                    raise BackupError("conflicting media paths at checkpoint")
                writer.writerow(row)
                previous_row = row
    # A commit after the UTC cutoff lets time-target recovery prove it reached
    # the target, even on an otherwise idle database.
    db("UPDATE kufang.m6_recovery_hold SET created_at = created_at WHERE id = :'id';", id=hold)
    # After a timed switch, the insert pointer includes the empty next
    # segment's long page header. Locate the last segment with record bytes.
    fence_segment = db(f"SELECT pg_walfile_name(pg_current_wal_insert_lsn() - {WAL_LONG_PAGE_HEADER_BYTES + 1});")
    # In PostgreSQL 18, a no-op switch returns the segment boundary. If the
    # switch record ends exactly there, XLogInsertRecord adds the next long
    # page header. A record ending inside the next segment must extend past
    # that header. Strip the header-only offset, then use the preceding byte.
    end_segment = db(f"""
        SELECT pg_walfile_name(lsn - CASE
            WHEN (pg_walfile_name_offset(lsn)).file_offset = {WAL_LONG_PAGE_HEADER_BYTES}
            THEN {WAL_LONG_PAGE_HEADER_BYTES} ELSE 0 END - 1)
        FROM (SELECT pg_switch_wal() AS lsn OFFSET 0) switched;
        """)
    if not (segment[:8] == fence_segment[:8] == end_segment[:8] and segment <= fence_segment <= end_segment):
        raise BackupError("WAL cutoff and time fence are on different archive ranges")
    return inventory, before, marker, segment, end_segment, system, int(segment_size)


def publish_media(metadata, inventory):
    with socket.socket(socket.AF_UNIX) as sock, inventory.open("rb") as source:
        sock.settimeout(250)
        sock.connect(str(CONTROL / "media.sock"))
        sock.sendall(canonical(metadata))
        while block := source.read(1024 * 1024):
            sock.sendall(block)
        sock.shutdown(socket.SHUT_WR)
        with sock.makefile("rb") as reply:
            result = json.loads(reply.readline(4096))
    if result.get("status") != "verified":
        raise BackupError("media inventory publication failed")
    return result


def publish_catalog(metadata, inventory, before, manifest, hold):
    fd, path = tempfile.mkstemp(prefix="catalog-", dir=inventory.parent)
    with os.fdopen(fd, "w") as sql:
        sql.write(f"""
            BEGIN;
            {LOCK}
            CREATE TEMP TABLE checkpoint_roots (digest kufang.sha256 NOT NULL);
            COPY checkpoint_roots FROM STDIN;
            """.rstrip() + "\n")
        with inventory.open() as rows:
            for entry in csv.reader(rows):
                sql.write(entry[1] + "\n")
        sql.write(r"""\.
            -- Spans follow registered points in cutoff order.
            SELECT EXISTS (
                SELECT FROM kufang.m6_recovery_point WHERE cutoff_at >= :'cutoff'::timestamptz
            ) AS cutoff_conflicts
            \gset
            \if :cutoff_conflicts
                DO $$ BEGIN RAISE EXCEPTION 'recovery cutoff must advance' USING ERRCODE = '22000'; END $$;
            \endif
            INSERT INTO kufang.m6_recovery_point (id, cutoff_at, before_snapshot, repository_id, base_label,
                                                 manifest_digest, manifest_bytes)
            VALUES (:'id', :'cutoff', :'before', :'repository_id', :'base_label', :'digest', :'bytes');
            INSERT INTO kufang.m6_recovery_root_span (digest, from_cutoff)
            SELECT roots.digest, :'cutoff'::timestamptz
            FROM (SELECT DISTINCT digest FROM checkpoint_roots) roots
            WHERE NOT EXISTS (
                SELECT FROM kufang.m6_recovery_root_span s
                WHERE s.digest = roots.digest AND s.until_cutoff IS NULL
            );
            -- Expiry can leave a span whose start survives only in the span.
            -- With no previous point, GREATEST uses the span's own start.
            UPDATE kufang.m6_recovery_root_span s
            SET until_cutoff = GREATEST(s.from_cutoff, (
                SELECT max(cutoff_at) FROM kufang.m6_recovery_point WHERE cutoff_at < :'cutoff'::timestamptz
            ))
            WHERE s.until_cutoff IS NULL
              AND NOT EXISTS (SELECT FROM checkpoint_roots r WHERE r.digest = s.digest);
            INSERT INTO kufang.m6_recovery_catalog (verified_at, oldest_at)
            SELECT clock_timestamp(), min(cutoff_at) FROM kufang.m6_recovery_point
            ON CONFLICT (singleton) DO UPDATE
                SET verified_at = EXCLUDED.verified_at, oldest_at = EXCLUDED.oldest_at;
            DELETE FROM kufang.m6_recovery_hold WHERE id = :'hold'::uuid;
            COMMIT;
            """)
    # Stream the potentially large catalog transaction into psql, with no
    # application password or data rows in the process arguments.
    values = {"id": metadata["id"], "cutoff": metadata["cutoffAt"], "before": before,
              "base_label": metadata["baseLabel"], "repository_id": manifest["repositoryId"], "digest": manifest["digest"],
              "bytes": manifest["bytes"], "hold": hold}
    options = [part for key, value in values.items() for part in ("-v", f"{key}={value}")]
    with open(path) as source:
        result = subprocess.run(PSQL + ["-v", "VERBOSITY=sqlstate"] + options, stdin=source,
                                stdout=subprocess.DEVNULL, stderr=subprocess.PIPE,
                                check=False, timeout=120, text=True)
    if result.returncode:
        code = re.search(r"ERROR:\s+([0-9A-Z]{5})", result.stderr)
        raise BackupError(f"could not publish recovery catalog ({code[1] if code else 'unknown error'})")


def proof_for(backup_type):
    return {
        "state": "failed",
        "backup": {"status": "skipped" if backup_type is None else "pending", "type": backup_type,
                   "startedAt": None, "finishedAt": None, "label": None},
        "archive": {"status": "pending", "verifiedAt": None},
        "media": {"status": "pending", "verifiedAt": None},
        "checkpoint": {"status": "pending", "method": "equivalent-capture", "startedAt": None, "finishedAt": None,
                       "barrierHeldMs": 0, "cutoffAt": None, "lsn": None},
    }


def backup_and_checkpoint(backup_type, bootstrap=False):
    proof = proof_for(backup_type)
    stage = "backup" if backup_type else "archive"
    hold = str(uuid.uuid4())
    lock = None
    admitted = False
    try:
        lock = (STATE / "checkpoint.lock").open("a")
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as exc:
            raise BackupError("another backup or checkpoint is active") from exc
        status = read_status()
        acquire_hold(hold, "checkpoint")
        admitted = True
        retain_hold = False
        try:
            if bootstrap:
                pg("stanza-create")
                pg("check")
            if backup_type:
                proof["backup"]["startedAt"] = now()
                pg("backup", f"--type={backup_type}", "--no-expire-auto")
                proof["backup"]["finishedAt"] = now()
                latest = physical_status()["backup"][-1]
                if latest["type"] != backup_type or latest.get("error"):
                    raise BackupError("requested backup did not complete")
                proof["backup"].update({"status": "verified", "label": latest["label"]})
                status["lastSuccessfulBackupAt"] = proof["backup"]["finishedAt"]
                key = "lastFullAt" if backup_type == "full" else "lastDifferentialAt"
                status[key] = status["lastSuccessfulBackupAt"]
            stage = "checkpoint"
            point_id = str(uuid.uuid4())
            checkpoint = proof["checkpoint"]
            with tempfile.TemporaryDirectory(prefix="checkpoint-") as directory:
                spool = Path(directory)
                inventory, before, marker, segment, end_segment, system, segment_size = capture(spool, checkpoint, point_id, hold)
                stage = "archive"
                stanza = physical_status()
                base = base_for(stanza, system, segment)
                identity = repository_id({"repositoryId": (CONTROL / "repository-id").read_text().strip()})
                archive_id = archive_id_for(stanza, base)
                scope = {
                    "repositoryId": identity, "baseLabel": base["label"], "systemIdentifier": system,
                    "timeline": int(segment[:8], 16), "archiveId": archive_id,
                    "start": base["archive"]["start"], "segmentBytes": segment_size,
                }
                wal = verify_wal(scope["start"], end_segment, segment_size, spool,
                                 archive_id=archive_id, previous=previous_wal_proof(scope))
                status["walVerifiedAt"] = now()
                proof["archive"].update(status="verified", verifiedAt=status["walVerifiedAt"], baseLabel=base["label"], **wal)
                stage = "media"
                metadata = {
                    "version": 1, "id": point_id, "build": os.environ["KUFANG_BACKUP_BUILD"],
                    "systemIdentifier": system, "timeline": int(segment[:8], 16),
                    "baseLabel": base["label"], "cutoffAt": checkpoint["cutoffAt"], "lsn": checkpoint["lsn"],
                    "marker": marker, "wal": wal,
                }
                manifest = publish_media(metadata, inventory)
                if manifest["repositoryId"] != identity:
                    raise BackupError("repository identity changed during checkpoint")
                status["mediaVerifiedAt"] = now()
                proof["media"].update(manifest, verifiedAt=status["mediaVerifiedAt"])
                stage = "checkpoint"
                publish_catalog(metadata, inventory, before, manifest, hold)
                checkpoint.update({"status": "verified", "id": point_id})
                try:
                    atomic_json(WAL_PROOF, {"scope": scope, "id": point_id, "end": wal["end"],
                                           "archiveSha256": wal["archiveSha256"],
                                           "manifestSha256": manifest["digest"]}, 0o600)
                except OSError:
                    # A lost cache only costs a fresh full proof on the next checkpoint.
                    print("backup checkpoint: could not cache the verified WAL proof", file=sys.stderr)
            status["oldestRecoverableAt"] = db(f"""
                SELECT to_char(oldest_at AT TIME ZONE 'UTC','{TS_FORMAT}') FROM kufang.m6_recovery_catalog;
                """)
            status["combinedAt"] = checkpoint["cutoffAt"]
            status["state"] = "verified"
            proof["state"] = "verified"
        except (BackupError, OSError, ValueError, KeyError, subprocess.SubprocessError):
            if stage in ("archive", "media"):
                # A repository fault can invalidate an older proof as well.
                # Disable destructive cleanup before releasing its admission hold.
                retain_hold = True
                db(f"BEGIN; {LOCK} DELETE FROM kufang.m6_recovery_catalog; COMMIT;")
                retain_hold = False
                status.update({"combinedAt": None, "oldestRecoverableAt": None})
            raise
        finally:
            # A crash leaves an explicit durable checkpoint hold. Ordinary
            # observed failures may release their unregistered attempt.
            if not retain_hold:
                release_hold(hold)
    except (BackupError, OSError, ValueError, KeyError, subprocess.SubprocessError) as exc:
        print(f"backup {stage}: {exc}", file=sys.stderr)
        proof[stage]["status"] = "failed"
        if admitted:
            status["state"] = "failed" if status["combinedAt"] else "unknown"
    finally:
        try:
            if admitted:
                atomic_status(status)
        except OSError:
            print("backup status: could not publish the private snapshot", file=sys.stderr)
            proof["state"] = "failed"
            proof["checkpoint"]["status"] = "failed"
        finally:
            if lock is not None:
                lock.close()
    print(canonical(proof).decode(), end="", flush=True)
    return 0 if proof["state"] == "verified" else 1


def scheduled_backup(status, utc):
    if not 2 <= utc.hour < 4:
        return None
    last_backup = status["lastSuccessfulBackupAt"]
    if last_backup and datetime.fromisoformat(last_backup).date() == utc.date():
        return None
    return "full" if utc.weekday() == 6 else "diff"


def schedule():
    while True:
        started = time.monotonic()
        backup_and_checkpoint(scheduled_backup(read_status(), datetime.now(timezone.utc)))
        time.sleep(max(1, 300 - (time.monotonic() - started)))



def retention_begin():
    hold = str(uuid.uuid4())
    acquire_hold(hold, "retention")
    row = db(f"""
        BEGIN;
        {LOCK}
        SELECT json_build_object('hold', :'hold', 'repositoryId', min(repository_id::text),
            'systemIdentifier', (pg_control_system()).system_identifier::text)
        FROM kufang.m6_recovery_point HAVING count(DISTINCT repository_id) = 1;
        DELETE FROM kufang.m6_recovery_catalog;
        COMMIT;
        """, hold=hold)
    if not row:
        raise BackupError("expiry requires a single verified recovery repository")
    status = read_status()
    status.update({"state": "unknown", "oldestRecoverableAt": None, "combinedAt": None})
    atomic_status(status)
    print(row)


def retention_roots(hold):
    raw = sys.stdin.buffer.read(128 * 1024 + 1)
    if len(raw) > 128 * 1024:
        raise BackupError("backup catalog exceeds expiry input bound")
    labels = json.loads(raw)
    if not isinstance(labels, list) or not labels or not all(LABEL.fullmatch(label) for label in labels):
        raise BackupError("expiry requires a valid remaining physical catalog")
    verify_hold = db("""
        SELECT kind FROM kufang.m6_recovery_hold WHERE id = :'hold';
        """, hold=hold)
    if verify_hold != "retention":
        raise BackupError("expiry requires the active retention hold")
    # Before pruning in the repository, preserve every registered point with
    # a retained base and every dependency that can appear in the next point.
    db(f"""
        BEGIN;
        {LOCK}
        DELETE FROM kufang.m6_recovery_point
            WHERE base_label <> ALL(string_to_array(:'labels', ','));
        -- With no surviving point the bound is NULL, so all spans stay protected.
        DELETE FROM kufang.m6_recovery_root_span
            WHERE until_cutoff < (SELECT min(cutoff_at) FROM kufang.m6_recovery_point);
        COPY (
            SELECT 'point', id::text FROM kufang.m6_recovery_point
            UNION ALL
            SELECT 'blob', digest FROM (
                SELECT digest FROM kufang.m6_recovery_root_span
                UNION
                SELECT digest FROM kufang.m6_control_inventory(clock_timestamp())
                UNION
                SELECT j.digest FROM kufang.m6_media_requirement j
                WHERE pg_visible_in_snapshot(j.xact,
                    (SELECT before_snapshot FROM kufang.m6_recovery_point ORDER BY cutoff_at DESC LIMIT 1)) IS NOT TRUE
            ) protected
            UNION ALL
            SELECT 'oldest', id::text FROM (
                SELECT id FROM kufang.m6_recovery_point ORDER BY cutoff_at LIMIT 1
            ) oldest
        ) TO STDOUT (FORMAT csv);
        COMMIT;
        """, output=sys.stdout, labels=",".join(labels))


def retention_finish(hold):
    if db("SELECT kind FROM kufang.m6_recovery_hold WHERE id = :'id';", id=hold) != "retention":
        raise BackupError("expiry completion requires the active retention hold")
    db(f"""
        BEGIN;
        {LOCK}
        DELETE FROM kufang.m6_media_requirement
        WHERE ctid IN (
            SELECT j.ctid FROM kufang.m6_media_requirement j
            CROSS JOIN LATERAL (
                SELECT cutoff_at, before_snapshot FROM kufang.m6_recovery_point ORDER BY cutoff_at LIMIT 1
            ) oldest
            WHERE oldest.cutoff_at < clock_timestamp() - interval '35 days'
              AND j.xact < pg_snapshot_xmin(oldest.before_snapshot)
            LIMIT 50000
        );
        DELETE FROM kufang.m6_recovery_hold WHERE id = :'hold'::uuid;
        COMMIT;
        """, hold=hold)

def main():
    parser = argparse.ArgumentParser()
    command = parser.add_subparsers(dest="action", required=True)
    command.add_parser("bootstrap")
    backup = command.add_parser("run")
    backup.add_argument("--type", choices=("full", "diff"), default="diff")
    command.add_parser("checkpoint")
    command.add_parser("status")
    command.add_parser("schedule")
    command.add_parser("retention-begin")
    finish = command.add_parser("retention-finish")
    finish.add_argument("hold", type=uuid.UUID)
    drill = command.add_parser("record-drill")
    drill.add_argument("hold", type=uuid.UUID)
    roots = command.add_parser("retention-roots")
    roots.add_argument("hold", type=uuid.UUID)
    hold = command.add_parser("hold")
    hold.add_argument("kind", choices=("restore", "release"))
    hold.add_argument("--point", type=uuid.UUID)
    point = command.add_parser("point")
    point.add_argument("id", type=uuid.UUID)
    point.add_argument("--retention-hold", type=uuid.UUID)
    release = command.add_parser("release")
    release.add_argument("id", type=uuid.UUID)
    args = parser.parse_args()
    if args.action in ("bootstrap", "run", "checkpoint", "schedule"):
        os.nice(19)
        subprocess.run(["ionice", "-c", "3", "-p", str(os.getpid())], check=True)
    if args.action == "status":
        print(canonical(read_status()).decode(), end="")
    elif args.action == "hold":
        hold_id = str(uuid.uuid4())
        acquire_hold(hold_id, args.kind, str(args.point or ""))
        print(hold_id)
    elif args.action == "point":
        hold_id, point_id = str(uuid.uuid4()), str(args.id)
        if args.retention_hold is None:
            acquire_hold(hold_id, "restore", point_id)
        else:
            hold_id = str(args.retention_hold)
            if db("SELECT kind FROM kufang.m6_recovery_hold WHERE id = :'id';", id=hold_id) != "retention":
                raise BackupError("expiry proof requires the active retention hold")
        point = db(f"""
            SELECT json_build_object('id', id, 'hold', :'hold', 'baseLabel', base_label,
                'manifestSha256', manifest_digest, 'manifestBytes', manifest_bytes, 'repositoryId', repository_id,
                'cutoffAt', to_char(cutoff_at AT TIME ZONE 'UTC','{TS_FORMAT}'))
            FROM kufang.m6_recovery_point WHERE id = :'id';
            """, id=point_id, hold=hold_id)
        print(point)
    elif args.action == "release":
        release_hold(str(args.id))
    elif args.action == "schedule":
        schedule()
    elif args.action == "record-drill":
        if db("SELECT kind FROM kufang.m6_recovery_hold WHERE id = :'id';", id=str(args.hold)) != "restore":
            raise BackupError("recording a drill requires an active restore pin")
        with (STATE / "checkpoint.lock").open("a") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            status = read_status()
            status["lastDrillAt"] = now()
            atomic_status(status)
    elif args.action == "retention-begin":
        with (STATE / "checkpoint.lock").open("a") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            retention_begin()
    elif args.action == "retention-finish":
        retention_finish(str(args.hold))
    elif args.action == "retention-roots":
        retention_roots(str(args.hold))
    else:
        raise SystemExit(backup_and_checkpoint(
            "full" if args.action == "bootstrap" else getattr(args, "type", None), args.action == "bootstrap",
        ))


if __name__ == "__main__":
    try:
        main()
    except (BackupError, OSError, subprocess.SubprocessError) as exc:
        print(f"backup control: {exc}", file=sys.stderr)
        raise SystemExit(1) from None
