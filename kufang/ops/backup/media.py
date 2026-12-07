"""Stream bounded, content-addressed objects and manifests through rclone crypt."""

import csv
import ctypes
import fcntl
import hashlib
import json
import os
import shutil
import signal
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


def rclone(config, action, *args, **kwargs):
    return subprocess.run(
        ["rclone", "--config", str(config), "--log-level", "ERROR", "--contimeout", "5s",
         "--timeout", "30s", "--low-level-retries", "1", action, *args],
        stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=120, check=False, **kwargs,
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

    def stat(self, key, *, strict):
        """Return the object's stat, or None when rclone reports it missing.

        rclone 1.60.1 exits 3 for a missing local or crypt object and 4 for a
        missing file; a backend may instead print null or nothing with exit 0.
        With strict, any other failure raises instead of reading as missing.
        """
        found = rclone(self.config, "lsjson", "--stat", f"media:{key}")
        output = (found.stdout or b"").strip()
        if found.returncode in (3, 4) or (found.returncode == 0 and output in (b"", b"null")):
            return None
        try:
            if found.returncode != 0:
                raise ValueError(found.returncode)
            stat = json.loads(output)
            if not isinstance(stat, dict):
                raise ValueError("stat is not an object")
            return stat
        except ValueError:
            if strict:
                raise BackupError("could not check repository object") from None
            return None

    def upload(self, reader, key, size, *, immutable=False):
        remote = f"media:{key}"
        if self.posix:
            pending = f"media:pending/{uuid.uuid4()}"
            try:
                result = rclone(self.config, "rcat", pending, "--size", str(size), stdin=reader)
                if result.returncode != 0:
                    raise BackupError("media write failed")
                sync_repository()
                option = ["--immutable"] if immutable else []
                if rclone(self.config, "moveto", pending, remote, *option).returncode != 0:
                    raise BackupError("media publication failed")
                sync_repository()
            finally:
                rclone(self.config, "deletefile", pending)
        elif immutable:
            # Broker requests fork. Serialize the remote existence check and
            # upload on the shared repository directory, including for S3.
            lock = directory_fd(REPOSITORY / "media", [])
            try:
                fcntl.flock(lock, fcntl.LOCK_EX)
                # A failed lookup must not permit a write.
                if self.stat(key, strict=True) is not None:
                    raise BackupError("checkpoint manifest already exists")
                if rclone(self.config, "rcat", remote, "--size", str(size), stdin=reader).returncode != 0:
                    raise BackupError("media write failed")
            finally:
                os.close(lock)
        elif rclone(self.config, "rcat", remote, "--size", str(size), stdin=reader).returncode != 0:
            raise BackupError("media write failed")

    def copy_from_repo(self, key, digest, size, output=None):
        with tempfile.TemporaryFile() as remote:
            # rclone itself is deadline-bounded and the input is independently
            # limited to the expected amount before computing the digest.
            result = subprocess.run(
                ["rclone", "--config", str(self.config), "--log-level", "ERROR", "--contimeout", "5s",
                 "--timeout", "30s", "--low-level-retries", "1", "cat", f"media:{key}",
                 "--count", str(size + 1)],
                stdout=remote, stderr=subprocess.DEVNULL, timeout=120, check=False,
            )
            if result.returncode:
                raise BackupError("required recovery object is unavailable")
            remote.seek(0)
            verified(remote, digest, size, output)

    def copy_from_live(self, path, digest, kind, size):
        parts = safe_entry(path, digest, kind, size)
        key = object_key(digest)
        # A missing or unreadable stat copies again; readback still verifies the bytes.
        existing = self.stat(key, strict=False)
        if existing is not None and existing.get("Size") == size:
            try:
                self.copy_from_repo(key, digest, size)
                return False
            except BackupError:
                # A prior attempt may have stopped after the write and before
                # readback, or an existing repository object may be damaged.
                pass
        with source_file(SOURCE, parts) as source:
            verified(source, digest, size)
            source.seek(0)
            self.upload(source, key, size)
        self.copy_from_repo(key, digest, size)
        return True

    def publish(self, metadata, inventory):
        entries = 0
        copied = 0
        previous = None
        inventory_hash = hashlib.sha256()
        with tempfile.TemporaryFile() as rows, tempfile.TemporaryFile() as manifest:
            for row in csv.reader(inventory, strict=True):
                if len(row) != 4:
                    raise BackupError("invalid checkpoint inventory row")
                path, digest, kind, raw_size = row
                size = int(raw_size)
                if entries >= MAX_ROWS or rows.tell() >= MAX_INVENTORY:
                    raise BackupError("checkpoint inventory exceeds configured bound")
                if previous and path <= previous:
                    raise BackupError("checkpoint inventory has duplicate or unordered paths")
                previous = path
                copied += self.copy_from_live(path, digest, kind, size)
                encoded = canonical({"path": path, "sha256": digest, "class": kind, "bytes": size})
                inventory_hash.update(encoded)
                rows.write(encoded)
                entries += 1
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
                "repositoryId": metadata["repositoryId"]}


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
    except (BackupError, OSError, ValueError, KeyError, subprocess.SubprocessError):
        sock.sendall(canonical({"status": "failed"}))
    finally:
        signal.alarm(0)
