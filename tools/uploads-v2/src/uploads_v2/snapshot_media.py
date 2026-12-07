"""Find exact local originals for a current-state seed."""

import hashlib
import re
import stat
import struct
import zipfile
from collections import defaultdict
from copy import copy
from dataclasses import dataclass
from pathlib import Path
from typing import BinaryIO
from zipfile import ZIP_BZIP2, ZIP_DEFLATED, ZIP_STORED, BadZipFile, ZipFile
from zlib import error as DeflateError

from .model import MAX_BODY, InputError, Object, boolean, object_, records, sha
from .snapshot_inputs import SnapshotInputs, local_input, require, text_fields
from .source import MEDIA, Blob, bzip2_member, child, relative

MEDIA_SUFFIXES = MEDIA.keys() | {
    ".heic",
    ".heif",
    ".avif",
    ".gif",
    ".tif",
    ".tiff",
    ".bmp",
}
MAX_ARCHIVE_BYTES = 4 * 1024**3
MAX_ARCHIVE_EXPANDED_BYTES = 4 * 1024**3
MAX_ARCHIVE_MEMBERS = 20_000
MAX_ARCHIVE_DIRECTORY_BYTES = 8 * 1024**2
HASH = re.compile(r"(?:[0-9a-f]{32}|[0-9a-f]{64})", re.IGNORECASE)
ARCHIVE_ERRORS = (
    BadZipFile,
    DeflateError,
    EOFError,
    NotImplementedError,
    RuntimeError,
    struct.error,
)
ZIP_LOCAL_HEADER = struct.Struct("<4s5H3I2H")


@dataclass(frozen=True)
class Asset:
    blob: Blob
    digest: str
    size: int
    suffix: str
    md5: str

    def content(self) -> bytes:
        try:
            data = self.blob.read()
        except (*ARCHIVE_ERRORS, KeyError) as exc:
            raise InputError(
                "could not read the reviewed archive member", "INVALID_ARCHIVE"
            ) from exc
        require(
            len(data) == self.size and sha(data) == self.digest,
            "source media changed during snapshot preparation",
        )
        return data


def fingerprints(stream: BinaryIO, limit: int | None = None) -> tuple[str, str, int]:
    legacy = hashlib.md5(usedforsecurity=False)
    current = hashlib.sha256()
    size = 0
    while chunk := stream.read(
        1024 * 1024 if limit is None else min(1024 * 1024, limit - size + 1)
    ):
        size += len(chunk)
        if limit is not None and size > limit:
            raise InputError("media exceeds its supported byte limit", "LIMIT")
        legacy.update(chunk)
        current.update(chunk)
    return legacy.hexdigest(), current.hexdigest(), size


