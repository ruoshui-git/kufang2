"""Stream bounded, content-addressed objects and manifests through rclone crypt."""

import csv
from contextlib import closing, contextmanager
import ctypes
import fcntl
import hashlib
import json
import os
import re
import shutil
import signal
import sqlite3
import stat
import subprocess
import tempfile
import time
import uuid
from pathlib import Path

from settings import DIGEST, REPOSITORY, UUID, BackupError

SOURCE = Path("/var/lib/kufang/private")
MAX_FILE = 128 * 1024 * 1024
MAX_INVENTORY = 512 * 1024 * 1024
MAX_ROWS = 2_000_000
BLOCK = 1024 * 1024
MAX_HEADER = 64 * 1024
BATCH_BYTES = 128 * 1024 * 1024
BATCH_FILES = 256
SCRUB_BYTES = 64 * 1024 * 1024
BATCH_OPTIONS = ("--transfers", "2", "--checkers", "2", "--buffer-size", "1Mi", "--retries", "1",
                 "--s3-upload-concurrency", "1")
PENDING = "media:pending"
CRYPT_PATH = re.compile(r"[0-9a-v]{26}/[0-9a-v]{26}/[0-9a-v]{128}\Z")
STAGED_CRYPT_PATH = re.compile(r"[0-9a-v]{26}/[0-9a-v]{77}/" + CRYPT_PATH.pattern)
INDEX_NAME = "verified-objects.sqlite3"


def canonical(data):
    return json.dumps(data, sort_keys=True, separators=(",", ":"), ensure_ascii=True).encode() + b"\n"


def safe_entry(path, digest, kind, size):
    if not DIGEST.fullmatch(digest) or not 0 < size <= MAX_FILE:
        raise BackupError("invalid media digest or length")
    parts = path.split("/")
    if kind == "blob" and parts == [digest]:
        return parts
    if (kind == "export" and len(parts) in (3, 4) and parts[0] == ".exports"
            and all(UUID.fullmatch(segment) for segment in parts[1:-1]) and parts[-1] == digest):
        return parts
    raise BackupError("invalid private media path")


def directory_fd(root, folders, create=False):
    fd = os.open(root, os.O_RDONLY | os.O_NOFOLLOW | os.O_DIRECTORY)
    try:
        for folder in folders:
            if create:
                try:
                    os.mkdir(folder, 0o700, dir_fd=fd)
                    os.fsync(fd)
                except FileExistsError:
                    pass
            child = os.open(folder, os.O_RDONLY | os.O_NOFOLLOW | os.O_DIRECTORY, dir_fd=fd)
            os.close(fd)
            fd = child
        return fd
    except BaseException:
        os.close(fd)
        raise


