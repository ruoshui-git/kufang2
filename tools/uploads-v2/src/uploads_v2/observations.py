"""Map Capture source snapshots and the uploads register into intake evidence."""

from __future__ import annotations

from dataclasses import dataclass, field
from decimal import Decimal
from typing import TYPE_CHECKING, Any

from .model import (
    InputError,
    Object,
    boolean,
    canonical,
    instant,
    key_order,
    object_,
    records,
    sha,
    stable,
    string,
    wire_key,
)

if TYPE_CHECKING:
    from .planner import Planner
    from .projection import Projection

STATUSES = ("imported", "photo-only", "excluded", "deferred", "pending")
TEXT_FIELDS = {
    "title": (("display_title", "title"), "原始标题"),
    "quantity": (("quantity",), "原始数量"),
    "unit": (("unit",), "单位"),
    "countDetail": (("count_detail",), "数量明细"),
    "dimensions": (("dimensions",), "原始尺寸"),
    "normalizedDimensions": (("normalized_dimensions",), "标准化尺寸"),
    "notes": (("notes",), "原始备注 (notes)"),
    "entryNotes": (("entry_notes",), "条目备注 (entry_notes)"),
    "expiry": (("expiration_date",), "有效期"),
}


def register_status(value: str) -> str:
    if value == "photo_supplement":
        return "photo-only"
    if value.startswith("excluded"):
        return "excluded"
    if value == "pending (staging)":
        return "pending"
    return value


def raw_text(value: Any) -> str | None:
    if value is None:
        return None
    if isinstance(value, (str, int, Decimal)) and not isinstance(value, bool):
        text = str(value)
        if "\x00" not in text:
            return text
    raise InputError("Capture source text requires an explicit textual representation")


def first(row: Object, *fields: str) -> Any:
    return next(
        (row[key] for key in fields if key in row and row[key] is not None), None
    )


def source_revision(raw: Object, content: Object) -> str:
    candidate = first(raw, "sourceRevision", "revision", "updated_at", "updatedAt")
    if candidate not in (None, ""):
        return string(raw_text(candidate), "source revision")
    return sha(canonical(content))


def entry_identity(collection: str, entry: str) -> str:
    return stable("observation", collection, entry)


def distinct(rows: list[Object], fields: tuple[str, ...]) -> dict[str, Object]:
    indexed: dict[str, Object] = {}
    for row in rows:
        identifier = string(first(row, *fields), "Capture source identifier")
        if indexed.setdefault(identifier, row) != row:
            raise InputError(
                "ambiguous Capture identity; select one reviewed source snapshot",
                "MAPPING_GAP",
            )
    return indexed


