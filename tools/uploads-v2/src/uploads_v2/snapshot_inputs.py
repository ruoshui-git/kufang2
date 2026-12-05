"""Cross-check the local uploads sources for a D-065 current-state seed."""

from collections import Counter, defaultdict
from datetime import UTC, datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from .basis import unique_index
from .model import (
    InputError,
    Object,
    base_unit,
    canonical,
    code,
    digest,
    exact_sum,
    object_,
    parse,
    quantity,
    sha,
    stable,
    string,
)
from .observations import STATUSES, TEXT_FIELDS, register_status
from .source import child, register_rows

UNIT_SCALES = {"ea": 0, "lb": 6}
SKIPPED_STATUSES = {"excluded", "deferred", "pending"}


def require(condition: bool, message: str) -> None:
    if not condition:
        raise InputError(message, "SNAPSHOT_MISMATCH")


def local_input(path: Path) -> Path:
    path = path.resolve()
    if {"credentials", "backups"} & set(path.parts):
        raise InputError("snapshot inputs must be outside credentials/ and backups/")
    return path


def topology(rows: list[Object]) -> tuple[Object, Object]:
    warehouses = unique_index(rows, lambda row: row["name"])
    physical = {
        name: row
        for name, row in warehouses.items()
        if row["kind"] in {"room", "area"} and not row["direct"]
    }
    places: Object = {}
    aliases = defaultdict(set)
    paths: dict[str, str] = {}
    visiting: set[str] = set()

    def visit(name: str) -> str:
        if name in paths:
            return paths[name]
        require(name not in visiting, "warehouse hierarchy contains a cycle")
        visiting.add(name)
        row = physical[name]
        parent = visit(row["parent"]) if row["parent"] in physical else None
        label = string(row.get("local_label") or row["label"], "warehouse label")
        segment = string(row.get("short_label") or label, "warehouse path component")
        require("/" not in segment, "warehouse path component needs a reviewed mapping")
        path = f"{parent}/{segment}" if parent else segment
        require(path not in places, "warehouse paths are ambiguous")
        kind = row["kind"] if parent else "temple"
        require(
            row["kind"] != "room" or parent is not None, "room lacks a physical parent"
        )
        places[path] = {
            "kind": kind,
            "sourceKey": f"uploads-warehouse:{name}",
            "label": label,
            "storable": kind == "room",
        }
        if parent:
            places[path]["parent"] = parent
        for alias in (
            name,
            segment,
            label,
            *(row.get(key) for key in ("label", "full_label", "path", "native_name")),
        ):
            if isinstance(alias, str) and alias:
                aliases[alias].add(path)
        paths[name] = path
        visiting.remove(name)
        return path

    for name in sorted(physical):
        visit(name)
    for name, row in warehouses.items():
        if row["direct"] and row["parent"] in paths:
            aliases[name].add(paths[row["parent"]])
    return places, dict(aliases)


