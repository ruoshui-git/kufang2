"""Cross-check the local uploads sources for a D-065 current-state seed."""

from collections import Counter, defaultdict
from datetime import UTC, datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from .basis import unique_index
from .categories import ERPNEXT_ROOT, category_ref, check_erpnext_root
from .model import (
    InputError,
    Object,
    array,
    base_unit,
    boolean,
    canonical,
    code,
    digest,
    exact_sum,
    integer,
    object_,
    parse,
    quantity,
    records,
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


def optional_text(value, context: str) -> None:
    if value is not None and (not isinstance(value, str) or "\x00" in value):
        raise InputError(f"{context} must be text or null")


def category_parents(rows: dict[str, Object]) -> dict[str, str | None]:
    check_erpnext_root(rows, "parent_item_group")
    parents = {}
    for name, row in rows.items():
        parent = row.get("parent_item_group")
        optional_text(parent, "category.parent_item_group")
        require(not parent or parent in rows, "catalog category parent is missing")
        parents[name] = parent or None
    checked: set[str] = set()
    for name in parents:
        trail: set[str] = set()
        while name is not None and name not in checked:
            require(name not in trail, "catalog category hierarchy contains a cycle")
            trail.add(name)
            name = parents[name]
        checked.update(trail)
    return parents


def text_fields(
    row: Object,
    context: str,
    *,
    required: tuple[str, ...] = (),
    optional: tuple[str, ...] = (),
) -> None:
    for key in required:
        string(row.get(key), f"{context}.{key}")
    for key in optional:
        optional_text(row.get(key), f"{context}.{key}")


def erp_check(value, context: str) -> bool:
    # The ERPNext projection stores Check columns as 0/1. Some snapshots
    # already normalize them to JSON booleans.
    if type(value) is int and value in (0, 1):
        return value == 1
    return boolean(value, context)


def topology(rows: list[Object]) -> tuple[Object, Object]:
    warehouses = unique_index(
        rows, lambda row: string(row.get("name"), "warehouse.name")
    )
    for row in warehouses.values():
        text_fields(
            row,
            "warehouse",
            required=("kind", "label"),
            optional=(
                "parent",
                "local_label",
                "short_label",
                "full_label",
                "path",
                "native_name",
            ),
        )
        boolean(row.get("direct"), "warehouse.direct")
    physical = {
        name: row
        for name, row in warehouses.items()
        if row["kind"] in {"room", "area", "shelf"} and not row["direct"]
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
        parent = visit(row["parent"]) if row.get("parent") in physical else None
        label = string(row.get("local_label") or row["label"], "warehouse label")
        segment = string(row.get("short_label") or label, "warehouse path component")
        require("/" not in segment, "warehouse path component needs a reviewed mapping")
        path = f"{parent}/{segment}" if parent else segment
        require(path not in places, "warehouse paths are ambiguous")
        kind = row["kind"] if parent else "temple"
        require(
            row["kind"] not in {"room", "shelf"} or parent is not None,
            "storage place lacks a physical parent",
        )
        places[path] = {
            "kind": kind,
            "sourceKey": f"uploads-warehouse:{name}",
            "label": label,
            "storable": kind in {"room", "shelf"},
        }
        if parent:
            places[path]["parent"] = parent
        if kind == "shelf":
            require(
                places[parent]["kind"] in {"room", "shelf"},
                "shelf lacks a parent room",
            )
            places[path]["room"] = places[parent].get("room", parent)
        for alias in (
            name,
            path,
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
        if row["direct"] and row.get("parent") in paths:
            for alias in (name, row.get("path"), row.get("native_name")):
                if alias:
                    aliases[alias].add(paths[row["parent"]])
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
            string(recon.get("catalog_used"), "reconciliation.catalog_used")
            == local_input(catalog).relative_to(self.uploads).as_posix(),
            "reconciliation must refer to the selected catalog export",
        )
        require(
            boolean(verified.get("ok"), "verify.ok")
            and string(self.projected.get("stock_mode"), "projection.stock_mode")
            == string(verified.get("stock_mode"), "verify.stock_mode")
            == "initial_count"
            and all(
                digest(self.projected.get(key), f"projection.{key}")
                == digest(verified.get(key), f"verify.{key}")
                for key in ("package_sha256", "stock_intent_sha256")
            ),
            "initial-count projection lacks a matching successful verification",
        )
        taken_at = string(catalog_data["taken_at"], "catalog export instant")
        clock = datetime.strptime(taken_at, "%Y%m%dT%H%M%SZ").replace(tzinfo=UTC)
        self.clock = clock.astimezone(ZoneInfo("America/New_York"))
        self.ref = "current-state-" + taken_at.lower()
        self.places, self.aliases = topology(
            records(self.projected.get("warehouses"), "warehouses")
        )
        self.rooms = {
            path for path, row in self.places.items() if row["kind"] == "room"
        }
        require(bool(self.rooms), "initial-count projection contains no rooms")
        self.items = unique_index(
            records(catalog_data.get("items"), "catalog items"),
            lambda row: code(row.get("item_code")),
        )
        self.raw_items = unique_index(
            records(self.projected.get("items"), "projection items"),
            lambda row: code(row.get("item_code")),
        )
        raw_categories = unique_index(
            records(self.projected.get("item_groups"), "projection item groups"),
            lambda row: string(row.get("name"), "category.name"),
        )
        self.lots = unique_index(
            records(self.projected.get("batches"), "projection batches"),
            lambda row: string(row.get("name"), "batch.name"),
        )
        parents = category_parents(raw_categories)
        for row in self.lots.values():
            code(row.get("item"))
            optional_text(row.get("expiry_date"), "batch.expiry_date")
        self.item_refs: dict[str, str] = {}
        self.projection = defaultdict(list)
        self.stock_by_place = self.check_stock(raw_categories)
        self.category_parents = {
            name: category_ref(parent)
            for name, parent in parents.items()
            if name != ERPNEXT_ROOT
        }
        self.item_categories = {
            code: category_ref(item["category"]) for code, item in self.items.items()
        }
        room_amounts = defaultdict(list)
        for (place, item), qty in self.stock_by_place.items():
            room_amounts[self.parent_room(place), item].append(qty)
        self.stock = {
            pair: exact_sum(amounts) for pair, amounts in room_amounts.items()
        }
        self.stock_by_room = {room: {} for room in self.rooms}
        for (place, item), qty in self.stock_by_place.items():
            self.stock_by_room[self.parent_room(place)][place, item] = qty
        rows = register_rows(self.register)
        self.sources = unique_index(
            records(recon.get("entries"), "reconciliation entries"),
            lambda row: string(row.get("entry_id"), "reconciliation.entry_id"),
        )
        for row in self.sources.values():
            text_fields(
                row,
                "reconciliation entry",
                required=("collection_id", "item_id", "status"),
                optional=("item_code", "warehouse"),
            )
            if row.get("live_balance") is not None:
                quantity(row["live_balance"], aggregate=True)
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
            supplements
            == {
                code(row.get("item_code"))
                for row in records(recon.get("no_capture_source"), "no Capture source")
            }
            and supplements <= self.items.keys(),
            "register and reconciliation no-Capture-source items differ",
        )
        self.register_stock = self.check_register(register_index, supplements)
        self.collect_observations(register_index)
        self.history = self.history_pins(history)
        self.catalog_files = (
            self.original_files(catalog_data["files"], "catalog files")
            if "files" in catalog_data
            else None
        )
        files = records(self.projected.get("files"), "projection files")
        self.attachment_rows = self.original_files(files, "projection files")
        self.variants = len(files) - len(self.attachment_rows)
        counts = Counter(row["attached_to_name"] for row in self.attachment_rows)
        require(
            counts
            == Counter({key: row["photo_count"] for key, row in self.items.items()}),
            "archived source-original counts disagree with the catalog",
        )

    def original_files(self, value, context: str) -> list[Object]:
        originals = []
        for row in records(value, context):
            optional_text(row.get("attached_to_field"), "attachment.attached_to_field")
            if row.get("attached_to_field") == "ti_image_variant":
                continue
            owner = code(row.get("attached_to_name"))
            require(
                owner in self.items, "attachment refers to an item outside the catalog"
            )
            originals.append(row)
        return originals

    def read(self, label: str, path: Path) -> bytes:
        resolved = local_input(path)
        content = resolved.read_bytes()
        self.pins[label] = {"path": str(resolved), "sha256": sha(content)}
        return content

    def document(self, label: str, path: Path) -> Object:
        return object_(parse(self.read(label, path)), label)

    def parent_room(self, place: str) -> str:
        return self.places[place].get("room", place)

    def holding_places(self, value: str | None) -> set[str]:
        return {
            path
            for path in self.aliases.get(value, set())
            if self.places[path]["kind"] in {"room", "shelf"}
        }

    def location(self, value: str) -> str | None:
        places = self.holding_places(value)
        return next(iter(places)) if len(places) == 1 else None

    def room(self, value: str | None) -> str | None:
        rooms = {self.parent_room(place) for place in self.holding_places(value)}
        return next(iter(rooms)) if len(rooms) == 1 else None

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
        if item not in self.items:
            raise InputError("stock references an unknown catalog item")
        unit = base_unit(self.items[item]["stock_uom"])
        return quantity(value, UNIT_SCALES[unit], aggregate=aggregate)

    def check_stock(self, raw_categories: dict[str, Object]) -> dict:
        require(
            self.items.keys() == self.raw_items.keys(),
            "catalog and projection item sets differ",
        )
        stock = {}
        for key, item in self.items.items():
            raw = self.raw_items[key]
            text_fields(
                item,
                "catalog item",
                required=("item_name", "stock_uom", "ti_import_ref", "category"),
                optional=("notes",),
            )
            text_fields(
                raw,
                "projection item",
                required=("item_name", "stock_uom", "ti_import_ref", "item_group"),
                optional=("description", "image"),
            )
            disabled = boolean(item.get("disabled"), "catalog item.disabled")
            raw_disabled = erp_check(raw.get("disabled"), "projection item.disabled")
            raw["has_batch_no"] = erp_check(
                raw.get("has_batch_no"), "projection item.has_batch_no"
            )
            serial = erp_check(
                raw.get("has_serial_no"), "projection item.has_serial_no"
            )
            integer(item.get("photo_count"), "catalog item.photo_count")
            require(
                all(
                    item[name] == raw[name]
                    for name in ("item_name", "stock_uom", "ti_import_ref")
                )
                and disabled == raw_disabled
                and item["category"] == raw["item_group"]
                and item["category"] in raw_categories,
                "catalog item metadata disagrees with the initial-count projection",
            )
            require(
                not serial,
                "serial stock requires a reviewed tracked-unit mapping",
            )
            base_unit(item["stock_uom"])
            self.item_refs[key] = string(item["ti_import_ref"], "item import reference")
            if item.get("notes") != raw.get("description"):
                self.gap(
                    "catalog_note_differs_from_prior_reviewed_snapshot",
                    (key,),
                    "Use the current catalog note. The older stock projection has a different note.",
                )
            for balance in records(item.get("balances"), "catalog balances"):
                place = self.location(
                    string(balance.get("warehouse"), "catalog balance.warehouse")
                )
                pair = place, key
                qty = self.amount(key, balance["qty"], aggregate=True)
                require(
                    place is not None and pair not in stock and qty > 0,
                    "invalid or duplicate positive catalog balance",
                )
                require(not disabled, "retired item has positive stock")
                stock[pair] = qty
        require(
            len(set(self.item_refs.values())) == len(self.items),
            "duplicate item import reference",
        )
        projected_places = set()
        initial = object_(self.projected.get("initial_count"), "initial_count")
        for location, row in object_(
            initial.get("rooms"), "initial-count rooms"
        ).items():
            place = self.location(string(location, "initial-count location"))
            require(
                place is not None and place not in projected_places,
                "initial-count location identity is ambiguous",
            )
            projected_places.add(place)
            for balance in records(
                object_(row, "initial-count room").get("balances"),
                "initial-count balances",
            ):
                key = code(balance.get("item_code"))
                qty = self.amount(key, balance["qty"])
                require(qty > 0, "initial-count balances must be positive")
                ref = balance.get("batch_no")
                optional_text(ref, "initial-count balance.batch_no")
                require(
                    bool(ref) == self.raw_items[key]["has_batch_no"],
                    "initial-count lot tracking disagrees with the item",
                )
                if ref:
                    require(
                        ref in self.lots
                        and self.lots[ref]["item"] == key
                        and bool(self.lots[ref].get("expiry_date")),
                        "lot lacks the expected item or expiry",
                    )
                self.projection[place, key].append(balance)
        require(
            {self.parent_room(place) for place in projected_places} == self.rooms,
            "initial-count room scope is incomplete",
        )
        require(
            stock
            == {
                pair: exact_sum(self.amount(pair[1], row["qty"]) for row in rows)
                for pair, rows in self.projection.items()
            },
            "catalog and initial-count balances differ",
        )
        bins = {}
        for row in records(self.projected.get("bins"), "projection bins"):
            location = string(row.get("warehouse"), "bin.warehouse")
            key = code(row.get("item_code"))
            amount = self.amount(key, row.get("actual_qty"), aggregate=True)
            if not amount:
                continue
            place = self.location(location)
            require(
                place is not None and (place, key) not in bins,
                "initial-count bin identity is ambiguous",
            )
            bins[place, key] = amount
        require(bins == stock, "catalog and initial-count bins differ")
        return stock

    def check_register(
        self, register: dict[str, Object], supplements: set[str]
    ) -> dict:
        reported = defaultdict(dict)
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
            room = self.room(src.get("warehouse"))
            qty = self.amount(key, row["线上数量(本房间)"], aggregate=True)
            require(
                room is not None
                and qty == self.amount(key, src.get("live_balance"), aggregate=True)
                and base_unit(row["单位(线上)"])
                == base_unit(self.items[key]["stock_uom"]),
                "register and reconciliation balance, unit or room differs",
            )
            require(
                reported[room, key].setdefault(self.location(src["warehouse"]), qty)
                == qty,
                "register reports conflicting balances for one stock position",
            )

        stock = {}
        for (room, item), positions in reported.items():
            total = self.stock.get((room, item), 0)
            if len(positions) == 1 and next(iter(positions.values())) == total:
                # The original register also reports room totals on its single
                # warehouse row, including when stock lives on shelves.
                if total:
                    stock[room, item] = total
                continue
            require(
                None not in positions
                and all(
                    self.stock_by_place.get((place, item), 0) == qty
                    for place, qty in positions.items()
                )
                and exact_sum(positions.values()) == total,
                "register and catalog balances differ",
            )
            if total:
                stock[room, item] = total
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
            collection = object_(document.get("collection"), "Capture collection")
            text_fields(
                collection, "Capture collection", required=("id",), optional=("name",)
            )
            if "revision" in collection:
                integer(collection["revision"], "Capture collection.revision", 1)
            require(
                self.collections.setdefault(collection["id"], collection) == collection,
                "conflicting Capture collection",
            )
            for row in records(document.get("entries"), "Capture collection entries"):
                text_fields(
                    row, "Capture entry", required=("id", "collection_id", "item_id")
                )
                integer(row.get("revision"), "Capture entry.revision", 1)
                require(
                    entries.setdefault(row["id"], (owner, row)) == (owner, row),
                    "conflicting Capture entry",
                )
        self.photos = {}
        self.photo_owners = defaultdict(set)
        photos_by_item = defaultdict(set)
        self.conflicting_photos = set()
        for owner, document in self.capture_documents("items"):
            raw_item = object_(document.get("item"), "Capture item")
            item = string(raw_item.get("id"), "Capture item.id")
            for photo in records(document.get("photos"), "Capture photos"):
                text_fields(
                    photo,
                    "Capture photo",
                    required=("id", "item_id"),
                    optional=("sha256", "deleted_at"),
                )
                if photo.get("deleted_at"):
                    continue
                if photo.get("sha256"):
                    digest(photo["sha256"], "Capture original digest")
                require(
                    photo["item_id"] == item, "Capture photo and source item differ"
                )
                photo_id = photo["id"]
                if self.photos.setdefault(photo_id, (owner, photo)) != (owner, photo):
                    self.conflicting_photos.add(photo_id)
                photos_by_item[owner, item].add(photo_id)
        refs = defaultdict(set)
        ledger = self.document("ledger", self.uploads / "ledger/capture-ledger.json")
        for row in records(ledger.get("entries"), "Capture ledger entries"):
            text_fields(
                row, "Capture ledger entry", required=("entry_id",), optional=("batch",)
            )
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
            if spec["contributesStock"] and any(
                place != room and key == item for place, key in self.stock_by_room[room]
            ):
                spec["wholeRoomStock"] = True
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
            paths = sorted(
                {
                    string(path, "archived review document path")
                    for path in array(
                        archives.get(ref, []), "archived review documents"
                    )
                }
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