@dataclass
class Observations:
    planner: Planner
    entries: dict[str, Object] = field(default_factory=dict)
    collections: dict[str, Object] = field(default_factory=dict)
    photos: dict[str, set[str]] = field(default_factory=dict)

    def collect(self) -> None:
        package = self.planner.inputs.package
        register = {}
        for row in self.planner.inputs.register:
            identifier = row["entry_id"]
            if not identifier:
                continue
            if register.setdefault(identifier, row) != row:
                raise InputError("conflicting register rows for one Capture identifier")
        by_file: dict[str, list[Object]] = {
            "entries": [],
            "collections": [],
            "photos": [],
        }
        for path in sorted(package.files):
            for key in by_file:
                if path.startswith("source/capture/") and path.endswith(f"/{key}.json"):
                    by_file[key].extend(records(package.data(path), f"Capture {key}"))

        source_entries = distinct(by_file["entries"], ("entry_id", "id"))
        source_collections = distinct(by_file["collections"], ("collection_id", "id"))
        source_photos = distinct(by_file["photos"], ("photo_id", "id"))
        source_data = package.data("source/source_to_item_mapping.json", [])
        if isinstance(source_data, dict):
            source_data = source_data.get("entries", [])
        source_mapping = distinct(
            records(source_data, "source-to-item mapping"), ("entry_id",)
        )
        delta_data = object_(package.data("source/delta.json", {}), "source delta")
        delta = distinct(
            records(delta_data.get("delta", []), "source delta rows"), ("entry_id",)
        )
        explicit_entries = self.planner.ids.section("entries")
        explicit_collections = self.planner.ids.section("collections")
        prep = self.planner.inputs.extras.get("prep", {})
        selectors = object_(
            prep.get("collections", {}), "Capture preparation selectors"
        )
        deferred = records(
            prep.get("deferred_collections", []), "deferred Capture collections"
        )
        entry_refs = set(source_mapping) | explicit_entries.keys()
        # Sources named by a fixture also belong to this reviewed batch.
        for spec in [*self.planner.stock_targets, *self.planner.new_items.values()]:
            entry_refs.update(spec.get("source_capture_entry_ids", []))
        for identifier, row in register.items():
            if row["批次"] == self.planner.inputs.batch_ref:
                entry_refs.add(identifier)

        photo_ids_by_item: dict[tuple[str, str], set[str]] = {}
        for photo_id, row in source_photos.items():
            if row.get("item_id"):
                photo_ids_by_item.setdefault(
                    (row.get("_user", "owner"), row["item_id"]), set()
                ).add(photo_id)

        stock_sources = {
            entry
            for row in [*self.planner.new_items.values(), *self.planner.stock_targets]
            for entry in row.get("source_capture_entry_ids", [])
        }
        for entry_ref in sorted(entry_refs):
            reviewed = object_(explicit_entries.get(entry_ref, {}), "reviewed entry")
            original = source_entries.get(entry_ref, {})
            annotated = delta.get(entry_ref, {})
            reg = register.get(entry_ref, {})
            map_row = source_mapping.get(entry_ref, {})
            collection_ref = string(
                reviewed.get("collection", original.get("collection_id")),
                "reviewed Capture collection key",
            )
            if (
                original.get("collection_id")
                and original["collection_id"] != collection_ref
            ):
                raise InputError(
                    "reviewed collection conflicts with stable Capture source identity"
                )
            coll_source = source_collections.get(collection_ref, {})
            coll = object_(
                explicit_collections.get(collection_ref, {}), "reviewed collection"
            )
            source_name = first(
                coll_source, "name", "collection", "title", "collection_name"
            )
            user = coll_source.get("_user", original.get("_user", "owner"))
            prep_location = None
            for selector in (f"id:{collection_ref}", source_name):
                if selector is None or selector not in selectors:
                    continue
                prep_spec = object_(selectors[selector], "Capture collection selector")
                if prep_spec.get("user", user) == user:
                    prep_location = prep_spec.get("warehouse")
                    break
            deferred_reasons = {
                string(spec.get("reason"), "Capture deferral reason")
                for spec in deferred
                if spec.get("user", user) in (None, user)
                and (
                    spec.get("id") == collection_ref
                    or (
                        not spec.get("id")
                        and source_name is not None
                        and spec.get("name") == source_name
                    )
                )
            }
            if len(deferred_reasons) > 1 and not coll.get("deferredReason"):
                raise InputError("Capture collection has conflicting deferral reasons")
            collection_location = (
                coll.get("location")
                or self.planner.ids.section("collectionLocations").get(collection_ref)
                or prep_location
                or first(coll_source, "warehouse")
            )
            location = (
                reviewed.get("location")
                or annotated.get("warehouse")
                or collection_location
                or reg.get("房间")
            )
            if not collection_location:
                collection_location = location
            coll_ref = string(
                collection_location, "reviewed Capture collection location"
            )
            loc_ref = string(location, "reviewed Capture observation location")
            coll_name = (
                first(coll, "name")
                or first(coll_source, "name", "collection", "title", "collection_name")
                or reg.get("Capture 分组")
            )
            _, coll_place = self.planner.locate(coll_ref)
            room, place = self.planner.locate(loc_ref)
            self.planner.select_location(coll_ref)
            self.planner.select_location(loc_ref)

            coll_id = stable("collection", collection_ref)
            coll_wire = {
                "id": coll_id,
                "sourceRef": collection_ref,
                "name": string(coll_name, "Capture collection name"),
                "placeId": coll_place,
                "deferredReason": raw_text(
                    coll.get("deferredReason") or next(iter(deferred_reasons), None)
                ),
            }
            coll_wire["sourceRevision"] = source_revision(
                {**coll_source, **coll}, coll_wire
            )
            previous = self.collections.setdefault(coll_id, coll_wire)
            if previous != coll_wire:
                raise InputError(
                    "Capture collection has ambiguous reviewed location or metadata"
                )
            if coll.get("existing") is True:
                self.planner.selection.collections.add(coll_id)

            item = reviewed.get("item", map_row.get("item") or map_row.get("item_ref"))
            if item is None and reg.get("批次") == self.planner.inputs.batch_ref:
                item = reg.get("Item 编号") or None
            if item is None:
                candidates = {
                    ref
                    for ref, spec in self.planner.new_items.items()
                    if entry_ref in spec.get("source_capture_entry_ids", [])
                }
                if len(candidates) == 1:
                    item = candidates.pop()
            status = reviewed.get("status")
            if status is None and (
                map_row.get("excluded")
                or str(map_row.get("status", "")).startswith("excluded")
            ):
                status = "excluded"
            if (
                status is None
                and coll_wire["deferredReason"]
                and not (map_row.get("item") or map_row.get("item_ref"))
            ):
                status = "deferred"
            if status is None:
                # Prefer a package mapping over a newer master-register import outcome.
                if map_row.get("status"):
                    status = register_status(map_row["status"])
                elif map_row.get("item") or map_row.get("item_ref"):
                    prior = register_status(reg.get("状态", ""))
                    status = "photo-only" if prior == "photo-only" else "imported"
                else:
                    status = register_status(reg.get("状态", "")) or (
                        "imported" if item else "pending"
                    )
            if status not in STATUSES:
                raise InputError(
                    "unhandled or unknown observation status requires review",
                    "MAPPING_GAP",
                )
            if status in ("excluded", "deferred", "pending"):
                item = None
            if item:
                self.planner.select_item(item)
            elif status == "imported":
                raise InputError(
                    "imported observation has no reviewed product mapping",
                    "MAPPING_GAP",
                )

            raw = {
                **annotated,
                **original,
                **object_(reviewed.get("sourceText", {}), "reviewed source text"),
            }
            text = {}
            for wire, (keys, column) in TEXT_FIELDS.items():
                if wire in reviewed.get("sourceText", {}):
                    value = reviewed["sourceText"][wire]
                elif any(key in raw for key in keys):
                    value = first(raw, *keys)
                else:
                    # The bundled source is authoritative where it carries this field.
                    value = reg.get(column) if not original else None
                text[wire] = raw_text(value)
            observed = first(reviewed, "observedAt") or first(
                original, "observed_at", "observedAt"
            )
            when = None if not observed else instant(observed)
            identifier = entry_identity(collection_ref, entry_ref)
            reason = raw_text(
                reviewed.get("reason")
                or map_row.get("reason")
                or (reg.get("排除原因") if status == "excluded" else None)
                or (coll_wire["deferredReason"] if status == "deferred" else None)
            )
            resolve = boolean(
                reviewed.get("resolveReview", False), "reviewed resolution flag"
            )
            if resolve and (
                reviewed.get("existing") is not True
                or reviewed.get("metadataOnly") is True
                or "status" not in reviewed
                or (item is not None and "item" not in reviewed)
            ):
                raise InputError(
                    "resolving a review flag requires an existing, explicitly reviewed mapping"
                )
            row = {
                "id": identifier,
                "resolveReview": resolve,
                "collectionId": coll_id,
                "sourceRef": entry_ref,
                "observedAt": when,
                "sourceText": text,
                "status": status,
                "reason": reason,
                "followUp": raw_text(
                    reviewed.get("followUp") or reg.get("导入后修改") or None
                ),
                "sourceRevision": source_revision(
                    {
                        **(
                            {"updated_at": reg.get("Capture 更新时间")}
                            if not original
                            else {}
                        ),
                        **original,
                        **reviewed,
                    },
                    {"observedAt": when, "sourceText": text},
                ),
                "_item": item,
                "placeId": place,
                "_room": room,
                "_metadataOnly": reviewed.get("metadataOnly") is True
                or (
                    reviewed.get("existing") is True
                    and not resolve
                    and bool(reg.get("导入后修改"))
                    and entry_ref not in source_mapping
                    and entry_ref not in stock_sources
                ),
                "_contributes": reviewed.get(
                    "contributesStock", map_row.get("stock") == "movements"
                ),
                "_wholeRoomStock": boolean(
                    reviewed.get("wholeRoomStock", False), "observation.wholeRoomStock"
                ),
            }
            if reviewed.get("existing") is True:
                self.planner.selection.observations.add(identifier)
                self.planner.selection.collections.add(coll_id)
            if row["_metadataOnly"]:
                if identifier not in self.planner.selection.observations:
                    raise InputError(
                        "metadata-only follow-up requires the accepted source revision"
                    )
                if entry_ref in stock_sources:
                    raise InputError(
                        "metadata-only follow-up is also named by a stock or catalog fixture"
                    )
            self.entries[entry_ref] = row
            photo_ids = photo_ids_by_item.get(
                (original.get("_user", "owner"), original.get("item_id")), set()
            )
            photo_ids = photo_ids | {
                photo["photo_id"] for photo in annotated.get("photos", [])
            }
            for photo in photo_ids:
                self.photos.setdefault(photo, set()).add(identifier)

    def build(
        self, projection: Projection, room_commands: set[str]
    ) -> tuple[list[Object], list[Object], list[Object]]:
        basis = self.planner.basis
        collections = [
            {
                **row,
                "expectedRevision": basis.collections.get(identifier, {}).get(
                    "revision"
                ),
            }
            for identifier, row in sorted(self.collections.items())
        ]
        observations = []
        skips = []
        for entry, full in sorted(self.entries.items(), key=lambda pair: pair[1]["id"]):
            row = {key: value for key, value in full.items() if not key.startswith("_")}
            item = self.planner.item(full["_item"]) if full["_item"] else None
            room = full["_room"]
            keys = set(projection.references[room, entry])
            whole_room = full["_wholeRoomStock"]
            if whole_room and row["placeId"] != room:
                raise InputError(
                    "whole-room stock requires an observation mapped to its room"
                )

            def holding_matches(place: str, item_id: str) -> bool:
                return item_id == item and (whole_room or place == row["placeId"])

            if full["_metadataOnly"] and (
                keys
                or (
                    full["_contributes"]
                    and any(
                        room == changed_room and holding_matches(place, item_id)
                        for changed_room, place, item_id in projection.changed_pairs
                    )
                )
            ):
                raise InputError("metadata-only source edit cannot drive a replacement")
            if keys and (
                row["status"] != "imported"
                or any(key[:2] != (row["placeId"], item) for key in keys)
            ):
                raise InputError(
                    "observation mapping disagrees with its contributed stock target"
                )
            if row["resolveReview"] and room not in room_commands:
                raise InputError(
                    "review flag resolution requires a matching whole-room command"
                )
            if (
                item
                and (full["_contributes"] or row["resolveReview"])
                and not full["_metadataOnly"]
                and row["status"] == "imported"
            ):
                if room not in room_commands:
                    raise InputError(
                        "stock-contributing observation lacks a reviewed complete room target"
                    )
                keys.update(
                    key
                    for key in projection.current[room]
                    if holding_matches(key[0], key[1])
                )
            if row["status"] in ("pending", "excluded", "deferred"):
                skips.append(
                    {
                        "rowId": row["id"],
                        "reason": string(row["reason"], "reviewed skip reason"),
                    }
                )
            row.update(
                itemId=item,
                reviewedTargets=[wire_key(key) for key in sorted(keys, key=key_order)],
                expectedRevision=basis.observations.get(row["id"], {}).get("revision"),
            )
            observations.append(row)
        return collections, observations, skips
