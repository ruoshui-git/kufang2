"""Read and verify reviewed uploads inputs without executing package members."""

from __future__ import annotations

import csv
import io
import re
import stat
import zipfile
from bz2 import BZ2Decompressor
from collections.abc import Iterator
from copy import copy
from dataclasses import dataclass, field
from hashlib import file_digest, sha256
from pathlib import Path, PurePosixPath
from typing import Any
from zlib import crc32
from zoneinfo import ZoneInfo

from .model import (
    MAX_BODY,
    InputError,
    Object,
    array,
    canonical,
    digest,
    file_sha,
    instant,
    object_,
    parse,
    records,
    sha,
    string,
)

MEDIA = {
    ".jpg": "image/jpeg",
    ".jpeg": "image/jpeg",
    ".png": "image/png",
    ".webp": "image/webp",
    ".pdf": "application/pdf",
}
BATCH_FILES = (
    "notes_file",
    "existing_item_updates_file",
    "opening_corrections_file",
    "movements_file",
)
REVIEW_FILES = (
    "prep.json",
    "build.json",
    "decisions.json",
    "covers.json",
    "review/reviews.json",
    "review_responses.json",
    "decisions.sources.json",
)
REGISTER_COLUMNS = {
    "房间",
    "状态",
    "批次",
    "Item 编号",
    "线上数量(本房间)",
    "单位(线上)",
    "entry_id",
}


def relative(value: Any) -> str:
    name = string(value, "logical path")
    path = PurePosixPath(name)
    if (
        not path.parts
        or path.is_absolute()
        or ".." in path.parts
        or path.as_posix() != name
        or "\\" in name
    ):
        raise InputError("expected a normalized relative logical path")
    if any(part in {"credentials", "backups"} for part in path.parts):
        raise InputError("protected path is not a source member")
    return name


def child(root: Path, name: Any) -> Path:
    path = root
    for part in PurePosixPath(relative(name)).parts:
        path /= part
        if path.is_symlink():
            raise InputError("unexpected symlink in reviewed inputs")
    return path


def read_limited(path: Path, limit: int = MAX_BODY) -> bytes:
    with path.open("rb") as handle:
        data = handle.read(limit + 1)
    if len(data) > limit:
        raise InputError("input exceeds the supported per-file byte limit", "LIMIT")
    return data


def zip_read(path: Path, member: str, limit: int = MAX_BODY) -> bytes:
    with zipfile.ZipFile(path) as archive:
        entry = archive.getinfo(member)
        if entry.file_size > limit or entry.flag_bits & 1:
            raise InputError(
                "archive member exceeds the limit or is encrypted", "LIMIT"
            )
        if entry.compress_type == zipfile.ZIP_BZIP2:
            return b"".join(bzip2_member(archive, entry))
        with archive.open(entry) as handle:
            data = handle.read(limit + 1)
    if len(data) > limit:
        raise InputError("archive member exceeds the byte limit", "LIMIT")
    return data


def bzip2_member(archive: zipfile.ZipFile, entry: zipfile.ZipInfo) -> Iterator[bytes]:
    # Use ZipFile's local name and overlap checks while reading the compressed
    # bytes. ZipExtFile's BZIP2 path does not bound the decompressor output.
    raw = copy(entry)
    raw.compress_type = zipfile.ZIP_STORED
    raw.file_size = entry.compress_size
    raw.CRC = None
    decoder = BZ2Decompressor()
    size = checksum = 0
    chunk_limit = 64 * 1024
    invalid = "invalid BZIP2 archive member"
    try:
        with archive.open(raw) as stream:
            while not decoder.eof:
                compressed = stream.read(chunk_limit) if decoder.needs_input else b""
                if decoder.needs_input and not compressed:
                    raise InputError(invalid, "INVALID_ARCHIVE")
                data = decoder.decompress(
                    compressed, max_length=min(chunk_limit, entry.file_size - size + 1)
                )
                size += len(data)
                if size > entry.file_size:
                    raise InputError(invalid, "INVALID_ARCHIVE")
                checksum = crc32(data, checksum)
                yield data
            if (
                size != entry.file_size
                or checksum != entry.CRC
                or decoder.unused_data
                or stream.read(1)
            ):
                raise InputError(invalid, "INVALID_ARCHIVE")
    except (OSError, zipfile.BadZipFile) as error:
        raise InputError(invalid, "INVALID_ARCHIVE") from error


@dataclass(frozen=True)
class Blob:
    path: Path
    member: str | None = None

    def read(self) -> bytes:
        return (
            read_limited(self.path)
            if self.member is None
            else zip_read(self.path, self.member)
        )

    def hash(self) -> str:
        if self.member is None:
            return file_sha(self.path)
        with zipfile.ZipFile(self.path) as archive:
            entry = archive.getinfo(self.member)
            if entry.compress_type == zipfile.ZIP_BZIP2:
                result = sha256()
                for chunk in bzip2_member(archive, entry):
                    result.update(chunk)
                return result.hexdigest()
            with archive.open(entry) as handle:
                return file_digest(handle, "sha256").hexdigest()

    def descriptor(self) -> Object:
        return {"path": str(self.path.absolute()), "member": self.member}

    @classmethod
    def from_descriptor(cls, value: Any) -> Blob:
        row = object_(value, "evidence file")
        member = row.get("member")
        return cls(
            Path(string(row.get("path"), "evidence path")),
            relative(member) if member is not None else None,
        )