def source_file(root, parts):
    fd = directory_fd(root, parts[:-1])
    try:
        source = os.open(parts[-1], os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
        if not stat.S_ISREG(os.fstat(source).st_mode):
            os.close(source)
            raise BackupError("private media must be a regular file")
        return os.fdopen(source, "rb")
    finally:
        os.close(fd)


def verified(reader, digest, size, output=None):
    checksum = hashlib.sha256()
    remaining = size
    while remaining:
        block = reader.read(min(remaining, BLOCK))
        if not block:
            raise BackupError("media length mismatch")
        remaining -= len(block)
        checksum.update(block)
        if output is not None:
            output.write(block)
    if reader.read(1) or checksum.hexdigest() != digest:
        raise BackupError("media checksum mismatch")


def object_key(digest):
    return f"objects/{digest[:2]}/{digest}"


def manifest_key(checkpoint):
    if not UUID.fullmatch(checkpoint):
        raise BackupError("invalid checkpoint ID")
    return f"manifests/{checkpoint}.jsonl"


def rclone(config, action, *args, stdout=subprocess.PIPE, **kwargs):
    return subprocess.run(
        ["rclone", "--config", str(config), "--log-level", "ERROR", "--contimeout", "5s",
         "--timeout", "30s", "--low-level-retries", "1", action, *args],
        stdout=stdout, stderr=subprocess.DEVNULL, timeout=120, check=False, **kwargs,
    )


def sync_repository():
    fd = directory_fd(REPOSITORY / "media", [])
    try:
        if ctypes.CDLL(None, use_errno=True).syncfs(fd) != 0:
            raise BackupError("could not sync POSIX repository")
    finally:
        os.close(fd)


def index_corruption(error):
    return (getattr(error, "sqlite_errorcode", 0) & 0xff) in (sqlite3.SQLITE_CORRUPT, sqlite3.SQLITE_NOTADB)


def quarantine_index(path):
    quarantine = path.with_name(f"{path.name}.corrupt-{time.time_ns()}")
    # A publisher may have stopped after moving the database and before its
    # sidecars. A new index must never replay an old journal.
    for suffix in ("", "-journal", "-wal", "-shm"):
        try:
            path.with_name(path.name + suffix).rename(quarantine.with_name(quarantine.name + suffix))
        except FileNotFoundError:
            pass


class MediaRepository:
    def __init__(self, config):
        self.config = config
        self.posix = "type = local\n" in config.read_text()
        self.rclone_calls = 0
        self.publish_lock = None
        self.pending = None

    def run(self, action, *args, **kwargs):
        self.rclone_calls += 1
        if self.publish_lock is not None:
            kwargs["pass_fds"] = (self.publish_lock,)
        return rclone(self.config, action, *args, **kwargs)

    def stat(self, key):
        """Fail closed on lookup errors other than rclone's missing-object forms."""
        found = self.run("lsjson", "--stat", f"media:{key}")
        output = (found.stdout or b"").strip()
        if found.returncode in (3, 4) or (found.returncode == 0 and output in (b"", b"null")):
            return None
        try:
            if found.returncode != 0:
                raise ValueError(found.returncode)
            result = json.loads(output)
            if not isinstance(result, dict):
                raise ValueError("stat is not an object")
            return result
        except ValueError:
            raise BackupError("could not check repository object") from None

    def upload_manifest(self, reader, key, size):
        remote = f"media:{key}"
        if self.posix:
            pending = f"{self.pending}/manifest"
            if self.run("rcat", pending, "--size", str(size), stdin=reader).returncode:
                raise BackupError("media write failed")
            sync_repository()
            if self.run("moveto", pending, remote, "--immutable").returncode:
                raise BackupError("media publication failed")
            sync_repository()
        else:
            if self.stat(key) is not None:
                raise BackupError("checkpoint manifest already exists")
            # rclone 1.60.1 forwards --header at the HTTP layer. Use one PUT
            # (even with crypt overhead the bounded manifest is below 1 GiB)
            # and suppress incidental HEAD requests for this command. The
            # caller verifies the persisted plaintext with a separate command.
            if self.run("rcat", remote, "--size", str(size), "--header", "If-None-Match: *",
                        "--s3-upload-cutoff", "1Gi", "--s3-no-check-bucket", "--s3-no-head-object",
                        "--s3-no-head", stdin=reader).returncode:
                raise BackupError("media write failed")

    def copy_from_repo(self, key, digest, size, output=None):
        with tempfile.TemporaryFile() as remote:
            # rclone itself is deadline-bounded and the input is independently
            # limited to the expected amount before computing the digest.
            result = self.run("cat", f"media:{key}", "--count", str(size + 1), stdout=remote)
            if result.returncode:
                raise BackupError("required recovery object is unavailable")
            remote.seek(0)
            verified(remote, digest, size, output)

    def object_stamp(self, encrypted):
        parts = encrypted.split("/")
        try:
            parent = directory_fd(REPOSITORY / "media", parts[:-1])
            try:
                info = os.stat(parts[-1], dir_fd=parent, follow_symlinks=False)
            finally:
                os.close(parent)
        except FileNotFoundError:
            return None
        if not stat.S_ISREG(info.st_mode):
            return None
        return f"{info.st_dev}:{info.st_ino}:{info.st_size}:{info.st_ctime_ns}"

    def list_objects(self, selection=None):
        options = ["--include", "/objects/**"] if selection is None else [
            "--files-from-raw", str(selection), "--no-traverse",
        ]
        with tempfile.TemporaryFile() as listing:
            result = self.run("lsjson", "--recursive", "--files-only", "--no-mimetype",
                              "--encrypted", "--use-server-modtime", *options, "media:", stdout=listing)
            if result.returncode in (3, 4) and selection is None:
                return
            if result.returncode:
                raise BackupError("could not list media repository")
            listing.seek(0)
            if listing.readline().strip() != b"[":
                raise BackupError("invalid media repository listing")
            for line in listing:
                if line.strip() == b"]":
                    return
                item = json.loads(line.strip().removesuffix(b","))
                key = item["Path"]
                digest = key.rsplit("/", 1)[-1]
                if not DIGEST.fullmatch(digest) or key != object_key(digest):
                    raise BackupError("unexpected repository object path")
                encrypted = item["EncryptedPath"]
                if not CRYPT_PATH.fullmatch(encrypted):
                    raise BackupError("unexpected encrypted object path")
                stamp = self.object_stamp(encrypted) if self.posix else ""
                if stamp is not None:
                    yield digest, item["Size"], encrypted, stamp
            raise BackupError("incomplete media repository listing")

    def download_objects(self, root, sizes, *, repairable=False):
        selection = write_selection(root, sizes)
        target = root / "readback"
        target.mkdir()
        limit = sum(sizes.values()) + 1
        result = self.run("copy", "media:", str(target), "--files-from-raw", str(selection),
                          "--no-traverse", "--max-transfer", f"{limit}B", *BATCH_OPTIONS)
        if result.returncode and not repairable:
            raise BackupError("required recovery object is unavailable")
        return target

    def upload_objects(self, root, entries):
        source = root / "verified-source"
        for digest, (parts, size) in entries.items():
            target = source / object_key(digest)
            target.parent.mkdir(parents=True, exist_ok=True)
            with source_file(SOURCE, parts) as stream, target.open("xb") as output:
                verified(stream, digest, size, output)
        destination = f"{self.pending}/objects" if self.posix else "media:objects"
        if self.run("copy", str(source / "objects"), destination, "--ignore-times", "--no-traverse",
                    *BATCH_OPTIONS).returncode:
            raise BackupError("media write failed")
        if self.posix:
            self.publish_posix_objects(entries)

    def publish_posix_objects(self, entries):
        pending = self.pending.removeprefix("media:")
        paths = [f"{pending}/{object_key(digest)}" for digest in entries]
        # Unlike cryptdecode --reverse, backend encode handles the whole batch
        # on rclone 1.60.1. Standard crypt encrypts each path component separately.
        result = self.run("backend", "encode", "media:", "--json", *paths)
        if result.returncode:
            raise BackupError("could not encode staged media paths")
        encrypted = json.loads(result.stdout)
        if (not isinstance(encrypted, list) or len(encrypted) != len(paths)
                or any(not isinstance(path, str) or not STAGED_CRYPT_PATH.fullmatch(path) for path in encrypted)
                or len(set(encrypted)) != len(paths)):
            raise BackupError("unexpected encrypted staging paths")

        by_directory = {}
        for path in encrypted:
            if self.object_stamp(path) is None:
                raise BackupError("staged media object is missing or not a regular file")
            *folders, name = path.split("/")
            by_directory.setdefault(tuple(folders), []).append(name)

        sync_repository()
        root = REPOSITORY / "media"
        for folders, names in by_directory.items():
            staged = directory_fd(root, folders)
            try:
                # Drop the encrypted pending and attempt components. Rename
                # over the old object in one syscall so existing readers can
                # always open a complete file at the published path.
                destination = directory_fd(root, folders[2:], create=True)
                try:
                    for name in names:
                        os.rename(name, name, src_dir_fd=staged, dst_dir_fd=destination)
                    os.fsync(destination)
                finally:
                    os.close(destination)
            finally:
                os.close(staged)
        sync_repository()

    def verify_batch(self, index, entries):
        """Commit only completed readbacks, including before any manifest exists."""
        with tempfile.TemporaryDirectory(prefix="media-batch-") as directory:
            root = Path(directory)
            existing = {}
            for digest, (_parts, size) in entries.items():
                listed = index.execute("SELECT bytes, stamp FROM listed WHERE digest = ?", (digest,)).fetchone()
                if listed is not None and listed[0] == size:
                    existing[digest] = size
            if existing:
                readback = self.download_objects(root, existing, repairable=True)
                for digest, size in existing.items():
                    try:
                        with source_file(readback, object_key(digest).split("/")) as stream:
                            verified(stream, digest, size)
                    except (BackupError, OSError):
                        continue
                    index.execute("""
                        INSERT OR REPLACE INTO verified SELECT encrypted, bytes, stamp, ?
                        FROM listed WHERE digest = ?
                        """, (time.time_ns(), digest))
                    del entries[digest]
                shutil.rmtree(readback)
            # Invalidate previously verified identities before any repair can
            # replace their ciphertext, even if this process dies mid-transfer.
            index.executemany("DELETE FROM verified WHERE encrypted = (SELECT encrypted FROM listed WHERE digest = ?)",
                              ((digest,) for digest in entries))
            index.commit()
            if not entries:
                return 0

            self.upload_objects(root, entries)
            shutil.rmtree(root / "verified-source")
            sizes = {digest: size for digest, (_parts, size) in entries.items()}
            identities = {digest: (size, encrypted, stamp)
                          for digest, size, encrypted, stamp in self.list_objects(write_selection(root, sizes))}
            if {digest: size for digest, (size, _encrypted, _stamp) in identities.items()} != sizes:
                raise BackupError("repository media size mismatch after publication")
            readback = self.download_objects(root, sizes)
            for digest, size in sizes.items():
                with source_file(readback, object_key(digest).split("/")) as stream:
                    verified(stream, digest, size)
            checked_at = time.time_ns()
            index.executemany("INSERT OR REPLACE INTO verified VALUES (?, ?, ?, ?)",
                              ((encrypted, size, stamp, checked_at) for size, encrypted, stamp in identities.values()))
            index.executemany("INSERT OR REPLACE INTO listed VALUES (?, ?, ?, ?)",
                              ((digest, *identity) for digest, identity in identities.items()))
            index.commit()
            return len(entries)

    def publish(self, metadata, inventory):
        lock = directory_fd(REPOSITORY / "media", [])
        try:
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.publish_lock = lock
            self.pending = f"{PENDING}/{uuid.uuid4()}"
            if self.posix:
                result = self.run("purge", PENDING, "--retries", "1")
                if result.returncode not in (0, 3, 4):
                    raise BackupError("could not clear interrupted media staging")
            try:
                return self.publish_locked(metadata, inventory)
            except sqlite3.DatabaseError as error:
                if self.posix and index_corruption(error):
                    # The connection has closed. Quarantine under the lock and
                    # let the next checkpoint rebuild from a fresh inventory.
                    quarantine_index(REPOSITORY / "media" / INDEX_NAME)
                raise
        finally:
            self.publish_lock = None
            self.pending = None
            # Close the descriptor without unlocking the shared open file
            # description. A surviving rclone child keeps its lock until exit.
            os.close(lock)

    def publish_locked(self, metadata, inventory):
        entries = 0
        previous = None
        inventory_hash = hashlib.sha256()
        with (self.verification_index() as index,
              tempfile.TemporaryFile() as rows, tempfile.TemporaryFile() as manifest):
            # Scope evidence to the repository identity and the actual crypt
            # configuration. A changed target or key starts with no evidence.
            namespace = hashlib.sha256(self.config.read_bytes() + metadata["repositoryId"].encode()).hexdigest()
            index.execute("PRAGMA synchronous = FULL")
            index.execute("CREATE TABLE IF NOT EXISTS scope (namespace TEXT PRIMARY KEY)")
            # Persist only opaque crypt names, not the plaintext inventory keys.
            index.execute("""
                CREATE TABLE IF NOT EXISTS verified (
                    encrypted TEXT PRIMARY KEY, bytes INT, stamp TEXT, checked_at INTEGER NOT NULL DEFAULT 0
                )
                """)
            if not any(column[1] == "checked_at" for column in index.execute("PRAGMA table_info(verified)")):
                index.execute("ALTER TABLE verified ADD COLUMN checked_at INTEGER NOT NULL DEFAULT 0")
            if index.execute("SELECT 1 FROM scope WHERE namespace = ?", (namespace,)).fetchone() is None:
                index.execute("DELETE FROM verified")
                index.execute("DELETE FROM scope")
                index.execute("INSERT INTO scope VALUES (?)", (namespace,))
                index.commit()
            index.execute("CREATE TEMP TABLE listed (digest TEXT PRIMARY KEY, bytes INT, encrypted TEXT UNIQUE, stamp TEXT)")
            index.executemany("INSERT INTO listed VALUES (?, ?, ?, ?)", self.list_objects())
            index.execute("DELETE FROM verified WHERE encrypted NOT IN (SELECT encrypted FROM listed)")
            index.execute("CREATE TEMP TABLE required (digest TEXT PRIMARY KEY, path TEXT, bytes INT)")
            for row in csv.reader(inventory, strict=True):
                if len(row) != 4:
                    raise BackupError("invalid checkpoint inventory row")
                path, digest, kind, raw_size = row
                size = int(raw_size)
                safe_entry(path, digest, kind, size)
                encoded = canonical({"path": path, "sha256": digest, "class": kind, "bytes": size})
                if entries >= MAX_ROWS or rows.tell() + len(encoded) > MAX_INVENTORY:
                    raise BackupError("checkpoint inventory exceeds configured bound")
                if previous and path <= previous:
                    raise BackupError("checkpoint inventory has duplicate or unordered paths")
                previous = path
                if not index.execute("""
                    INSERT INTO required VALUES (?, ?, ?) ON CONFLICT(digest) DO UPDATE SET bytes = excluded.bytes
                    WHERE required.bytes = excluded.bytes
                    """, (digest, path, size)).rowcount:
                    raise BackupError("conflicting sizes for checkpoint media digest")
                inventory_hash.update(encoded)
                rows.write(encoded)
                entries += 1
            index.commit()
            scrub = self.scrub_batch(index) if self.posix else {}
            scrubbed = len(scrub)
            scrubbed_bytes = sum(size for _parts, size in scrub.values())
            copied = self.verify_batch(index, scrub) if scrub else 0
            copied += self.verify_required(index)
            metadata.update({"inventorySha256": inventory_hash.hexdigest(), "entries": entries})
            manifest.write(canonical(metadata))
            rows.seek(0)
            shutil.copyfileobj(rows, manifest, BLOCK)
            size = manifest.tell()
            manifest.seek(0)
            digest = hashlib.file_digest(manifest, "sha256").hexdigest()
            manifest.seek(0)
            key = manifest_key(metadata["id"])
            self.upload_manifest(manifest, key, size)
            self.copy_from_repo(key, digest, size)
        return {"status": "verified", "digest": digest, "bytes": size, "entries": entries, "copied": copied,
                "repositoryId": metadata["repositoryId"], "rcloneCalls": self.rclone_calls,
                "scrubbed": scrubbed, "scrubbedBytes": scrubbed_bytes}

    @contextmanager
    def verification_index(self):
        if not self.posix:
            # S3's current-object listing has no guaranteed per-write identity.
            # Keep the listing and readback evidence only for this checkpoint.
            with closing(sqlite3.connect("")) as index:
                yield index
            return

        path = REPOSITORY / "media" / INDEX_NAME
        if path.exists():
            with closing(sqlite3.connect(path)) as index:
                try:
                    healthy = index.execute("PRAGMA integrity_check(1)").fetchone() == ("ok",)
                except sqlite3.DatabaseError as error:
                    if not index_corruption(error):
                        raise
                    healthy = False
                if healthy:
                    yield index
                    return
        quarantine_index(path)
        with closing(sqlite3.connect(path)) as index:
            yield index

    def scrub_batch(self, index):
        batch = {}
        total = 0
        with closing(index.execute("""
            SELECT r.digest, r.path, r.bytes FROM required r
            JOIN listed l USING (digest, bytes) JOIN verified v USING (encrypted, bytes, stamp)
            ORDER BY v.checked_at, v.encrypted LIMIT ?
            """, (BATCH_FILES,))) as candidates:
            for digest, path, size in candidates:
                # A single oversized object still gets a turn when it is oldest.
                if batch and total + size > SCRUB_BYTES:
                    break
                batch[digest] = (path.split("/"), size)
                total += size
        return batch

    def verify_required(self, index):
        batch = {}
        total = 0
        copied = 0
        for digest, path, size in index.execute("SELECT digest, path, bytes FROM required ORDER BY digest"):
            if index.execute("""
                SELECT 1 FROM verified JOIN listed l USING (encrypted, bytes, stamp)
                WHERE l.digest = ? AND l.bytes = ?
                """, (digest, size)).fetchone() is not None:
                continue
            if batch and (total + size > BATCH_BYTES or len(batch) >= BATCH_FILES):
                copied += self.verify_batch(index, batch)
                batch.clear()
                total = 0
            batch[digest] = (path.split("/"), size)
            total += size
        if batch:
            copied += self.verify_batch(index, batch)
        return copied


def write_selection(root, sizes):
    selection = root / "objects.txt"
    with selection.open("w", encoding="ascii") as stream:
        for digest in sizes:
            stream.write(object_key(digest) + "\n")
    return selection


def deadline(_number, _frame):
    raise BackupError("media checkpoint exceeded its deadline")


def serve_media(sock, config, repository_id):
    sock.settimeout(240)
    signal.signal(signal.SIGALRM, deadline)
    signal.alarm(240)
    try:
        with sock.makefile("rb") as incoming:
            header = incoming.readline(MAX_HEADER)
            if not header.endswith(b"\n"):
                raise BackupError("invalid checkpoint request")
            metadata = json.loads(header)
            manifest_key(metadata["id"])
            metadata["repositoryId"] = repository_id
            with tempfile.TemporaryFile(mode="w+t", encoding="ascii", newline="") as inventory:
                length = 0
                while line := incoming.readline(512):
                    length += len(line)
                    if length > MAX_INVENTORY or not line.endswith(b"\n"):
                        raise BackupError("checkpoint inventory exceeds input bound")
                    inventory.write(line.decode("ascii"))
                inventory.seek(0)
                result = MediaRepository(config).publish(metadata, inventory)
        sock.sendall(canonical(result))
    except (BackupError, OSError, ValueError, KeyError, csv.Error, sqlite3.Error, subprocess.SubprocessError):
        sock.sendall(canonical({"status": "failed"}))
    finally:
        signal.alarm(0)