class SnapshotInputs:
    def __init__(
        self,
        uploads: Path,
        register: Path,
        catalog: Path,
        projection: Path,
        reconciliation: Path,
        history: Path | None,
    ) -> None:
        self.uploads = local_input(uploads)
        self.pins: Object = {}
        self.gaps: list[Object] = []
        self.register = self.read("register", register)
        catalog_data = self.document("catalog", catalog)
        self.projected = self.document("initialCount", projection)
        verified = self.document("verify", projection.with_name("verify.json"))
        recon = self.document("reconciliation", reconciliation)
        require(
            recon["catalog_used"]
            == local_input(catalog).relative_to(self.uploads).as_posix(),
            "reconciliation must refer to the selected catalog export",
        )
        require(
            verified["ok"] is True
            and self.projected["stock_mode"]
            == verified["stock_mode"]
            == "initial_count"
            and all(
                digest(self.projected[key], key) == verified[key]
                for key in ("package_sha256", "stock_intent_sha256")
            ),
            "initial-count projection lacks a matching successful verification",
        )
        taken_at = string(catalog_data["taken_at"], "catalog export instant")
        clock = datetime.strptime(taken_at, "%Y%m%dT%H%M%SZ").replace(tzinfo=UTC)
        self.clock = clock.astimezone(ZoneInfo("America/New_York"))
        self.ref = "current-state-" + taken_at.lower()
        self.places, self.aliases = topology(self.projected["warehouses"])
        self.rooms = {
            path for path, row in self.places.items() if row["kind"] == "room"
        }
        require(bool(self.rooms), "initial-count projection contains no rooms")
        self.items = unique_index(
            catalog_data["items"], lambda row: code(row["item_code"])
        )
        self.raw_items = unique_index(
            self.projected["items"], lambda row: row["item_code"]
        )
        self.categories = unique_index(
            self.projected["item_groups"], lambda row: row["name"]
        )
        self.lots = unique_index(self.projected["batches"], lambda row: row["name"])
        self.item_refs: dict[str, str] = {}
        self.projection = defaultdict(list)
        self.stock = self.check_stock()
        self.stock_by_room = {room: {} for room in self.rooms}
        for (room, item), qty in self.stock.items():
            self.stock_by_room[room][item] = qty
        rows = register_rows(self.register)
        self.sources = unique_index(recon["entries"], lambda row: row["entry_id"])
        register_index = unique_index(
            [row for row in rows if row["entry_id"]], lambda row: row["entry_id"]
        )
        require(
            register_index.keys() == self.sources.keys(),
            "register and reconciliation observation IDs differ",
        )
        supplements = {
            row["Item 编号"] for row in rows if row["状态"] == "no_capture_source"
        }
        require(
            supplements == {row["item_code"] for row in recon["no_capture_source"]}
            and supplements <= self.items.keys(),
            "register and reconciliation no-Capture-source items differ",
        )
        self.register_stock = self.check_register(register_index, supplements)
        self.collect_observations(register_index)
        self.history = self.history_pins(history)
        self.attachment_rows = [
            row
            for row in self.projected["files"]
            if row["attached_to_field"] != "ti_image_variant"
        ]
        self.variants = len(self.projected["files"]) - len(self.attachment_rows)
        counts = Counter(row["attached_to_name"] for row in self.attachment_rows)
        require(
            counts
            == Counter({key: row["photo_count"] for key, row in self.items.items()}),
            "archived source-original counts disagree with the catalog",
        )

    def read(self, label: str, path: Path) -> bytes:
        resolved = local_input(path)
        content = resolved.read_bytes()
        self.pins[label] = {"path": str(resolved), "sha256": sha(content)}
        return content

    def document(self, label: str, path: Path) -> Object:
        return object_(parse(self.read(label, path)), label)

    def room(self, value: str | None) -> str | None:
        candidates = self.rooms & self.aliases.get(value, set())
        return next(iter(candidates)) if len(candidates) == 1 else None

    def gap(
        self,
        category: str,
        keys: tuple[str, ...],
        reason: str,
        room: str | None = None,
        disposition: str = "skip",
        **details,
    ) -> None:
        self.gaps.append(
            {
                "rowId": stable("snapshot-disposition", category, *keys),
                "category": category,
                "sourceKey": keys,
                "reason": reason,
                "room": room,
                "disposition": disposition,
                **details,
            }
        )

    def amount(self, item: str, value, *, aggregate: bool = False):
        unit = base_unit(self.items[item]["stock_uom"])
        return quantity(value, UNIT_SCALES[unit], aggregate=aggregate)

    def check_stock(self) -> dict:
        require(
            self.items.keys() == self.raw_items.keys(),
            "catalog and projection item sets differ",
        )
        stock = {}
        for key, item in self.items.items():
            raw = self.raw_items[key]
            require(
                all(
                    item[name] == raw[name]
                    for name in ("item_name", "stock_uom", "disabled", "ti_import_ref")
                )
                and item["category"] == raw["item_group"]
                and item["category"] in self.categories,
                "catalog item metadata disagrees with the initial-count projection",
            )
            require(
                not raw["has_serial_no"],
                "serial stock requires a reviewed tracked-unit mapping",
            )
            base_unit(item["stock_uom"])
            self.item_refs[key] = string(item["ti_import_ref"], "item import reference")
            if item["notes"] != raw["description"]:
                self.gap(
                    "catalog_note_differs_from_prior_reviewed_snapshot",
                    (key,),
                    "Use the current catalog note. The older stock projection has a different note.",
                )
            for balance in item["balances"]:
                room = self.room(balance["warehouse"])
                pair = room, key
                qty = self.amount(key, balance["qty"], aggregate=True)
                require(
                    room is not None and pair not in stock and qty > 0,
                    "invalid or duplicate positive catalog balance",
                )
                require(not item["disabled"], "retired item has positive stock")
                stock[pair] = qty
        require(
            len(set(self.item_refs.values())) == len(self.items),
            "duplicate item import reference",
        )
        projected_rooms = set()
        for location, row in self.projected["initial_count"]["rooms"].items():
            room = self.room(location)
            require(
                room is not None and room not in projected_rooms,
                "initial-count room identity is ambiguous",
            )
            projected_rooms.add(room)
            for balance in row["balances"]:
                key = balance["item_code"]
                qty = self.amount(key, balance["qty"])
                require(qty > 0, "initial-count balances must be positive")
                ref = balance["batch_no"]
                require(
                    bool(ref) == bool(self.raw_items[key]["has_batch_no"]),
                    "initial-count lot tracking disagrees with the item",
                )
                if ref:
                    require(
                        self.lots[ref]["item"] == key
                        and bool(self.lots[ref]["expiry_date"]),
                        "lot lacks the expected item or expiry",
                    )
                self.projection[room, key].append(balance)
        require(projected_rooms == self.rooms, "initial-count room scope is incomplete")
        require(
            stock
            == {
                pair: exact_sum(self.amount(pair[1], row["qty"]) for row in rows)
                for pair, rows in self.projection.items()
            },
            "catalog and initial-count balances differ",
        )
        bins = {}
        for row in self.projected["bins"]:
            if not row["actual_qty"]:
                continue
            room = self.room(row["warehouse"])
            key = row["item_code"]
            require(
                room is not None and (room, key) not in bins,
                "initial-count bin identity is ambiguous",
            )
            bins[room, key] = self.amount(key, row["actual_qty"], aggregate=True)
        require(bins == stock, "catalog and initial-count bins differ")
        return stock

    def check_register(
        self, register: dict[str, Object], supplements: set[str]
    ) -> dict:
        stock = {}
        for entry, row in register.items():
            src = self.sources[entry]
            key = row["Item 编号"]
            require(
                (row["状态"], key) == (src["status"], src.get("item_code") or ""),
                "register and reconciliation item or status differs",
            )
            if not row["线上数量(本房间)"]:
                continue
            # The register's display room is Capture text. The reconciliation
            # carries the resolved warehouse for the online quantity.
            room = self.room(src["warehouse"])
            qty = self.amount(key, row["线上数量(本房间)"], aggregate=True)
            require(
                room is not None
                and qty == self.amount(key, src["live_balance"], aggregate=True)
                and base_unit(row["单位(线上)"])
                == base_unit(self.items[key]["stock_uom"]),
                "register and reconciliation balance, unit or room differs",
            )
            require(
                self.stock.get((room, key), 0) == qty,
                "register and catalog balances differ",
            )
            if qty:
                stock[room, key] = qty
        for room, item in sorted(self.stock.keys() - stock.keys()):
            require(
                item in supplements,
                "a catalog balance is missing from the register without a no-Capture-source disposition",
            )
            self.gap(
                "quantity_absent_from_register_no_capture_source",
                (room, item),
                "Use the matching catalog and verified initial-count quantity for this no-Capture-source item.",
                room,
            )
        return stock

    def capture_documents(self, kind: str):
        for path in sorted((self.uploads / "capture").glob(f"*/{kind}/*.json")):
            relative = path.relative_to(self.uploads).as_posix()
            # child rejects traversal outside the uploads tree, including symlinks.
            yield path.parts[-3], self.document(relative, child(self.uploads, relative))

    def collect_observations(self, register: dict[str, Object]) -> None:
        self.collections = {}
        entries = {}
        for owner, document in self.capture_documents("collections"):
            collection = document["collection"]
            require(
                self.collections.setdefault(collection["id"], collection) == collection,
                "conflicting Capture collection",
            )
            for row in document["entries"]:
                require(
                    entries.setdefault(row["id"], (owner, row)) == (owner, row),
                    "conflicting Capture entry",
                )
        self.photos = {}
        self.photo_owners = defaultdict(set)
        photos_by_item = defaultdict(set)
        self.conflicting_photos = set()
        for owner, document in self.capture_documents("items"):
            item = document["item"]["id"]
            for photo in document["photos"]:
                if photo.get("deleted_at"):
                    continue
                require(
                    photo["item_id"] == item, "Capture photo and source item differ"
                )
                photo_id = photo["id"]
                if self.photos.setdefault(photo_id, (owner, photo)) != (owner, photo):
                    self.conflicting_photos.add(photo_id)
                photos_by_item[owner, item].add(photo_id)
        refs = defaultdict(set)
        ledger = self.document("ledger", self.uploads / "ledger/capture-ledger.json")
        for row in ledger["entries"]:
            if row.get("batch"):
                refs[row["entry_id"]].add(row["batch"])
        claimed = defaultdict(set)
        for entry, source in self.sources.items():
            if entry not in entries:
                continue
            _, raw = entries[entry]
            require(
                (raw["collection_id"], raw["item_id"])
                == (source["collection_id"], source["item_id"]),
                "Capture entry disagrees with the register reconciliation",
            )
            if room := self.room(source.get("warehouse")):
                claimed[raw["collection_id"]].add(room)
        self.collection_places = {
            key: next(iter(rooms)) for key, rooms in claimed.items() if len(rooms) == 1
        }
        self.observations: dict[str, Object] = {}
        self.unmapped = {}
        self.observation_batches = {}
        self.collection_batches = defaultdict(set)
        for entry, row in sorted(register.items()):
            source = self.sources[entry]
            collection = source["collection_id"]
            item = row["Item 编号"]
            room = self.room(source.get("warehouse"))
            status = register_status(row["状态"])
            if row["批次"]:
                refs[entry].add(row["批次"])
            self.observation_batches[entry] = sorted(refs[entry])
            self.collection_batches[collection].update(refs[entry])
            if entry in entries:
                owner, raw = entries[entry]
                for photo_id in photos_by_item[owner, raw["item_id"]]:
                    self.photo_owners[photo_id].add(entry)
            reason = None
            if entry not in entries:
                reason = (
                    "observation_without_current_capture_entry",
                    "The register observation has no current Capture entry.",
                )
            elif room is None or collection not in self.collection_places:
                reason = (
                    "observation_without_reviewed_current_room",
                    "The register observation has no authoritative current room and collection mapping.",
                )
            elif status not in STATUSES:
                reason = (
                    "observation_status_unmapped",
                    "The register observation status has no native mapping.",
                )
            elif item and item not in self.items:
                reason = (
                    "observation_item_unmapped",
                    "The register observation refers to an item absent from the current catalog.",
                )
            if reason:
                self.unmapped[entry] = row["状态"]
                self.gap(reason[0], (entry,), reason[1], room)
                continue
            reason_text = row.get("排除原因") or None
            if status in SKIPPED_STATUSES and not reason_text:
                reason_text = "The register records this disposition without a reason. Preserve the status and source text for review."
                self.gap(
                    "observation_exclusion_reason_unavailable",
                    (entry,),
                    reason_text,
                    room,
                )
            spec = {
                "collection": collection,
                "location": room,
                "status": status,
                "sourceRevision": str(entries[entry][1]["revision"]),
                "sourceText": {
                    name: row.get(column) or None
                    for name, (_, column) in TEXT_FIELDS.items()
                },
                "contributesStock": status == "imported" and (room, item) in self.stock,
            }
            if item:
                spec["item"] = self.item_refs[item]
            if reason_text:
                spec["reason"] = reason_text
            if row.get("导入后修改"):
                spec["followUp"] = row["导入后修改"]
            if status == "imported" and not spec["contributesStock"]:
                self.gap(
                    "imported_observation_without_positive_current_pair",
                    (entry,),
                    "Keep the imported observation as provenance. Its room has no positive current balance for the item.",
                    room,
                    "reference-only",
                )
            self.observations[entry] = spec

    def history_pins(self, history: Path | None) -> Object:
        archives = self.document("historyReview", history) if history else {}
        refs = {ref for values in self.observation_batches.values() for ref in values}
        require(
            archives.keys() <= refs,
            "history review names a batch absent from the register and ledger",
        )
        result = {}
        for ref in sorted(refs):
            require(
                Path(ref).name == ref and ref not in (".", ".."),
                "invalid historical batch reference",
            )
            folder = child(self.uploads, f"batches/{ref}")
            paths = sorted(set(archives.get(ref, [])))
            require(
                all(isinstance(path, str) for path in paths),
                "invalid archived review document path",
            )
            config = folder / "batch.json"
            record = {}
            if config.is_file():
                label = f"history/{ref}/batch.json"
                batch = self.document(label, config)
                record["configDigest"] = self.pins[label]["sha256"]
                if value := batch.get("package_sha256"):
                    record["packageDigest"] = digest(value, "historical package digest")
            if paths:
                documents = {}
                for path in paths:
                    label = f"history/{ref}/{path}"
                    self.read(label, child(folder, path))
                    documents[path] = self.pins[label]["sha256"]
                record["archiveReviewInputDigest"] = sha(canonical(documents))
                record["archiveReviewInputs"] = documents
            if not record:
                self.gap(
                    "historical_batch_review_digest_unavailable",
                    (ref,),
                    "Keep the historical batch reference. No local reviewed package or reviewed archive document was provided.",
                    disposition="reference-only",
                )
            result[ref] = record
        return result