def tree_hash(members: dict[str, str]) -> str:
    # The legacy importer sorts complete digest-first lines.
    return sha(
        "".join(
            sorted(f"{value}  {name}\n" for name, value in members.items())
        ).encode()
    )


@dataclass
class Package:
    files: dict[str, Blob]
    members: dict[str, str]
    digest: str
    media: dict[str, Object]

    def data(self, name: str, default: Any = None) -> Any:
        return parse(self.bytes(name)) if name in self.files else default

    def bytes(self, name: str) -> bytes:
        data = self.files[name].read()
        if sha(data) != self.members[name]:
            raise InputError("package member changed after verification")
        return data

    def fixture(self, name: str, *, optional: bool = False) -> list[Object]:
        path = f"fixtures/{name}.json"
        if not optional and path not in self.files:
            raise InputError(f"missing {path}")
        return records(self.data(path, []), path)


def directory_files(root: Path) -> dict[str, Blob]:
    files = {}
    for path in root.rglob("*"):
        name = relative(path.relative_to(root).as_posix())
        if path.is_symlink():
            raise InputError("unexpected symlink in package")
        if path.is_file():
            files[name] = Blob(path)
        elif not path.is_dir():
            raise InputError("unsupported package member type")
    return files


def archive_files(path: Path) -> dict[str, Blob]:
    files: dict[str, Blob] = {}
    roots: set[str] = set()
    seen: set[str] = set()
    with zipfile.ZipFile(path) as archive:
        for entry in archive.infolist():
            name = relative(entry.filename.removesuffix("/"))
            if name in seen or stat.S_ISLNK(entry.external_attr >> 16):
                raise InputError("duplicate or symbolic archive member")
            seen.add(name)
            root, separator, key = name.partition("/")
            roots.add(root)
            if not entry.is_dir():
                if not separator:
                    raise InputError("legacy ZIP requires one package directory")
                files[key] = Blob(path, entry.filename)
    if len(roots) != 1:
        raise InputError("legacy ZIP requires one package directory")
    return files


def build_package(files: dict[str, Blob], photo_store: Path | None) -> Package:
    index_path = "fixtures/media_index.json"
    if index_path not in files:
        raise InputError(f"missing {index_path}")
    index_bytes = files[index_path].read()
    media: dict[str, Object] = {}
    media_members: dict[str, str] = {}
    for row in records(parse(index_bytes), "media index"):
        photo_id = string(row.get("photo_id"), "media ID")
        name = relative(row.get("path"))
        value = digest(row.get("sha256"), "media digest")
        if (
            photo_id in media
            or not name.startswith("media/")
            or media_members.get(name, value) != value
        ):
            raise InputError("duplicate media ID or conflicting indexed member")
        media[photo_id], media_members[name] = row, value
        if name not in files and photo_store is not None:
            ext = PurePosixPath(name).suffix.lower()
            files[name] = Blob(child(photo_store, f"media/{value[:2]}/{value}{ext}"))
        if name not in files or not files[name].path.is_file():
            raise InputError("indexed media bytes are missing", "MISSING_EVIDENCE")
    members = {name: blob.hash() for name, blob in files.items()}
    if members[index_path] != sha(index_bytes) or any(
        members[name] != value for name, value in media_members.items()
    ):
        raise InputError("package media hash mismatch")
    result = Package(files, members, tree_hash(members), media)
    manifest = object_(result.data("00_manifest.json"), "package manifest")
    if (
        type(manifest.get("schema_version")) is not int
        or manifest["schema_version"] != 2
    ):
        raise InputError("unsupported uploads package schema version")
    string(manifest.get("package_id"), "package ID")
    return result