@dataclass
class ArchiveBudget:
    compressed: int = 0
    expanded: int = 0
    members: int = 0

    def checked_directory(self, source: BinaryIO) -> BinaryIO:
        # Read the ZIP/ZIP64 end record before ZipFile loads the full directory.
        end = zipfile._EndRecData(source)
        if end is None:
            raise InputError(
                "media archive has no central directory", "INVALID_ARCHIVE"
            )
        if (
            end[zipfile._ECD_SIZE] > MAX_ARCHIVE_DIRECTORY_BYTES
            or self.members + end[zipfile._ECD_ENTRIES_TOTAL] > MAX_ARCHIVE_MEMBERS
        ):
            raise InputError(
                "media archives exceed the directory or member limit", "LIMIT"
            )
        return source

    def scan(self, path: Path):
        self.compressed += path.stat().st_size
        if self.compressed > MAX_ARCHIVE_BYTES:
            raise InputError(
                "media archives exceed the total archive byte limit", "LIMIT"
            )
        try:
            with (
                path.open("rb") as source,
                ZipFile(self.checked_directory(source)) as archive,
            ):
                infos = archive.infolist()
                self.members += len(infos)
                if self.members > MAX_ARCHIVE_MEMBERS:
                    raise InputError(
                        "media archives exceed the member count limit", "LIMIT"
                    )
                selected = {}
                for info in infos:
                    suffix = Path(info.filename).suffix.lower()
                    if (
                        info.is_dir()
                        or suffix not in MEDIA_SUFFIXES
                        or stat.S_ISLNK(info.external_attr >> 16)
                    ):
                        continue
                    relative(info.filename)
                    if (
                        info.flag_bits & 1
                        or info.compress_type
                        not in (ZIP_STORED, ZIP_DEFLATED, ZIP_BZIP2)
                        or info.filename in selected
                    ):
                        raise InputError(
                            "media archive member is encrypted, duplicated or uses unsupported compression",
                            "INVALID_ARCHIVE",
                        )
                    if info.file_size > MAX_BODY:
                        raise InputError(
                            "media archive member exceeds the asset byte limit", "LIMIT"
                        )
                    # Check the local header too. The ZIP reader uses the
                    # central directory's flag to decide whether to decrypt.
                    archive.fp.seek(info.header_offset)
                    header = archive.fp.read(ZIP_LOCAL_HEADER.size)
                    if len(header) != ZIP_LOCAL_HEADER.size:
                        raise InputError(
                            "media archive member header is truncated",
                            "INVALID_ARCHIVE",
                        )
                    signature, _, flags, method, _, _, _, _, declared, _, _ = (
                        ZIP_LOCAL_HEADER.unpack(header)
                    )
                    if (
                        signature != b"PK\x03\x04"
                        or flags & 1
                        or method != info.compress_type
                    ):
                        raise InputError(
                            "media archive member header is invalid or encrypted",
                            "INVALID_ARCHIVE",
                        )
                    if declared not in (0, 0xFFFFFFFF, info.file_size):
                        raise InputError(
                            "media archive member size declarations disagree",
                            "INVALID_ARCHIVE",
                        )
                    self.expanded += info.file_size
                    if self.expanded > MAX_ARCHIVE_EXPANDED_BYTES:
                        raise InputError(
                            "media archives exceed the total expanded byte limit",
                            "LIMIT",
                        )
                    selected[info.filename] = (info, suffix)
                for info, suffix in selected.values():
                    if info.compress_type == ZIP_BZIP2:
                        legacy = hashlib.md5(usedforsecurity=False)
                        current = hashlib.sha256()
                        for chunk in bzip2_member(archive, info):
                            legacy.update(chunk)
                            current.update(chunk)
                        yield (
                            Blob(path, info.filename),
                            suffix,
                            (
                                legacy.hexdigest(),
                                current.hexdigest(),
                                info.file_size,
                            ),
                        )
                        continue
                    # ZipExtFile ordinarily truncates to the declared size. Let
                    # it read one extra byte to detect a falsely small header.
                    checked = copy(info)
                    checked.file_size += 1
                    with archive.open(checked) as stream:
                        found = fingerprints(stream, min(checked.file_size, MAX_BODY))
                    if found[2] != info.file_size:
                        raise InputError(
                            "media archive member size disagrees with its declaration",
                            "INVALID_ARCHIVE",
                        )
                    yield Blob(path, info.filename), suffix, found
        except ARCHIVE_ERRORS as exc:
            raise InputError(
                "could not read a media archive member", "INVALID_ARCHIVE"
            ) from exc


def scanned(root: Path, budget: ArchiveBudget):
    for folder, folders, names in root.walk():
        folders[:] = sorted(set(folders) - {"credentials", "backups", ".git"})
        for name in sorted(names):
            path = folder / name
            if path.is_symlink() or not path.is_file():
                continue
            suffix = path.suffix.lower()
            if suffix in MEDIA_SUFFIXES:
                with path.open("rb") as stream:
                    yield Blob(path), suffix, fingerprints(stream)
            elif suffix == ".zip":
                yield from budget.scan(path)


# A file name alone is only a matching hint. Identity is verified by a file URL
# or a content digest (M5R3-01).
STRONG_IDENTITY = frozenset({"file_url", "sha256", "md5"})


def strong(identity: dict[str, str]) -> bool:
    return bool(STRONG_IDENTITY & identity.keys())


