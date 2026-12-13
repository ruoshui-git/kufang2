"""Build an offline, reviewable D-065 seed using the normal intake planner."""

import os
import shutil
from collections import Counter, defaultdict, deque
from dataclasses import dataclass, field
from functools import reduce
from pathlib import Path

from .basis import MAX_BASIS_ROOMS
from .model import (
    MAX_BODY,
    MAX_ROWS,
    JsonBodyLimit,
    Object,
    base_unit,
    canonical,
    decimal_text,
    exact_sum,
    file_sha,
    stable,
)
from .planner import plan_batch
from .snapshot_inputs import (
    SKIPPED_STATUSES,
    UNIT_SCALES,
    SnapshotInputs,
    local_input,
    require,
)
from .snapshot_media import Asset, SnapshotMedia
from .source import load_inputs, tree_hash

# The caller chooses the approval reference later. Reserve the exact encoded
# envelope and one byte for a valid reference; the actual POST checks its own size.
MIN_APPLY_OVERHEAD = len(
    canonical(
        {
            "plan": None,
            "approval": {
                "reviewDigest": "0" * 64,
                "approvedAt": "2000-01-01T00:00:00.000000Z",
                "reference": "x",
                "artifactDigest": "0" * 64,
            },
        }
    )
) - len(b"null")
CATEGORY_KEY_PREFIX = "uploads-item-group:"


def write(path: Path, value: Object | list, *, fixture: bool = False) -> None:
    data = canonical(value) + b"\n"
    if fixture and len(data) > MAX_BODY:
        raise JsonBodyLimit("snapshot package fixture exceeds 16 MiB")
    path.write_bytes(data)


@dataclass
class Part:
    rooms: dict[str, str] = field(default_factory=dict)
    entries: set[str] = field(default_factory=set)
    items: set[str] = field(default_factory=set)
    media: set[tuple[str, str, str]] = field(default_factory=set)
    gaps: set[str] = field(default_factory=set)
    retire: set[str] = field(default_factory=set)
    split_reasons: set[str] = field(default_factory=set)
    categories: set[str] = field(default_factory=set)

    def join(self, other: "Part") -> "Part":
        return Part(
            self.rooms | other.rooms,
            self.entries | other.entries,
            self.items | other.items,
            self.media | other.media,
            self.gaps | other.gaps,
            self.retire | other.retire,
            self.split_reasons | other.split_reasons,
            self.categories | other.categories,
        )