def load_package(
    batch: Path, config: Object, photo_store: Path | None
) -> tuple[Package, tuple[Path, str] | None]:
    location = child(batch, config.get("package"))
    expected = digest(
        str(config.get("package_sha256", "")).lower(), "configured package digest"
    )
    if location.is_dir():
        package = build_package(directory_files(location), photo_store)
        if package.digest != expected:
            raise InputError("configured package tree digest mismatch")
        return package, None
    if location.is_file():
        if file_sha(location) != expected:
            raise InputError("legacy ZIP digest mismatch")
        package = build_package(archive_files(location), photo_store)
        if file_sha(location) != expected:
            raise InputError("legacy ZIP changed during verification")
        return package, None

    matches = []
    if location.suffix.lower() == ".zip":
        for candidate in sorted(child(batch, "package").glob("*.conversion.json")):
            record_path = child(batch, candidate.relative_to(batch).as_posix())
            record_bytes = read_limited(record_path)
            record = object_(parse(record_bytes), "conversion record")
            if (
                record.get("zip_name") == location.name
                and record.get("zip_sha256") == expected
            ):
                matches.append((record_path, record, sha(record_bytes)))
    if len(matches) != 1:
        raise InputError("missing or ambiguous reviewed package conversion")
    record_path, record, record_digest = matches[0]
    root = child(
        batch,
        record_path.relative_to(batch).as_posix().removesuffix(".conversion.json"),
    )
    if not root.is_dir():
        raise InputError("converted package directory is missing")
    package = build_package(directory_files(root), photo_store)
    if (
        package.members != record.get("members")
        or package.digest != record.get("tree_sha256")
        or file_sha(record_path) != record_digest
    ):
        raise InputError("converted package differs from its reviewed record")
    return package, (record_path, record_digest)


@dataclass
class Inputs:
    batch_ref: str
    config: Object
    package: Package
    mapping: Object
    register: list[dict[str, str]]
    photo_store: Path | None
    extras: dict[str, Any]
    manifest: dict[str, str] = field(default_factory=dict)

    @property
    def batch_digest(self) -> str:
        return sha(
            canonical(
                [
                    {"path": name, "sha256": value}
                    for name, value in sorted(self.manifest.items())
                ]
            )
        )

    def approved_at(self) -> str | None:
        date, time = self.config.get("posting_date"), self.config.get("posting_time")
        reviewed = self.mapping.get("siteOffset")
        if date is None and time is None and reviewed is None:
            return None
        if not isinstance(reviewed, str) or not re.fullmatch(
            r"[+-][0-9]{2}:[0-9]{2}", reviewed
        ):
            raise InputError("mapping siteOffset must select the reviewed local offset")
        result = instant(
            f"{string(date, 'batch posting date')}T{string(time, 'batch posting time')}{reviewed}"
        )
        from datetime import datetime

        local = datetime.fromisoformat(result).astimezone(ZoneInfo("America/New_York"))
        if local.isoformat(timespec="microseconds") != datetime.fromisoformat(
            f"{date}T{time}{reviewed}"
        ).isoformat(timespec="microseconds"):
            raise InputError("reviewed posting time/offset does not exist at the site")
        return result


def register_rows(data: bytes) -> list[dict[str, str]]:
    reader = csv.DictReader(
        io.StringIO(data.decode("utf-8-sig"), newline=""), strict=True
    )
    columns = reader.fieldnames or []
    if not REGISTER_COLUMNS <= set(columns) or len(set(columns)) != len(columns):
        raise InputError("invalid uploads register CSV header")
    result = []
    for row in reader:
        if None in row or None in row.values():
            raise InputError("ragged uploads register CSV row")
        result.append(row)
    return result


def load_inputs(
    batch: Path, register: Path, mapping: Path, photo_store: Path | None
) -> Inputs:
    manifest: dict[str, str] = {}

    def retain(logical: str, path: Path) -> bytes:
        data = path.read_bytes()
        manifest[logical] = sha(data)
        return data

    config = object_(
        parse(retain("batch/batch.json", child(batch, "batch.json"))), "batch.json"
    )
    reviewed = object_(
        parse(retain("review/mapping.json", mapping)), "reviewed mapping"
    )
    rows = register_rows(retain("review/register.csv", register))
    package, conversion = load_package(batch, config, photo_store)
    if conversion is not None:
        record, record_digest = conversion
        manifest[f"batch/{record.relative_to(batch).as_posix()}"] = record_digest
    extras: dict[str, Any] = {}
    for key in BATCH_FILES:
        if name := config.get(key):
            extras[key] = parse(retain(f"batch/{relative(name)}", child(batch, name)))
    additional = {
        relative(name) for name in array(reviewed.get("batchInputs", []), "batchInputs")
    }
    for name in set(REVIEW_FILES) | additional:
        path = child(batch, name)
        if path.is_file() or name in additional:
            data = retain(f"batch/{name}", path)
            if name == "prep.json":
                extras["prep"] = object_(parse(data), "Capture preparation")
    batch_ref = string(reviewed.get("batchRef", batch.name), "batch reference")
    return Inputs(
        batch_ref, config, package, reviewed, rows, photo_store, extras, manifest
    )


def original(store: Path | None, value: str) -> tuple[Blob, str]:
    if store is not None:
        paths = sorted(child(store, f"originals/{value[:2]}").glob(f"{value}.*"))
        for path in paths:
            local = child(store, path.relative_to(store).as_posix())
            if path.suffix.lower() in MEDIA and file_sha(local) == value:
                return Blob(local), path.suffix.lower()
    raise InputError(
        "reviewed Capture original is missing or unverified", "MISSING_EVIDENCE"
    )