def attachment_identity(row: Object) -> dict[str, str]:
    text_fields(
        row,
        "catalog media",
        optional=("name", "file_url", "file_name", "content_hash", "md5", "sha256"),
    )
    identity = {
        key: row[key] for key in ("name", "file_url", "file_name") if row.get(key)
    }
    for key in ("content_hash", "md5", "sha256"):
        if value := row.get(key):
            if (
                not HASH.fullmatch(value)
                or (key == "md5" and len(value) != 32)
                or (key == "sha256" and len(value) != 64)
            ):
                raise InputError(f"catalog media.{key} has an invalid digest")
            kind = "sha256" if len(value) == 64 else "md5"
            require(
                identity.setdefault(kind, value.lower()) == value.lower(),
                "catalog media declares conflicting digests",
            )
    return identity


def cover_identity(item: Object) -> list[dict[str, str] | None]:
    identities = []
    for key in ("image", "cover"):
        if key not in item:
            continue
        value = item[key]
        if value is None or value == "":
            identities.append(None)
        else:
            row = (
                object_(value, "catalog cover")
                if key == "cover" and not isinstance(value, str)
                else {"file_url": value}
            )
            identity = attachment_identity(row)
            if not identity:
                raise InputError("catalog cover requires an attachment identity")
            identities.append(identity)
    return identities


def compare_attachments(
    snapshot: SnapshotInputs,
    rows: list[Object],
    matches: dict[str, dict[str, list[Asset]]],
) -> int:
    by_item = defaultdict(list)
    current_files = defaultdict(list)
    for row in snapshot.catalog_files or ():
        current_files[row["attached_to_name"]].append(row)
    unverified = 0
    for row in rows:
        identity = attachment_identity(row)
        options = matches.get(identity.get("md5") or identity.get("sha256"), {})
        if len(options) == 1:
            value = next(iter(options))
            require(
                identity.setdefault("sha256", value) == value,
                "local original disagrees with the projected attachment digest",
            )
            require(
                identity.setdefault("md5", options[value][0].md5)
                == options[value][0].md5,
                "local original disagrees with the projected attachment digest",
            )
        by_item[row["attached_to_name"]].append(
            (
                identity,
                row["file_url"]
                == snapshot.raw_items[row["attached_to_name"]].get("image"),
            )
        )
    for item, export in sorted(snapshot.items.items()):
        projected = by_item[item]
        cover_url = snapshot.raw_items[item].get("image")
        cover_rows = [i for i, (_, is_cover) in enumerate(projected) if is_cover]
        require(
            len(cover_rows) <= 1, "projection contains multiple records for a cover"
        )
        verified = set()

        def candidates(identity: dict[str, str], role: bool | None) -> list[int]:
            return [
                i
                for i, (raw, is_cover) in enumerate(projected)
                if (role is None or role == is_cover)
                and all(raw.get(key) == value for key, value in identity.items())
            ]

        cover_verified = False
        for cover in cover_identity(export):
            if cover is None:
                require(
                    not cover_url, "projection cover differs from the current catalog"
                )
                cover_verified = True
            else:
                require(
                    bool(cover_rows),
                    "projection cover is missing from the current catalog comparison",
                )
                options = candidates(cover, True)
                require(
                    bool(options), "projection cover differs from the current catalog"
                )
                if strong(cover):
                    cover_verified = True
                    verified.add(options[0])

        # Each current descriptor must agree with a different projected File.
        # Uniquely matched descriptors verify an attachment wherever the export
        # carries the corresponding identity.
        sources = []
        if "attachments" in export:
            sources.append(records(export["attachments"], "catalog attachments"))
        if snapshot.catalog_files is not None:
            sources.append(current_files[item])
        for source in sources:
            choices = []
            cover_roles = []
            for row in source:
                identity = attachment_identity(row)
                role = (
                    boolean(row["is_cover"], "attachment.is_cover")
                    if "is_cover" in row
                    else None
                )
                cover_roles.append(role)
                options = candidates(identity, role)
                require(
                    bool(options),
                    "projection cannot substantiate a current catalog attachment identity",
                )
                if len(options) == 1 and strong(identity):
                    verified.add(options[0])
                    if role is True:
                        cover_verified = True
                choices.append(options)
            if len(cover_roles) == len(projected) and all(
                role is False for role in cover_roles
            ):
                require(
                    not cover_url, "projection cover differs from the current catalog"
                )
                cover_verified = True

            compare_candidates(choices)

        if (projected or cover_url) and (
            len(verified) != len(projected) or not cover_verified
        ):
            unverified += 1
            snapshot.gap(
                "catalog_media_projected_unverified",
                (item,),
                "Current catalog attachment or cover identity is incomplete. Use the reviewed projection's media.",
                disposition="projected, unverified against current",
            )
    return unverified