class SnapshotSeed:
    def __init__(self, source: SnapshotInputs, media: SnapshotMedia, output: Path):
        self.source = source
        self.media = media
        self.output = output
        self.gaps = {row["rowId"]: row for row in source.gaps}
        self.code_by_ref = {ref: code for code, ref in source.item_refs.items()}
        self.state: dict[str, dict] = {
            key: {}
            for key in ("catalog", "rooms", "covers", "collections", "observations")
        }
        self.assets = output / "media"
        self.register = output / "register.private.csv"
        self.pins = output / "source-pins.private.json"

    def split(self, part: Part) -> tuple[Part, Part]:
        entries = defaultdict(set)
        for entry in part.entries:
            entries[self.source.observations[entry]["location"]].add(entry)

        units = [
            Part(rooms={room: action}, entries=entries.pop(room, set()))
            for room, action in sorted(part.rooms.items())
        ]
        units.extend(
            Part(entries={entry})
            for room in sorted(entries)
            for entry in sorted(entries[room])
        )
        units.extend(Part(items={item}) for item in sorted(part.items))
        units.extend(Part(media={key}) for key in sorted(part.media))
        units.extend(Part(gaps={key}) for key in sorted(part.gaps))
        units.extend(Part(retire={item}) for item in sorted(part.retire))
        units.extend(Part(categories={name}) for name in sorted(part.categories))
        if len(units) > 1:
            middle = len(units) // 2
            left = reduce(Part.join, units[:middle])
            right = reduce(Part.join, units[middle:])
        elif (
            part.rooms
            and part.entries
            and ("replace" in part.rooms.values() or len(part.entries) > 1)
        ):
            # Keep each write or verification bound to a complete room target.
            # Move observations to a later verify when the opening is too big.
            room, action = next(iter(part.rooms.items()))
            ordered = sorted(part.entries)
            middle = len(ordered) // 2
            left = Part(rooms={room: action}, entries=set(ordered[:middle]))
            right = Part(rooms={room: "verify"}, entries=set(ordered[middle:]))
        else:
            raise JsonBodyLimit("one indivisible snapshot operation exceeds 16 MiB")
        for child in (left, right):
            child.split_reasons.update(part.split_reasons | {"json_bytes"})
        return left, right

    def dependencies(
        self, part: Part
    ) -> tuple[set[str], set[str], set[str], set[str], set[str]]:
        source = self.source
        places = set(part.rooms)
        items = part.items | part.retire | {item for item, _, _ in part.media}
        collections = set()
        lots = set()
        for room in part.rooms:
            for place, item in source.stock_by_room[room]:
                places.add(place)
                items.add(item)
                lots.update(
                    row["batch_no"]
                    for row in source.projection[place, item]
                    if row.get("batch_no")
                )
        for entry in part.entries:
            spec = source.observations[entry]
            collection = spec["collection"]
            collections.add(collection)
            places.update((spec["location"], source.collection_places[collection]))
            if "item" in spec:
                items.add(self.code_by_ref[spec["item"]])
        if part.retire:
            places.update(source.rooms)
        for place in sorted(places):
            while place := source.places[place].get("parent"):
                places.add(place)
        categories = set()
        for category in part.categories | {
            source.item_categories[item] for item in items
        }:
            while category is not None and category not in categories:
                categories.add(category)
                category = source.category_parents[category]
        return places, items, collections, lots, categories

    def exceeded_limits(self, part: Part) -> set[str]:
        places, items, collections, lots, categories = self.dependencies(part)
        originals = [
            {asset.digest: asset for asset in self.media.observations[entry].values()}
            for entry in part.entries
        ]
        assets = {
            self.media.attachments[key].digest: self.media.attachments[key]
            for key in part.media
        }
        for original in originals:
            assets.update(original)
        targets = sum(
            len(self.source.projection[pair])
            for room in part.rooms
            for pair in self.source.stock_by_room[room]
        )
        skips = len(part.gaps) + sum(
            self.source.observations[entry]["status"] in SKIPPED_STATUSES
            for entry in part.entries
        )
        counts = {
            "rooms": (len(part.rooms), MAX_BASIS_ROOMS),
            "catalog_rows": (
                len(places) + len(items) + len(lots) + len(categories),
                MAX_ROWS,
            ),
            "target_rows": (targets, MAX_ROWS),
            "source_rows": (len(collections) + len(part.entries), MAX_ROWS),
            "skips": (skips, MAX_ROWS),
            "evidence_count": (len(assets), 256),
            "evidence_bytes": (
                sum(asset.size for asset in assets.values()),
                256 * 1024 * 1024,
            ),
            "media_and_evidence_link_rows": (
                len(part.media) + sum(map(len, originals)),
                MAX_ROWS,
            ),
        }
        return {name for name, (count, limit) in counts.items() if count > limit}

    def pack(self) -> list[Part]:
        source = self.source
        parts: list[Part] = []
        openers: dict[str, int] = {}
        entries_by_room = defaultdict(list)
        for entry, spec in sorted(source.observations.items()):
            entries_by_room[spec["location"]].append(entry)

        def add(
            unit: Part,
            start: int = 0,
            preferred: int | None = None,
            after_limits: set[str] | None = None,
        ) -> int:
            indices = list(range(start, len(parts)))
            if preferred is not None:
                indices.remove(preferred)
                indices.insert(0, preferred)
            reasons = set(after_limits or ())
            for index in indices:
                if parts[index].rooms.keys() & unit.rooms.keys():
                    continue
                joined = parts[index].join(unit)
                exceeded = self.exceeded_limits(joined)
                if not exceeded:
                    parts[index] = joined
                    return index
                reasons.update(exceeded)
            require(
                not self.exceeded_limits(unit),
                "a complete room, observation or catalog operation exceeds intake plan limits",
            )
            if parts:
                require(
                    bool(reasons), "an additional snapshot part lacks a split reason"
                )
                unit.split_reasons.update(reasons)
            parts.append(unit)
            return len(parts) - 1

        for room in sorted(source.rooms):
            block = Part(rooms={room: "replace"})
            overflow = []
            for entry in entries_by_room[room]:
                combined = block.join(Part(entries={entry}))
                exceeded = self.exceeded_limits(combined)
                if not exceeded:
                    block = combined
                else:
                    overflow.append((entry, exceeded))
            index = add(block)
            openers[room] = index
            for entry, limits in overflow:
                # Continue with the entire target so this observation can point to
                # exactly the reviewed room stock after the opening.
                for follow in range(index + 1, len(parts)):
                    if parts[follow].rooms.get(room) == "verify":
                        combined = parts[follow].join(Part(entries={entry}))
                        exceeded = self.exceeded_limits(combined)
                        if not exceeded:
                            parts[follow] = combined
                            break
                        limits.update(exceeded)
                else:
                    add(
                        Part(rooms={room: "verify"}, entries={entry}),
                        start=index + 1,
                        after_limits=limits,
                    )

        preferred_for_item = {}
        for room, item in sorted(source.stock):
            preferred_for_item.setdefault(item, openers[room])
        for entry, spec in sorted(source.observations.items()):
            if "item" in spec:
                preferred_for_item.setdefault(
                    self.code_by_ref[spec["item"]], openers[spec["location"]]
                )

        retired = {code for code, row in source.items.items() if row["disabled"]}
        for item in sorted(source.items.keys() - preferred_for_item.keys()):
            preferred_for_item[item] = add(Part(items={item}))
        assigned_categories = set().union(
            *(self.dependencies(part)[4] for part in parts)
        )
        for name in sorted(source.category_parents.keys() - assigned_categories):
            add(Part(categories={name}))
        for key in sorted(self.media.attachments):
            add(Part(media={key}), preferred=preferred_for_item[key[0]])
        for identifier, gap in sorted(self.gaps.items()):
            add(Part(gaps={identifier}), preferred=openers.get(gap["room"]))

        # Item creation and retirement are separate native operations. Use the
        # final part if every retirement's item has already been introduced.
        if retired:
            available = set().union(
                *(self.dependencies(part)[1] for part in parts[:-1])
            )
            retirement = Part(retire=retired)
            combined = parts[-1].join(retirement)
            limits = self.exceeded_limits(combined)
            if retired <= available and not limits:
                parts[-1] = combined
            else:
                if retired - available:
                    limits.add("retirement_after_create")
                # Keep each retirement's complete reviewed room scope.
                for item in sorted(retired):
                    unit = Part(retire={item})
                    if parts[-1].retire:
                        limits = self.exceeded_limits(parts[-1].join(unit))
                    if parts[-1].retire and not limits:
                        parts[-1].retire.add(item)
                    else:
                        add(unit, start=len(parts), after_limits=limits)
        return parts

    def asset_file(self, asset: Asset) -> Path:
        path = self.assets / (asset.digest + asset.suffix)
        if not path.exists():
            path.write_bytes(asset.content())
        return path

    def make_part(self, index: int, group: Part) -> Object:
        source = self.source
        part_ref = f"room-group-{index:02}"
        folder = self.output / "parts" / part_ref
        package = folder / "package"
        fixtures_dir = package / "fixtures"
        fixtures_dir.mkdir(parents=True)
        config = {
            "package": "package",
            "stock_mode": "initial_count",
            "posting_date": source.clock.date().isoformat(),
            "posting_time": source.clock.time().isoformat(),
        }
        offset = source.clock.strftime("%z")
        mapping: Object = {
            "schemaVersion": 1,
            "batchRef": source.ref,
            "siteOffset": offset[:3] + ":" + offset[3:],
            "unitScales": UNIT_SCALES,
            "places": {},
            "categories": {},
            "items": {},
            "lots": {},
            "collections": {},
            "entries": {},
            "mediaEvidence": {},
            "priorCoverDigests": {},
            "batchInputs": ["source-provenance.json"],
            "reviewedSkips": [],
        }
        fixtures: Object = {
            name: []
            for name in (
                "media_index",
                "stock_targets",
                "new_items",
                "reuse_existing_items",
                "warehouses",
                "categories",
            )
        }
        edits: Object = {}
        files: dict[str, str] = {}
        media_index: Object = {}
        places, items, collections, lots, categories = self.dependencies(group)

        def materialize(asset: Asset, reference_only: bool) -> tuple[str, str]:
            path = self.asset_file(asset)
            name = f"media/{path.name}"
            if name not in files:
                (package / "media").mkdir(exist_ok=True)
                os.link(path, package / name)
                files[name] = asset.digest
            photo = stable("snapshot-media", asset.digest, str(reference_only))
            row = {
                "photo_id": photo,
                "path": name,
                "sha256": asset.digest,
                "reference_only": reference_only,
            }
            if asset.suffix == ".pdf":
                row["kind"] = "document"
            require(
                media_index.setdefault(photo, row) == row,
                "evidence digest has conflicting media formats",
            )
            return photo, name

        for place in sorted(places):
            row = source.places[place]
            identifier = stable("place", row["sourceKey"])
            mapping["places"][place] = (
                {
                    "id": identifier,
                    "kind": row["kind"],
                    **({"room": row["room"]} if row["kind"] == "shelf" else {}),
                }
                if ("place", identifier) in self.state["catalog"]
                else row
            )
            if (
                place in group.rooms
                and ("place", identifier) not in self.state["catalog"]
            ):
                fixtures["warehouses"].append({"short_name": place})
        for category in sorted(categories):
            ref = CATEGORY_KEY_PREFIX + category
            identifier = stable("category", ref)
            if ("category", identifier) in self.state["catalog"]:
                mapping["categories"][category] = {"id": identifier}
            else:
                mapping["categories"][category] = {"sourceKey": ref}
                fixtures["categories"].append(
                    {
                        "name": category,
                        "parent": source.category_parents[category],
                    }
                )
        for lot in sorted(lots):
            ref = "uploads-lot:" + lot
            owner = source.item_refs[source.lots[lot]["item"]]
            identifier = stable("lot", stable("item", owner), ref)
            mapping["lots"][lot] = (
                {"id": identifier}
                if ("lot", identifier) in self.state["catalog"]
                else {"sourceKey": ref}
            )
        for room, action in sorted(group.rooms.items()):
            for (place, item), amount in sorted(source.stock_by_room[room].items()):
                target = {
                    "warehouse": place,
                    "item_seed_key": source.item_refs[item],
                    "target_quantity": decimal_text(amount),
                    "stock_uom": source.items[item]["stock_uom"],
                }
                for row in source.projection[place, item]:
                    if lot := row.get("batch_no"):
                        target.setdefault("batches", []).append(
                            {
                                "batch_id": lot,
                                "quantity": decimal_text(
                                    source.amount(item, row["qty"])
                                ),
                                "expiry_date": source.lots[lot]["expiry_date"],
                            }
                        )
                fixtures["stock_targets"].append(target)
            if action == "verify":
                mapping.setdefault("verifyRooms", []).append(room)
            elif not source.stock_by_room[room]:
                mapping.setdefault("emptyRooms", []).append(room)
        for collection in sorted(collections):
            raw = source.collections[collection]
            mapping["collections"][collection] = {
                "location": source.collection_places[collection],
                "name": raw["name"],
                "sourceRevision": str(raw["revision"]),
            }
            if stable("collection", collection) in self.state["collections"]:
                mapping["collections"][collection]["existing"] = True
        for entry in sorted(group.entries):
            mapping["entries"][entry] = source.observations[entry]
            for asset in sorted(
                set(self.media.observations[entry].values()),
                key=lambda row: (row.digest, row.suffix),
            ):
                photo, _ = materialize(asset, True)
                mapping["mediaEvidence"].setdefault(photo, []).append(
                    {"observation": entry}
                )

        if group.retire:
            mapping.update(roomScope=sorted(source.rooms), completeRoomScope=True)
        attachments = defaultdict(list)
        for key in sorted(group.media):
            attachments[key[0]].append((key[1], self.media.attachments[key]))
        for item in sorted(items):
            ref = source.item_refs[item]
            values = source.items[item]
            identifier = stable("item", ref)
            existing = ("item", identifier) in self.state["catalog"]
            mapping["items"][ref] = {"code": item}
            photos = []
            documents = []
            cover = None
            for role, asset in attachments[item]:
                photo, name = materialize(asset, False)
                if role == "manual":
                    documents.append({"photo_id": photo, "path": name})
                else:
                    photos.append(
                        {"photo_id": photo, "path": name, "is_cover": role == "cover"}
                    )
                    if role == "cover":
                        cover = photo
            if existing:
                mapping["items"][ref]["id"] = identifier
                if photos:
                    edits.setdefault(ref, {})["add_photos"] = [
                        row["photo_id"] for row in photos
                    ]
                if documents:
                    edits.setdefault(ref, {})["add_documents"] = documents
                if cover:
                    edits[ref].setdefault("to", {})["cover"] = cover
                    mapping["priorCoverDigests"][ref] = None
            else:
                fixtures["new_items"].append(
                    {
                        "seed_key": ref,
                        "item_name": values["item_name"],
                        "note_hint": values.get("notes"),
                        "stock_uom": values["stock_uom"],
                        "item_group": source.item_categories[item],
                        "has_batch_no": source.raw_items[item]["has_batch_no"],
                        "photos": photos,
                        "documents": documents,
                    }
                )
            if item in group.retire:
                require(existing, "item retirement must follow its creation")
                patch = edits.setdefault(ref, {})
                patch["from"] = {"disabled": False}
                patch.setdefault("to", {})["disabled"] = True
        if edits:
            config["existing_item_updates_file"] = "catalog-updates.json"
            write(folder / config["existing_item_updates_file"], edits)
        fixtures["media_index"] = list(media_index.values())
        gaps = [self.gaps[key] for key in sorted(group.gaps)]
        mapping["reviewedSkips"] = [
            {"rowId": gap["rowId"], "reason": gap["reason"]} for gap in gaps
        ]
        write(folder / "mapping.json", mapping)

        collection_batches = {
            coll: sorted(source.collection_batches[coll])
            for coll in sorted(collections)
        }
        observation_batches = {
            entry: source.observation_batches[entry] for entry in sorted(group.entries)
        }
        refs = set().union(*collection_batches.values(), *observation_batches.values())
        write(
            folder / "source-provenance.json",
            {
                "schemaVersion": 1,
                "snapshotRef": source.ref,
                "partRef": part_ref,
                "sourcePinsSha256": file_sha(self.pins),
                "generatedCatalogDerivativesExcluded": source.variants,
                "collectionBatches": collection_batches,
                "observationBatches": observation_batches,
                "historicalBatches": {ref: source.history[ref] for ref in sorted(refs)},
                "captureOriginals": {
                    entry: {
                        photo: asset.digest
                        for photo, asset in self.media.observations[entry].items()
                    }
                    for entry in sorted(group.entries)
                },
                "dispositions": gaps,
            },
        )
        write(
            package / "00_manifest.json",
            {"schema_version": 2, "package_id": f"{source.ref}-{part_ref}"},
        )
        files["00_manifest.json"] = file_sha(package / "00_manifest.json")
        for name, rows in fixtures.items():
            path = f"fixtures/{name}.json"
            write(package / path, rows, fixture=True)
            files[path] = file_sha(package / path)
        config["package_sha256"] = tree_hash(files)
        write(folder / "batch.json", config)

        prior = {name: list(rows.values()) for name, rows in self.state.items()}
        for ref in mapping["priorCoverDigests"]:
            item = stable("item", ref)
            if (item, None) not in self.state["covers"]:
                prior["covers"].append(
                    {"itemId": item, "placeId": None, "digest": None}
                )
        inputs = load_inputs(folder, self.register, folder / "mapping.json", None)
        bundle = plan_batch(inputs, 1, part_ref, None, prior)
        plan = bundle["plan"]
        if len(canonical(plan)) + MIN_APPLY_OVERHEAD > MAX_BODY:
            raise JsonBodyLimit("snapshot apply envelope exceeds 16 MiB")
        write(folder / "offline-basis.private.json", prior)
        write(folder / "offline-plan.private.json", bundle)
        require(
            {room["roomId"]: room["action"] for room in plan["rooms"]}
            == {
                stable("place", source.places[room]["sourceKey"]): action
                for room, action in group.rooms.items()
            },
            "generated opening or verify differs from the selected room group",
        )
        require(
            len(plan["observations"]) == len(group.entries)
            and len(plan["media"]) == len(group.media),
            "native planning changed the selected observations or catalog media",
        )
        self.advance(plan, index)
        return {
            "partRef": part_ref,
            "version": 1,
            "path": folder.relative_to(self.output).as_posix(),
            "planId": plan["planId"],
            "offlineReviewDigest": bundle["reviewDigest"],
            "requiresLiveBasis": True,
            "splitReasons": sorted(group.split_reasons),
            "inputHashes": bundle["inputHashes"],
            "counts": {
                key: len(plan[key])
                for key in (
                    "catalog",
                    "collections",
                    "observations",
                    "skips",
                    "media",
                    "evidence",
                    "evidenceLinks",
                )
            },
        }

    def advance(self, plan: Object, index: int) -> None:
        """Derive an offline basis for the next part. Live approvals reread it."""
        catalog = self.state["catalog"]
        for change in plan["catalog"]:
            if change["operation"] == "verify":
                continue
            kind, identifier = change["entity"], change["id"]
            key = kind, identifier
            prior = catalog.get(key, {})
            values = {"retired": False} if kind == "item" else {}
            values.update(prior.get("values", {}))
            values.update(change["values"])
            catalog[key] = {
                "entity": kind,
                "id": identifier,
                "values": values,
                "version": 0 if kind == "place" else prior.get("version", 0) + 1,
            }
        for ordinal, room in enumerate(plan["rooms"], 1):
            if room["action"] == "replace":
                identifier = room["roomId"]
                revision = room["expectedRevision"] + 1
                require(
                    identifier not in self.state["rooms"],
                    "snapshot attempts to replace a room twice",
                )
                self.state["rooms"][identifier] = {
                    "roomId": identifier,
                    "revision": revision,
                    "phase": "commissioning",
                    "openingEventId": str(index * (MAX_ROWS + 1) + ordinal),
                    "targets": room["targets"],
                }
                catalog["place", identifier]["version"] = revision
        for name in ("collections", "observations"):
            for row in plan[name]:
                self.state[name][row["id"]] = {
                    "id": row["id"],
                    "revision": 1,
                    "sourceRevision": row["sourceRevision"],
                }
        for row in plan["media"]:
            if row["role"] == "cover":
                key = row["itemId"], row["placeId"]
                self.state["covers"][key] = {
                    name: row[name] for name in ("itemId", "placeId", "digest")
                }

    def write(self) -> Object:
        source = self.source
        self.assets.mkdir()
        self.register.write_bytes(source.register)
        write(self.pins, source.pins)
        parts = []
        pending = deque(self.pack())
        while pending:
            part = pending.popleft()
            index = len(parts) + 1
            # Materialize using the committed state of preceding parts. Only
            # accepted candidates advance that state or consume a part index.
            try:
                parts.append(self.make_part(index, part))
            except JsonBodyLimit:
                shutil.rmtree(self.output / "parts" / f"room-group-{index:02}")
                left, right = self.split(part)
                pending.extendleft((right, left))
        refs = {}
        for value, asset in sorted(self.media.references.items()):
            refs[value] = {
                "path": self.asset_file(asset).relative_to(self.output).as_posix(),
                "bytes": asset.size,
            }
        write(self.output / "reference-only-originals.private.json", refs)
        write(
            self.output / "crosswalk.private.json",
            {
                "dispositions": source.gaps,
                "unmappedObservationStatuses": source.unmapped,
                "observationBatches": source.observation_batches,
                "historicalBatches": source.history,
            },
        )
        expected = {
            (
                stable("place", source.places[room]["sourceKey"]),
                stable("item", source.item_refs[item]),
            ): qty
            for (room, item), qty in source.stock.items()
        }
        stock = defaultdict(list)
        stock_by_place = defaultdict(list)
        for room in self.state["rooms"].values():
            for row in room["targets"]:
                item = row["key"]["itemId"]
                quantity = source.amount(self.item_code(item), row["qty"])
                stock[room["roomId"], item].append(quantity)
                stock_by_place[row["key"]["placeId"], item].append(quantity)
        actual = {key: exact_sum(rows) for key, rows in stock.items()}
        expected_places = {
            (
                stable("place", source.places[place]["sourceKey"]),
                stable("item", source.item_refs[item]),
            ): qty
            for (place, item), qty in source.stock_by_place.items()
        }
        catalog = self.state["catalog"]
        require(
            actual == expected
            and {key: exact_sum(rows) for key, rows in stock_by_place.items()}
            == expected_places
            and len(self.state["rooms"]) == len(source.rooms),
            "planned room openings do not reproduce the source inventory",
        )
        category_ids = {
            name: stable("category", CATEGORY_KEY_PREFIX + name)
            for name in source.category_parents
        }
        require(
            {
                identifier: row["values"]
                for (entity, identifier), row in catalog.items()
                if entity == "category"
            }
            == {
                category_ids[name]: {
                    "label": name,
                    "parentId": category_ids.get(parent),
                }
                for name, parent in source.category_parents.items()
            },
            "planned categories do not reproduce the normalized source taxonomy",
        )
        require(
            {
                identifier: row["values"]["categoryId"]
                for (entity, identifier), row in catalog.items()
                if entity == "item"
            }
            == {
                stable("item", source.item_refs[item]): category_ids.get(category)
                for item, category in source.item_categories.items()
            },
            "planned item categories do not reproduce the normalized source assignments",
        )
        for item, row in source.items.items():
            require(
                catalog["item", stable("item", source.item_refs[item])]["values"][
                    "retired"
                ]
                == row["disabled"],
                "planned item retirement differs from the current catalog",
            )
        counts = Counter()
        for part in parts:
            counts.update(part["counts"])
        require(
            counts["observations"] == len(source.observations)
            and counts["media"] == len(self.media.attachments),
            "generated parts do not cover all observations and catalog media",
        )

        def totals(pairs: dict) -> Object:
            quantities = defaultdict(list)
            for (_, item), qty in pairs.items():
                quantities[base_unit(source.items[item]["stock_uom"])].append(qty)
            return {
                unit: decimal_text(exact_sum(values))
                for unit, values in quantities.items()
            }

        summary = {
            "schemaVersion": 1,
            "snapshotRef": source.ref,
            "parts": len(parts),
            "splitReasons": dict(
                Counter(reason for part in parts for reason in part["splitReasons"])
            ),
            "rooms": len(self.state["rooms"]),
            "catalogItems": len(source.items),
            "positivePairs": len(actual),
            "totalsByUnit": totals(source.stock),
            "registerPositivePairs": len(source.register_stock),
            "registerTotalsByUnit": totals(source.register_stock),
            "mappedObservations": counts["observations"],
            "skips": counts["skips"],
            "catalogMedia": counts["media"],
            "projectedUnverifiedMediaItems": self.media.unverified_items,
            "privateReferenceOnlyDigests": len(refs),
            "dispositionsByReason": dict(
                Counter(row["category"] for row in source.gaps)
            ),
            "unexplainedStockPairs": 0,
        }
        write(
            self.output / "expected-stock.private.json",
            [
                {"roomId": room, "itemId": item, "quantity": decimal_text(qty)}
                for (room, item), qty in sorted(expected.items())
            ],
        )
        write(
            self.output / "snapshot-manifest.private.json",
            {
                "schemaVersion": 1,
                "summary": summary,
                "parts": parts,
                "registerSha256": file_sha(self.register),
                "sourcePinsSha256": file_sha(self.pins),
            },
        )
        return summary

    def item_code(self, identifier: str) -> str:
        return self.state["catalog"]["item", identifier]["values"]["code"]


def build_snapshot(
    *,
    uploads: Path,
    register: Path | None,
    catalog: Path,
    projection: Path,
    reconciliation: Path,
    store: Path,
    archives: list[Path],
    history: Path | None,
    output: Path,
    accept_projected_media: bool = False,
) -> Object:
    uploads, output = local_input(uploads), local_input(output)
    require(
        not output.is_relative_to(uploads),
        "snapshot output must be outside the uploads checkout",
    )
    require(
        not output.is_relative_to(local_input(store)),
        "snapshot output must be outside the media store",
    )
    require(
        not any(output.is_relative_to(local_input(root)) for root in archives),
        "snapshot output must be outside the media archives",
    )
    require(
        not output.exists(),
        "snapshot output directory already exists; select a fresh private path",
    )
    source = SnapshotInputs(
        uploads,
        register or uploads / "register/kufang-register.csv",
        catalog,
        projection,
        reconciliation,
        history,
    )
    media = SnapshotMedia(source, store, archives, accept_projected_media)
    output.mkdir(mode=0o700)
    try:
        return SnapshotSeed(source, media, output).write()
    except BaseException:
        # Only the newly created output directory is owned by this invocation.
        shutil.rmtree(output)
        raise
