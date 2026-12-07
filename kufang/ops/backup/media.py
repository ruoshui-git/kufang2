"""Stream bounded, content-addressed objects and manifests through rclone crypt."""

import csv
from contextlib import closing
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
BATCH_OPTIONS = ("--transfers", "2", "--checkers", "2", "--buffer-size", "1Mi", "--retries", "1",
                 "--s3-upload-concurrency", "1")
PENDING_OBJECTS = "media:pending/object-batch"
CRYPT_PATH = re.compile(r"[0-9a-v]{26}/[0-9a-v]{26}/[0-9a-v]{128}\Z")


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


class MediaRepository:
    def __init__(self, config):
        self.config = config
        self.posix = "type = local\n" in config.read_text()
        self.rclone_calls = 0

    def run(self, action, *args, **kwargs):
        self.rclone_calls += 1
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

    def upload(self, reader, key, size, *, immutable=False):
        remote = f"media:{key}"
        if self.posix:
            pending = f"media:pending/{uuid.uuid4()}"
            try:
                result = self.run("rcat", pending, "--size", str(size), stdin=reader)
                if result.returncode != 0:
                    raise BackupError("media write failed")
                sync_repository()
                option = ["--immutable"] if immutable else []
                if self.run("moveto", pending, remote, *option).returncode != 0:
                    raise BackupError("media publication failed")
                sync_repository()
            finally:
                self.run("deletefile", pending)
        else:
            # The publisher holds the repository lock across the existence check
            # and upload. A failed lookup must never permit a manifest write.
            if immutable and self.stat(key) is not None:
                raise BackupError("checkpoint manifest already exists")
            if self.run("rcat", remote, "--size", str(size), stdin=reader).returncode != 0:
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

    def object_stamp(self, item, encrypted):
        if not self.posix:
            # LastModified comes from the S3 listing, without a HEAD per object.
            return item["ModTime"]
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
                stamp = self.object_stamp(item, encrypted)
                if stamp:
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
        if self.posix:
            result = self.run("purge", PENDING_OBJECTS, "--retries", "1")
            if result.returncode not in (0, 3, 4):
                raise BackupError("could not clear interrupted media staging")
        destination = PENDING_OBJECTS if self.posix else "media:objects"
        if self.run("copy", str(source / "objects"), destination, "--ignore-times", "--no-traverse",
                    *BATCH_OPTIONS).returncode:
            raise BackupError("media write failed")
        if self.posix:
            sync_repository()
            if self.run("move", PENDING_OBJECTS, "media:objects", "--ignore-times", "--no-traverse",
                        *BATCH_OPTIONS).returncode:
                raise BackupError("media publication failed")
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
                        INSERT OR REPLACE INTO verified SELECT encrypted, bytes, stamp
                        FROM listed WHERE digest = ?
                        """, (digest,))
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
            index.executemany("INSERT OR REPLACE INTO verified VALUES (?, ?, ?)",
                              ((encrypted, size, stamp) for size, encrypted, stamp in identities.values()))
            index.executemany("INSERT OR REPLACE INTO listed VALUES (?, ?, ?, ?)",
                              ((digest, *identity) for digest, identity in identities.items()))
            index.commit()
            return len(entries)

    def publish(self, metadata, inventory):
        lock = directory_fd(REPOSITORY / "media", [])
        try:
            fcntl.flock(lock, fcntl.LOCK_EX)
            return self.publish_locked(metadata, inventory)
        finally:
            os.close(lock)

    def publish_locked(self, metadata, inventory):
        entries = 0
        copied = 0
        previous = None
        inventory_hash = hashlib.sha256()
        batch = {}
        batch_bytes = 0
        with (closing(sqlite3.connect(REPOSITORY / "media" / "verified-objects.sqlite3")) as index,
              tempfile.TemporaryFile() as rows, tempfile.TemporaryFile() as manifest):
            # Scope evidence to the repository identity and the actual crypt
            # configuration. A changed target or key starts with no evidence.
            namespace = hashlib.sha256(self.config.read_bytes() + metadata["repositoryId"].encode()).hexdigest()
            index.execute("PRAGMA synchronous = FULL")
            index.execute("CREATE TABLE IF NOT EXISTS scope (namespace TEXT PRIMARY KEY)")
            # Persist only opaque crypt names, not the plaintext inventory keys.
            index.execute("CREATE TABLE IF NOT EXISTS verified (encrypted TEXT PRIMARY KEY, bytes INT, stamp TEXT)")
            if index.execute("SELECT 1 FROM scope WHERE namespace = ?", (namespace,)).fetchone() is None:
                index.execute("DELETE FROM verified")
                index.execute("DELETE FROM scope")
                index.execute("INSERT INTO scope VALUES (?)", (namespace,))
                index.commit()
            index.execute("CREATE TEMP TABLE listed (digest TEXT PRIMARY KEY, bytes INT, encrypted TEXT UNIQUE, stamp TEXT)")
            index.executemany("INSERT INTO listed VALUES (?, ?, ?, ?)", self.list_objects())
            index.execute("DELETE FROM verified WHERE encrypted NOT IN (SELECT encrypted FROM listed)")
            index.commit()
            for row in csv.reader(inventory, strict=True):
                if len(row) != 4:
                    raise BackupError("invalid checkpoint inventory row")
                path, digest, kind, raw_size = row
                size = int(raw_size)
                parts = safe_entry(path, digest, kind, size)
                encoded = canonical({"path": path, "sha256": digest, "class": kind, "bytes": size})
                if entries >= MAX_ROWS or rows.tell() + len(encoded) > MAX_INVENTORY:
                    raise BackupError("checkpoint inventory exceeds configured bound")
                if previous and path <= previous:
                    raise BackupError("checkpoint inventory has duplicate or unordered paths")
                previous = path
                if batch_bytes + size > BATCH_BYTES or len(batch) >= BATCH_FILES:
                    copied += self.verify_batch(index, batch)
                    batch.clear()
                    batch_bytes = 0
                if digest in batch:
                    if batch[digest][1] != size:
                        raise BackupError("conflicting sizes for checkpoint media digest")
                elif index.execute("""
                    SELECT 1 FROM verified JOIN listed l USING (encrypted, bytes, stamp)
                    WHERE l.digest = ? AND l.bytes = ?
                    """, (digest, size)).fetchone() is None:
                    batch[digest] = (parts, size)
                    batch_bytes += size
                inventory_hash.update(encoded)
                rows.write(encoded)
                entries += 1
            if batch:
                copied += self.verify_batch(index, batch)
            metadata.update({"inventorySha256": inventory_hash.hexdigest(), "entries": entries})
            manifest.write(canonical(metadata))
            rows.seek(0)
            shutil.copyfileobj(rows, manifest, BLOCK)
            size = manifest.tell()
            manifest.seek(0)
            digest = hashlib.file_digest(manifest, "sha256").hexdigest()
            manifest.seek(0)
            key = manifest_key(metadata["id"])
            self.upload(manifest, key, size, immutable=True)
            self.copy_from_repo(key, digest, size)
        return {"status": "verified", "digest": digest, "bytes": size, "entries": entries, "copied": copied,
                "repositoryId": metadata["repositoryId"], "rcloneCalls": self.rclone_calls}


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