def compare_candidates(choices: list[list[int]]) -> None:
    """Require a one-to-one assignment for every supplied File descriptor."""
    assigned: dict[int, int] = {}
    matched: dict[int, int] = {}

    for index in sorted(range(len(choices)), key=lambda i: len(choices[i])):
        # Follow alternating edges to an unused candidate, then update the
        # assignments along that path. Each candidate is explored once.
        parent: dict[int, int] = {}
        stack = [(index, iter(choices[index]))]
        while stack:
            descriptor, options = stack[-1]
            candidate = next(options, None)
            if candidate is None:
                stack.pop()
            elif candidate not in parent:
                parent[candidate] = descriptor
                if candidate in assigned:
                    owner = assigned[candidate]
                    stack.append((owner, iter(choices[owner])))
                else:
                    while candidate is not None:
                        descriptor = parent[candidate]
                        assigned[candidate] = descriptor
                        previous = matched.get(descriptor)
                        matched[descriptor] = candidate
                        candidate = previous
                    break
        else:
            require(
                False, "projected attachment identities differ from the current catalog"
            )


class SnapshotMedia:
    def __init__(
        self,
        snapshot: SnapshotInputs,
        store: Path,
        archives: list[Path],
        accept_projected_media: bool,
    ):
        self.snapshot = snapshot
        self.attachments: dict[tuple[str, str, str], Asset] = {}
        self.observations: dict[str, dict[str, Asset]] = defaultdict(dict)
        self.references: dict[str, Asset] = {}
        store = local_input(store)
        require(store.is_dir(), "the private media store directory is missing")
        hashes = set()
        for row in snapshot.attachment_rows:
            text_fields(
                row, "projection attachment", required=("file_url", "file_name")
            )
            identity = attachment_identity(row)
            hashes.update(identity[key] for key in ("md5", "sha256") if key in identity)
        wanted = {
            photo.get("sha256")
            for photo_id in snapshot.photo_owners
            for _, photo in (snapshot.photos[photo_id],)
            if photo_id not in snapshot.conflicting_photos
        }
        matches: dict[str, dict[str, list[Asset]]] = defaultdict(
            lambda: defaultdict(list)
        )
        originals: dict[str, list[Asset]] = defaultdict(list)
        roots = [child(store, label) for label in ("originals", "media", "other")]
        roots.extend(local_input(root) for root in archives)
        budget = ArchiveBudget()
        for root in dict.fromkeys(roots):
            for blob, suffix, (md5, value, size) in scanned(root, budget):
                for fingerprint in {md5, value} & hashes:
                    matches[fingerprint][value].append(
                        Asset(blob, value, size, suffix, md5)
                    )
                if (
                    root == store / "originals"
                    and blob.member is None
                    and blob.path.stem == value
                    and value in wanted
                ):
                    originals[value].append(Asset(blob, value, size, suffix, md5))
        self.unverified_items = compare_attachments(
            snapshot, snapshot.attachment_rows, matches
        )
        if self.unverified_items and not accept_projected_media:
            raise InputError(
                f"Media for {self.unverified_items} catalog items is projected, unverified against current. "
                "Review and acknowledge with --accept-projected-media.",
                "PROJECTED_MEDIA",
            )
        self.map_capture(originals)
        self.map_catalog(matches)

    @staticmethod
    def supported(
        candidates: list[Asset], *, manual: bool | None = None
    ) -> Asset | None:
        return next(
            (
                asset
                for asset in candidates
                if asset.suffix in MEDIA
                and 0 < asset.size <= MAX_BODY
                and (manual is None or (asset.suffix == ".pdf") == manual)
            ),
            None,
        )

    def map_capture(self, originals: dict[str, list[Asset]]) -> None:
        snapshot = self.snapshot
        for photo_id, entries in sorted(snapshot.photo_owners.items()):
            _, photo = snapshot.photos[photo_id]
            rooms = {
                snapshot.observations[entry]["location"]
                for entry in entries
                if entry in snapshot.observations
            }
            room = next(iter(rooms)) if len(rooms) == 1 else None
            if photo_id in snapshot.conflicting_photos:
                snapshot.gap(
                    "capture_photo_owner_ambiguous",
                    (photo_id,),
                    "Conflicting current Capture photo records prevent an authoritative original-owner link.",
                    room,
                )
                continue
            value = photo.get("sha256")
            candidates = originals.get(value, [])
            source = self.supported(candidates)
            if source is None:
                category, reason = (
                    (
                        "capture_original_unsupported",
                        "The original exceeds the intake media type or byte limits.",
                    )
                    if candidates
                    else (
                        "capture_original_bytes_unavailable",
                        "The original is missing from the digest-addressed media store.",
                    )
                )
                snapshot.gap(category, (photo_id,), reason, room, digest=value)
                continue
            for entry in sorted(entries):
                if entry in snapshot.observations:
                    self.observations[entry][photo_id] = source
                else:
                    self.references[source.digest] = source
                    snapshot.gap(
                        "capture_original_without_reviewed_observation_parent",
                        (photo_id, entry),
                        "Retain the exact original privately. Its Capture observation has no authoritative native parent.",
                        room,
                        "reference-only",
                        digest=source.digest,
                    )

    def map_catalog(self, matches: dict[str, dict[str, list[Asset]]]) -> None:
        snapshot = self.snapshot
        covers = set()
        for row in sorted(
            snapshot.attachment_rows,
            key=lambda row: (row["attached_to_name"], row["file_url"]),
        ):
            item = row["attached_to_name"]
            is_cover = row["file_url"] == snapshot.raw_items[item].get("image")
            role = (
                "cover"
                if is_cover
                else (
                    "manual"
                    if Path(row["file_name"]).suffix.lower() == ".pdf"
                    else "gallery"
                )
            )
            identity = attachment_identity(row)
            options = matches.get(identity.get("sha256") or identity.get("md5"), {})
            if "sha256" in identity and "md5" in identity:
                options = {
                    value: assets
                    for value, assets in matches.get(identity["md5"], {}).items()
                    if value == identity["sha256"]
                }
            source = (
                self.supported(next(iter(options.values())), manual=role == "manual")
                if len(options) == 1
                else None
            )
            if source is None:
                if len(options) == 1:
                    code = "unsupported"
                    reason = "The catalog attachment exceeds the intake media type or byte limits."
                else:
                    code = "ambiguous" if options else "unavailable"
                    reason = "The catalog attachment hash does not identify one exact local original."
                snapshot.gap(
                    f"catalog_media_{code}",
                    (item, role, row["file_url"]),
                    reason,
                    disposition="reference-only",
                )
                continue
            key = item, role, source.digest
            if key in self.attachments:
                continue
            if is_cover:
                require(
                    item not in covers,
                    "catalog contains more than one current cover for an item",
                )
                covers.add(item)
            self.attachments[key] = source
        for item, row in snapshot.raw_items.items():
            if row.get("image") and not any(
                candidate["attached_to_name"] == item
                and candidate["file_url"] == row["image"]
                for candidate in snapshot.attachment_rows
            ):
                snapshot.gap(
                    "catalog_cover_record_unavailable",
                    (item,),
                    "The current cover URL has no matching original attachment record.",
                    disposition="reference-only",
                )
