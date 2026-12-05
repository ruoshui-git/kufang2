"""Find exact local originals for a current-state seed."""

import hashlib
import re
import stat
from collections import defaultdict
from dataclasses import dataclass
from pathlib import Path
from zipfile import ZipFile

from .model import MAX_BODY, digest, sha
from .snapshot_inputs import SnapshotInputs, local_input, require
from .source import MEDIA, Blob, child, relative

MEDIA_SUFFIXES = MEDIA.keys() | {
    ".heic",
    ".heif",
    ".avif",
    ".gif",
    ".tif",
    ".tiff",
    ".bmp",
}


@dataclass(frozen=True)
class Asset:
    blob: Blob
    digest: str
    size: int
    suffix: str

    def content(self) -> bytes:
        data = self.blob.read()
        require(
            len(data) == self.size and sha(data) == self.digest,
            "source media changed during snapshot preparation",
        )
        return data


def fingerprints(stream) -> tuple[str, str, int]:
    legacy = hashlib.md5(usedforsecurity=False)
    current = hashlib.sha256()
    size = 0
    for chunk in iter(lambda: stream.read(1024 * 1024), b""):
        size += len(chunk)
        legacy.update(chunk)
        current.update(chunk)
    return legacy.hexdigest(), current.hexdigest(), size


def scanned(root: Path):
    for path in sorted(root.rglob("*")):
        # Prune file symlinks, and do not follow directory symlinks.
        if path.is_symlink() or not path.is_file():
            continue
        if {"credentials", "backups", ".git"} & set(path.relative_to(root).parts):
            continue
        suffix = path.suffix.lower()
        if suffix in MEDIA_SUFFIXES:
            with path.open("rb") as stream:
                yield Blob(path), suffix, fingerprints(stream)
        elif suffix == ".zip":
            with ZipFile(path) as archive:
                for info in archive.infolist():
                    suffix = Path(info.filename).suffix.lower()
                    if (
                        info.is_dir()
                        or suffix not in MEDIA_SUFFIXES
                        or stat.S_ISLNK(info.external_attr >> 16)
                    ):
                        continue
                    relative(info.filename)
                    with archive.open(info) as stream:
                        yield Blob(path, info.filename), suffix, fingerprints(stream)


class SnapshotMedia:
    def __init__(self, snapshot: SnapshotInputs, store: Path, archives: list[Path]):
        self.snapshot = snapshot
        self.attachments: dict[tuple[str, str, str], Asset] = {}
        self.observations: dict[str, dict[str, Asset]] = defaultdict(dict)
        self.references: dict[str, Asset] = {}
        store = local_input(store)
        require(store.is_dir(), "the private media store directory is missing")
        hashes = {
            str(row["content_hash"]).lower()
            for row in snapshot.attachment_rows
            if re.fullmatch(r"[0-9a-fA-F]{32}", str(row["content_hash"]))
        }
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
        for root in dict.fromkeys(roots):
            for blob, suffix, (md5, value, size) in scanned(root):
                if md5 in hashes:
                    matches[md5][value].append(Asset(blob, value, size, suffix))
                if (
                    root == store / "originals"
                    and blob.member is None
                    and blob.path.stem == value
                    and value in wanted
                ):
                    originals[value].append(Asset(blob, value, size, suffix))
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
            if value:
                digest(value, "Capture original digest")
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
            is_cover = row["file_url"] == snapshot.raw_items[item]["image"]
            role = (
                "cover"
                if is_cover
                else (
                    "manual"
                    if Path(row["file_name"]).suffix.lower() == ".pdf"
                    else "gallery"
                )
            )
            options = matches.get(str(row["content_hash"]).lower(), {})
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
            if row["image"] and not any(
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
