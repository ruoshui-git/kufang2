"""Private local media resolution and deterministic intake evidence links."""

from __future__ import annotations

from dataclasses import dataclass, field
from pathlib import PurePosixPath
from typing import TYPE_CHECKING

from .model import (
    MAX_BODY,
    InputError,
    Object,
    array,
    digest,
    object_,
    records,
    sha,
    string,
)
from .source import MEDIA, Blob, original, relative

if TYPE_CHECKING:
    from .observations import Observations
    from .planner import Planner


@dataclass
class Evidence:
    planner: Planner
    observations: Observations
    evidence: dict[str, Object] = field(default_factory=dict)
    files: dict[str, Object] = field(default_factory=dict)
    attachment_specs: list[tuple[str, str, str, str | None, str | None]] = field(
        default_factory=list
    )

    def collect(self) -> None:
        covers = object_(
            self.planner.inputs.config.get("cover_overrides", {}), "cover overrides"
        )
        if covers.keys() - self.planner.new_items.keys():
            raise InputError("cover override is not scoped to a reviewed new product")
        for ref, row in self.planner.new_items.items():
            photos = records(row.get("photos", []), "new item photos")
            choices = [photo["photo_id"] for photo in photos if photo.get("is_cover")]
            if len(choices) > 1 and ref not in covers:
                raise InputError("item has multiple reviewed cover choices")
            cover = covers.get(ref, choices[0] if choices else None)
            ids = {photo["photo_id"] for photo in photos}
            for photo in photos:
                photo_id = photo["photo_id"]
                self.add(
                    ref,
                    photo_id,
                    "cover" if photo_id == cover else "gallery",
                    path=photo.get("path"),
                )
            if cover is not None and cover not in ids:
                self.add(ref, cover, "cover")
            for doc in records(row.get("documents", []), "item documents"):
                self.add(
                    ref,
                    doc["photo_id"],
                    "manual",
                    doc.get("file_name"),
                    doc.get("path"),
                )
        for ref, row in self.planner.updates.items():
            cover = row.get("to", {}).get("cover")
            for photo in array(row.get("add_photos", []), "existing item photos"):
                self.add(ref, photo, "cover" if photo == cover else "gallery")
            if cover is not None and cover not in row.get("add_photos", []):
                self.add(ref, cover, "cover")
            for doc in records(row.get("add_documents", []), "existing item manuals"):
                self.add(
                    ref,
                    doc["photo_id"],
                    "manual",
                    doc.get("file_name"),
                    doc.get("path"),
                )

    def add(
        self,
        ref: str,
        photo: str,
        role: str,
        filename: str | None = None,
        path: str | None = None,
    ) -> None:
        index = self.planner.inputs.package.media.get(photo)
        if (
            index is None
            or index.get("reference_only")
            or (role == "manual") != (index.get("kind") == "document")
            or (path is not None and relative(path) != index["path"])
        ):
            raise InputError("item attachment disagrees with the reviewed media index")
        self.attachment_specs.append((ref, photo, role, filename, path))

    def select_covers(self) -> None:
        for ref, _, role, _, _ in self.attachment_specs:
            if role == "cover":
                selector = self.planner.item_selector(ref)
                if selector is not None:
                    item = self.planner.basis.item(selector)["id"]
                    self.planner.selection.covers.add((item, None))

    def retain(self, value: str, kind: str, blob: Blob) -> None:
        if value in self.evidence:
            if self.evidence[value]["mediaType"] != kind:
                raise InputError("shared content has conflicting evidence media types")
            return
        data = blob.read()
        if not data or len(data) > MAX_BODY or sha(data) != value:
            raise InputError(
                "evidence bytes differ from the reviewed content hash",
                "MISSING_EVIDENCE",
            )
        self.evidence[value] = {"digest": value, "mediaType": kind, "bytes": len(data)}
        self.files[value] = blob.descriptor()

    def build(self, rooms: set[str]) -> tuple[list[Object], list[Object], list[Object]]:
        package = self.planner.inputs.package
        associations: dict[tuple[str, str, str], Object] = {}
        links: dict[tuple[str, str, str, str, str], Object] = {}
        cover_slots: set[str] = set()
        associated = {photo for _, photo, _, _, _ in self.attachment_specs}
        observed = set(self.observations.entries)
        link_specs = self.planner.ids.section("mediaEvidence")
        if link_specs.keys() - package.media.keys():
            raise InputError("reviewed evidence link refers to absent package media")

        for photo, row in package.media.items():
            path = relative(row["path"])
            filename = PurePosixPath(path).name
            ext = PurePosixPath(path).suffix.lower()
            if ext not in MEDIA:
                raise InputError(
                    "package media has a type unsupported by the intake contract"
                )
            value = digest(row["sha256"], "reviewed evidence digest")
            self.retain(value, MEDIA[ext], package.files[path])
            parents = {
                ("observationId", identifier)
                for identifier in self.observations.photos.get(photo, set())
            }
            cover_source = object_(row.get("cover_source", {}), "cover source")
            if source_photo := cover_source.get("from_photo_id"):
                parents.update(
                    ("observationId", identifier)
                    for identifier in self.observations.photos.get(source_photo, set())
                )
            for owner in records(
                link_specs.get(photo, []), "reviewed evidence parents"
            ):
                if set(owner) == {"observation"} and owner["observation"] in observed:
                    parents.add(
                        (
                            "observationId",
                            self.observations.entries[owner["observation"]]["id"],
                        )
                    )
                elif set(owner) == {"collection"}:
                    from .model import stable

                    collection = stable(
                        "collection",
                        string(owner["collection"], "collection reference"),
                    )
                    if collection not in self.observations.collections:
                        raise InputError(
                            "evidence collection needs a revision in this plan"
                        )
                    parents.add(("collectionId", collection))
                elif set(owner) == {"room"}:
                    room, place = self.planner.locate(owner["room"])
                    if room not in rooms or room != place:
                        raise InputError(
                            "room evidence requires a matching whole room command"
                        )
                    parents.add(("roomId", room))
                else:
                    raise InputError(
                        "evidence needs one reviewed parent from this plan"
                    )

            original_hash = row.get("original_capture_sha256") or (
                row.get("source_sha256") if row.get("source") == "capture" else None
            )
            content = [(value, filename)]
            if original_hash and original_hash != value:
                original_hash = digest(original_hash, "Capture original digest")
                if not parents:
                    raise InputError(
                        "Capture original needs a reviewed source or room link",
                        "MAPPING_GAP",
                    )
                if original_hash in self.evidence:
                    kind = self.evidence[original_hash]["mediaType"]
                    original_ext = next(
                        suffix
                        for suffix, media_type in MEDIA.items()
                        if media_type == kind
                    )
                else:
                    candidates = [
                        name
                        for name, content_hash in package.members.items()
                        if content_hash == original_hash
                        and PurePosixPath(name).suffix.lower() in MEDIA
                    ]
                    if candidates:
                        name = sorted(candidates)[0]
                        blob, original_ext = (
                            package.files[name],
                            PurePosixPath(name).suffix.lower(),
                        )
                    else:
                        blob, original_ext = original(
                            self.planner.inputs.photo_store, original_hash
                        )
                    self.retain(original_hash, MEDIA[original_ext], blob)
                content.append(
                    (original_hash, f"original-{original_hash}{original_ext}")
                )
            if photo not in associated and not parents:
                raise InputError(
                    "unattached media needs an explicit reviewed evidence parent",
                    "MAPPING_GAP",
                )
            for field_name, identifier in parents:
                for content_hash, display in content:
                    link = {
                        "digest": content_hash,
                        "filename": display,
                        "collectionId": None,
                        "observationId": None,
                        "roomId": None,
                        field_name: identifier,
                    }
                    index = tuple(
                        link[key] or ""
                        for key in (
                            "collectionId",
                            "observationId",
                            "roomId",
                            "digest",
                            "filename",
                        )
                    )
                    links[index] = link

        for ref, photo, role, filename, _ in self.attachment_specs:
            row = package.media[photo]
            path = PurePosixPath(row["path"])
            display = filename or path.name
            if PurePosixPath(relative(display)).name != display:
                raise InputError("reviewed media filename must be a basename")
            item, value = self.planner.item(ref), row["sha256"]
            key = (item, role, value)
            if key in associations:
                if associations[key]["filename"] != display:
                    raise InputError(
                        "conflicting filenames for one item media association"
                    )
                continue
            assoc = {
                "itemId": item,
                "placeId": None,
                "digest": value,
                "filename": display,
                "role": role,
            }
            if role == "cover":
                if item in cover_slots:
                    raise InputError("multiple reviewed covers for one item")
                cover_slots.add(item)
                if (
                    item,
                    None,
                ) not in self.planner.basis.covers and self.planner.item_selector(
                    ref
                ) is not None:
                    raise InputError(
                        "guarded previous cover digest is missing", "MISSING_BASIS"
                    )
                current = self.planner.basis.covers.get((item, None))
                spec = self.planner.updates.get(ref, {})
                if "cover" in spec.get("to", {}):
                    prior = self.planner.ids.section("priorCoverDigests")
                    if ref not in prior or current not in (prior[ref], value):
                        raise InputError(
                            "existing cover replacement needs its reviewed prior digest"
                        )
                assoc["expectedCoverDigest"] = (
                    None if current is None else digest(current, "current cover")
                )
            associations[key] = assoc

        return (
            [self.evidence[key] for key in sorted(self.evidence)],
            [links[key] for key in sorted(links)],
            [associations[key] for key in sorted(associations)],
        )
