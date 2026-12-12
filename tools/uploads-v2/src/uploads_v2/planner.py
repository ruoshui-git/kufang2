"""Build the normalized M5 plan from a verified package and one guarded basis."""

from __future__ import annotations

import re
from calendar import monthrange
from dataclasses import dataclass, field
from datetime import date
from typing import Any

from .basis import Basis, BasisClient, Identities, Selection, fetch_basis, unique_index
from .categories import ERPNEXT_ROOT, category_ref, check_erpnext_root
from .model import (
    MAX_BODY,
    MAX_ROWS,
    SYSTEM,
    InputError,
    JsonBodyLimit,
    Object,
    array,
    base_unit,
    boolean,
    canonical,
    code,
    ident,
    integer,
    object_,
    quantity,
    records,
    review_digest,
    stable,
    string,
    wire_targets,
)
from .projection import Projection
from .source import Inputs

CODE_TOKEN = re.compile(r"\{\{code:([^{}]+)}}")
EXACT_DAY = re.compile(r"[0-9]{4}-[0-9]{2}-[0-9]{2}")
EXACT_MONTH = re.compile(r"[0-9]{4}-[0-9]{2}")


def expiry(allocation: Object) -> Object:
    value = allocation.get("expiry_date")
    note = allocation.get("source_note")
    first = last = None
    if isinstance(value, str) and EXACT_DAY.fullmatch(value):
        first = last = date.fromisoformat(value).isoformat()
        precision = "day"
    elif isinstance(value, str) and EXACT_MONTH.fullmatch(value):
        first = date.fromisoformat(f"{value}-01").isoformat()
        last = f"{value}-{monthrange(int(value[:4]), int(value[5:]))[1]:02d}"
        precision = "month"
    elif allocation.get("precision") == "unknown":
        precision = "unknown"
        if value is not None:
            note = string(value, "reviewed unknown expiry source text")
    else:
        raise InputError("uncertain expiry requires an explicitly reviewed unknown lot")
    manufactured = allocation.get(
        "manufactured_on", allocation.get("manufacturing_date")
    )
    if manufactured is not None:
        if not isinstance(manufactured, str) or not EXACT_DAY.fullmatch(manufactured):
            raise InputError("manufacture date must be a reviewed exact day")
        manufactured = date.fromisoformat(manufactured).isoformat()
    return {
        "precision": precision,
        "first": first,
        "last": last,
        "sourceNote": note,
        "manufacturedOn": manufactured,
    }


def safe_ref(value: Any, context: str) -> str:
    text = string(value, context)
    if "://" in text or text.startswith("/") or "\\" in text or ".." in text.split("/"):
        raise InputError(f"{context} must use a logical source identity")
    return text


@dataclass
class Planner:
    inputs: Inputs
    part: str | None
    ids: Identities = field(init=False)
    basis: Basis = field(init=False)
    selection: Selection = field(default_factory=Selection)
    changes: dict[tuple[str, str], Object] = field(default_factory=dict)
    new_items: dict[str, Object] = field(init=False)
    categories: dict[str, Object] = field(init=False)
    reuse: dict[str, str] = field(default_factory=dict)
    item_refs: dict[str, str] = field(default_factory=dict)
    new_places: set[str] = field(default_factory=set)
    new_rooms: set[str] = field(default_factory=set)
    room_paths: dict[str, str] = field(default_factory=dict)
    lots: dict[tuple[str, str], str] = field(default_factory=dict)
    created_lots: dict[str, Object] = field(default_factory=dict)
    moves: Object = field(init=False)
    corrections: list[Object] = field(init=False)
    updates: Object = field(init=False)
    stock_targets: list[Object] = field(init=False)

    def __post_init__(self) -> None:
        self.ids = Identities(self.inputs.mapping)
        config = self.inputs.config
        mode = config.get("stock_mode", "transactions")
        if mode not in ("initial_count", "transactions"):
            raise InputError("unsupported uploads stock mode")
        if (
            mode == "transactions"
            and self.inputs.mapping.get("legacyProjection") is not True
        ):
            raise InputError(
                "legacy transaction inputs require reviewed offline projection"
            )
        package = self.inputs.package
        self.new_items = unique_index(
            package.fixture("new_items"), lambda row: row["seed_key"]
        )
        self.categories = unique_index(
            package.fixture("categories", optional=True),
            lambda row: string(row.get("name"), "category label"),
        )
        check_erpnext_root(self.categories, "parent")
        for ref, row in self.categories.items():
            previous = row.get("rename_from")
            if previous == ERPNEXT_ROOT or (ref == ERPNEXT_ROOT and previous):
                raise InputError(
                    "ERPNext item-group root cannot take part in a reviewed rename"
                )
        self.categories.pop(ERPNEXT_ROOT, None)
        self.stock_targets = package.fixture("stock_targets")
        self.moves = object_(
            self.inputs.extras.get("movements_file", {}), "movements file"
        )
        correction_file = object_(
            self.inputs.extras.get("opening_corrections_file", {"corrections": []}),
            "opening corrections file",
        )
        self.corrections = records(
            correction_file["corrections"], "opening corrections"
        )
        self.updates = object_(
            self.inputs.extras.get("existing_item_updates_file", {}),
            "existing item updates",
        )
        overrides = object_(
            config.get("reuse_item_code_override", {}), "reuse override"
        )
        for row in package.fixture("reuse_existing_items"):
            ref = string(row.get("old_seed_key"), "reuse source key")
            item_code = code(
                overrides.get(ref, row.get("verified_production_item_code"))
            )
            if self.reuse.setdefault(ref, item_code) != item_code:
                raise InputError("one reuse reference resolves to multiple item codes")
        for path, row in self.ids.paths.items():
            if row["kind"] == "room":
                self.room_paths[self.ids.place_ids[path]] = path
        if set(self.new_items) & set(self.reuse):
            raise InputError("source key is both a new and reused item")

    def locate(self, ref: str) -> tuple[str, str]:
        return self.ids.locate(string(ref, "source location reference"))

    def select_place(self, path: str, trail: frozenset[str] = frozenset()) -> None:
        if path in trail:
            raise InputError("reviewed place hierarchy has a cycle")
        row = self.ids.paths[path]
        identifier = self.ids.place_ids[path]
        if "id" in row:
            self.selection.catalog.add(("place", "id", identifier))
            return
        self.new_places.add(path)
        kind, parent = row["kind"], row.get("parent")
        allowed = {
            "temple": (),
            "area": ("temple", "area"),
            "room": ("temple", "area"),
            "shelf": ("room", "shelf"),
        }[kind]
        if (
            (parent is None and kind != "temple")
            or (
                parent is not None
                and (
                    parent not in self.ids.paths
                    or self.ids.paths[parent]["kind"] not in allowed
                    or parent != path.rpartition("/")[0]
                )
            )
            or (kind == "temple" and "/" in path)
        ):
            raise InputError("reviewed location path or parent kind is incompatible")
        if kind == "room":
            self.new_rooms.add(identifier)
        if parent is not None:
            if kind == "shelf" and self.ids.room_ids[path] != self.ids.room_ids[parent]:
                raise InputError("mapped shelf is outside its declared room")
            self.select_place(parent, trail | {path})

    def select_location(self, ref: str, *, stock: bool = False) -> None:
        path = self.ids.place_path(ref)
        self.select_place(path)
        if stock:
            room, _ = self.locate(ref)
            self.select_place(self.room_paths[room])
            if room not in self.new_rooms:
                self.selection.rooms.add(room)

    def item_selector(self, ref: str) -> tuple[str, str, str] | None:
        row = object_(self.ids.section("items").get(ref, {}), "item mapping")
        if (
            ref in self.new_items
            and "id" not in row
            and row.get("existing") is not True
        ):
            if row.get("code") is None:
                raise InputError(
                    "new product requires an explicit reviewed canonical item code",
                    "MAPPING_GAP",
                )
            return None
        return self.ids.item_selector(ref, self.reuse.get(ref))

    def select_item(self, ref: str) -> None:
        ref = string(ref, "item reference")
        selector = self.item_selector(ref)
        if selector is not None:
            self.selection.catalog.add(selector)

    def select_stock(self) -> None:
        for row in self.inputs.package.fixture("areas", optional=True):
            self.select_location(row.get("short_label") or row["label"])
        for row in self.inputs.package.fixture("warehouses"):
            path = self.ids.place_path(row["short_name"])
            self.select_place(path)
            expected_parent = row.get(
                "parent_path", self.inputs.config.get("warehouse_parent_path")
            )
            # Different native and ERPNext labels need a reviewed alias for their full source path.
            if expected_parent and not isinstance(expected_parent, list):
                raise InputError(
                    "warehouse parent path must be a list of reviewed source segments"
                )
            if expected_parent:
                source_full = "/".join([*expected_parent, row["short_name"]])
                source_paths = self.ids.section("sourcePaths")
                candidate = source_paths.get(source_full, source_full)
                if candidate != path:
                    raise InputError(
                        "source warehouse parent path disagrees with the mapped logical path"
                    )
        for row in self.stock_targets:
            self.select_location(row["warehouse"], stock=True)
            self.select_item(row.get("item_seed_key") or row.get("old_seed_key"))
            for entity, field_name, ref_field in (
                ("lot", "batches", "batch_id"),
                ("unit", "units", "source_ref"),
            ):
                for allocation in records(row.get(field_name, []), field_name):
                    if entity == "unit" and allocation.get("from"):
                        self.select_location(allocation["from"], stock=True)
                    if identifier := self.ids.catalog_id(entity, allocation[ref_field]):
                        self.selection.catalog.add((entity, "id", identifier))
        for row in records(self.moves.get("room_renames", []), "room renames"):
            old, new = self.ids.place_path(row["from"]), self.ids.place_path(row["to"])
            if old != new or "id" not in self.ids.paths[new]:
                raise InputError("room rename must preserve its existing UUID")
            self.select_place(new)
            if row.get("parent_path"):
                parent_ref = "/".join(row["parent_path"])
                self.select_place(self.ids.place_path(parent_ref))
        for group in records(self.moves.get("transfers", []), "transfers"):
            for row in records(group["rows"], "transfer rows"):
                for endpoint in ("from", "to"):
                    self.select_location(row[endpoint], stock=True)
                self.select_item(row["item_code"])
        for group in records(
            self.moves.get("count_adjustments", []), "count adjustments"
        ):
            self.select_location(group["warehouse"], stock=True)
            for row in records(group["rows"], "count rows"):
                self.select_item(row["item_code"])
                for allocation in records(row.get("batches", []), "issue batches"):
                    identifier = self.ids.catalog_id("lot", allocation["batch_id"])
                    if identifier is not None:
                        self.selection.catalog.add(("lot", "id", identifier))
        for row in self.corrections:
            self.select_location(row["warehouse"], stock=True)
            for ref in object_(row["expected_rows"], "opening correction rows"):
                self.select_item(ref)
            if moved := row.get("moved_to"):
                self.select_location(moved["warehouse"], stock=True)
        if any(
            spec.get("to", {}).get("disabled") is True for spec in self.updates.values()
        ):
            scope = self.ids.scope()
            if not scope or self.inputs.mapping.get("completeRoomScope") is not True:
                raise InputError(
                    "disable requires an explicitly reviewed complete room scope"
                )
            for room in scope:
                self.select_location(self.room_paths[room], stock=True)
        for action in ("verifyRooms", "emptyRooms"):
            for ref in array(self.inputs.mapping.get(action, []), action):
                self.select_location(ref, stock=True)

    def select_catalog(self) -> None:
        for name, ref in self.reuse.items():
            self.select_item(name)
            if ref in self.ids.section("items"):
                self.select_item(ref)
        for ref, row in self.new_items.items():
            self.select_item(ref)
            spec = object_(self.ids.section("items").get(ref, {}), "new item mapping")
            override = object_(
                self.inputs.config.get("item_overrides", {}).get(ref, {}),
                "item override",
            )
            category = spec.get(
                "category", override.get("item_group", row.get("item_group"))
            )
            self.select_category(category)
        for change in self.categories.values():
            self.select_category(change["name"])
            self.select_category(change.get("parent"))
        for ref, spec in self.updates.items():
            self.select_item(ref)
            if source_ref := spec.get("ti_import_ref"):
                self.select_item(source_ref)
            for stage in ("from", "to"):
                patch = object_(spec.get(stage) or {}, "reviewed existing item values")
                if item_group := patch.get("item_group"):
                    self.select_category(item_group)
                for key in ("item_name", "description"):
                    if text := patch.get(key):
                        self.select_code_references(text)
        notes = object_(self.inputs.extras.get("notes_file", {}), "reviewed notes")
        for ref, row in self.new_items.items():
            override = self.inputs.config.get("item_overrides", {}).get(ref, {})
            self.select_code_references(override.get("item_name", row["item_name"]))
            self.select_code_references(notes.get(ref, row.get("note_hint") or ""))

    def select_code_references(self, value: str) -> None:
        for ref in CODE_TOKEN.findall(value):
            self.select_item(ref)

    def select_category(self, ref: str | None) -> None:
        ref = category_ref(ref)
        if ref is None:
            return
        row = object_(
            self.ids.section("categories").get(ref), "reviewed category mapping"
        )
        if "id" in row:
            self.selection.catalog.add(
                ("category", "id", ident(row["id"], "category ID"))
            )

    def category(self, ref: str | None) -> str | None:
        ref = category_ref(ref)
        if ref is None:
            return None
        spec = object_(
            self.ids.section("categories").get(ref), "reviewed category mapping"
        )
        if "id" in spec:
            identifier = ident(spec["id"], "category ID")
            self.verify("category", identifier)
            return identifier
        source = string(spec.get("sourceKey"), "new category stable key")
        identifier = stable("category", source)
        if ("category", identifier) not in self.changes:
            raise InputError("unmapped category or unresolved category dependency")
        return identifier

    def item(self, ref: str) -> str:
        if ref in self.item_refs:
            return self.item_refs[ref]
        selector = self.item_selector(ref)
        if selector is None:
            identifier = stable("item", string(ref, "new item's seed key"))
        else:
            mapped = self.ids.section("items").get(ref, {})
            # Explicit reference maps bridge legacy identities whose codes were never v2 aliases.
            legacy_code = mapped.get(
                "code", self.reuse.get(ref, ref if selector[1] == "code" else None)
            )
            if legacy_code is not None:
                legacy_code = code(legacy_code)
            row = self.basis.item(selector, legacy_code)
            identifier = row["id"]
            self.verify("item", identifier)
        self.item_refs[ref] = identifier
        return identifier

    def values(self, entity: str, identifier: str) -> Object:
        row = self.changes.get((entity, identifier))
        previous = self.basis.catalog.get((entity, identifier))
        if row is None and previous is None:
            raise InputError(
                "catalog dependency is missing from the guarded basis", "MISSING_BASIS"
            )
        return {
            **(previous["values"] if previous else {}),
            **(row["values"] if row else {}),
        }

    def unit_tracking(self, item: str) -> tuple[str, str, int]:
        row = self.values("item", item)
        unit = base_unit(row.get("baseUnit"))
        track = row.get("tracking")
        if track not in ("none", "lot", "serial") or (
            track == "serial" and unit != "ea"
        ):
            raise InputError("invalid native item tracking")
        return unit, track, self.ids.scale(unit)

    def change(
        self, entity: str, identifier: str, operation: str, values: Object
    ) -> None:
        existing = self.basis.catalog.get((entity, identifier))
        if operation == "create" and existing is not None:
            raise InputError("planned create already exists in the guarded snapshot")
        if operation in ("verify", "update") and existing is None:
            raise InputError("missing guarded catalog object", "MISSING_BASIS")
        previous = self.changes.get((entity, identifier))
        if previous is not None and previous["operation"] != "verify":
            raise InputError("duplicate mutation of a catalog identity")
        self.changes[entity, identifier] = {
            "changeId": stable(
                "change", self.inputs.batch_ref, self.part, entity, identifier
            ),
            "entity": entity,
            "operation": operation,
            "id": identifier,
            "expected": existing["version"] if existing else None,
            "values": values,
        }

    def verify(self, entity: str, identifier: str) -> None:
        if (entity, identifier) not in self.changes:
            self.change(entity, identifier, "verify", {})

    def lot(self, item: str, ref: str, allocation: Object | None = None) -> str:
        ref = string(ref, "lot reference")
        spec = object_(self.ids.section("lots").get(ref, {}), "reviewed lot mapping")
        mapped_id = self.ids.catalog_id("lot", ref)
        if allocation is None:
            candidate = mapped_id or self.lots.get((item, ref))
            if candidate is None:
                direct = [
                    identifier
                    for (entity, identifier), row in self.basis.catalog.items()
                    if entity == "lot"
                    and row["values"].get("itemId") == item
                    and row["values"].get("code") == ref
                ]
                if len(direct) != 1:
                    raise InputError(
                        "issue lot requires an exact reviewed identity", "MAPPING_GAP"
                    )
                candidate = direct[0]
            values = self.values("lot", candidate)
            if values.get("itemId") != item or values.get("disabled") is True:
                raise InputError("issue lot is unavailable for the reviewed item")
            self.verify("lot", candidate)
            return candidate
        dates = expiry({**allocation, **spec.get("expiry", {})})
        source_parts = (
            [string(spec["sourceKey"], "reviewed lot source key")]
            if "sourceKey" in spec
            else [dates["precision"], dates["first"], dates["last"]]
        )
        candidate = mapped_id or stable("lot", item, *source_parts)
        self.lots[item, ref] = candidate
        existing = self.basis.catalog.get(("lot", candidate))
        values = {
            "itemId": item,
            **dates,
            "code": string(spec.get("code", ref), "reviewed lot code"),
        }
        if existing is not None:
            if any(
                existing["values"].get(key) != values[key]
                for key in ("itemId", "precision", "first", "last")
            ):
                raise InputError(
                    "existing lot disagrees with reviewed product or expiry"
                )
            self.verify("lot", candidate)
        elif candidate in self.created_lots:
            previous = self.created_lots[candidate]
            if previous["itemId"] != item or any(
                previous[key] != dates[key] for key in dates
            ):
                raise InputError("conflicting definitions for a reviewed lot")
        else:
            self.change("lot", candidate, "create", values)
            self.created_lots[candidate] = values
        return candidate

    def unit(self, item: str, allocation: Object) -> str:
        ref = string(allocation.get("source_ref"), "exact serial source key")
        spec = self.ids.section("units").get(ref, {})
        native = self.ids.catalog_id("unit", ref)
        tag = string(
            allocation.get("asset_tag", spec.get("assetTag")), "reviewed asset tag"
        )
        if native is not None:
            value = self.values("unit", native)
            if (
                value.get("itemId") != item
                or value.get("assetTag") != tag
                or value.get("state") in ("on_loan", "terminal")
            ):
                raise InputError(
                    "serial identity or custody disagrees with the reviewed target"
                )
            self.verify("unit", native)
            return native
        identifier = stable("unit", item, ref)
        self.change(
            "unit",
            identifier,
            "create",
            {
                "itemId": item,
                "assetTag": tag,
                "manufacturerSerial": allocation.get("manufacturer_serial"),
            },
        )
        return identifier

    def write_locations(self) -> None:
        renames = {
            self.ids.place_path(row["to"]) for row in self.moves.get("room_renames", [])
        }
        for path, identifier in self.ids.place_ids.items():
            if ("place", identifier) not in self.basis.catalog:
                continue
            row = self.values("place", identifier)
            if row.get("kind") != self.ids.paths[path]["kind"]:
                raise InputError("guarded place kind disagrees with the reviewed path")
            if path not in renames:
                parent, _, segment = path.rpartition("/")
                if row.get("code") != segment or (
                    parent in self.ids.place_ids
                    and row.get("parentId") != self.ids.place_ids[parent]
                ):
                    raise InputError(
                        "guarded location disagrees with the reviewed path"
                    )
            self.verify("place", identifier)
        for path in sorted(self.new_places):
            row = self.ids.paths[path]
            parent_id = self.ids.place_ids[row["parent"]] if row.get("parent") else None
            storable = boolean(
                row.get("storable", row["kind"] in ("room", "shelf")),
                "place storage flag",
            )
            if storable and row["kind"] not in ("room", "shelf"):
                raise InputError("only rooms and shelves can store stock")
            self.change(
                "place",
                self.ids.place_ids[path],
                "create",
                {
                    "parentId": parent_id,
                    "code": path.rsplit("/", 1)[-1],
                    "kind": row["kind"],
                    "label": string(row.get("label"), "reviewed place label"),
                    "storable": storable,
                },
            )
        seen = set()
        for row in records(self.moves.get("room_renames", []), "room renames"):
            path = self.ids.place_path(row["to"])
            identifier = self.ids.place_ids[path]
            if identifier in seen or self.ids.paths[path]["kind"] != row.get(
                "kind", "room"
            ):
                raise InputError("duplicate rename or incompatible place kind")
            seen.add(identifier)
            before = self.values("place", identifier)
            desired: Object = {
                "code": path.rsplit("/", 1)[-1],
                "label": string(row.get("label"), "reviewed place rename label"),
            }
            reviewed_from = self.ids.paths[path].get("previousCode", row["from"])
            if before.get("code") not in (reviewed_from, desired["code"]):
                raise InputError("place rename does not match the guarded old code")
            if row.get("parent_path"):
                parent = self.ids.place_path("/".join(row["parent_path"]))
                desired["parentId"] = self.ids.place_ids[parent]
            if any(before.get(key) != value for key, value in desired.items()):
                self.change("place", identifier, "update", desired)
            else:
                self.verify("place", identifier)

    def write_categories(self) -> None:
        fixtures = self.categories
        done: set[str] = set()

        def visit(ref: str, trail: frozenset[str]) -> None:
            if ref in done:
                return
            if ref in trail:
                raise InputError("reviewed category hierarchy has a cycle")
            row = fixtures[ref]
            parent = row.get("parent")
            if parent in fixtures:
                visit(parent, trail | {ref})
            values = {
                "parentId": self.category(parent),
                "label": string(row["name"], "category label"),
            }
            spec = self.ids.section("categories").get(ref, {})
            identifier = self.ids.catalog_id("category", ref)
            if identifier is None:
                if row.get("rename_from"):
                    raise InputError(
                        "category rename requires its existing reviewed identity"
                    )
                self.change(
                    "category",
                    stable(
                        "category", string(spec.get("sourceKey"), "category source key")
                    ),
                    "create",
                    values,
                )
            else:
                before = self.values("category", identifier)
                if row.get("rename_from") and before.get("label") not in (
                    row["rename_from"],
                    values["label"],
                ):
                    raise InputError("category rename has a stale reviewed label")
                if any(values[key] != before.get(key) for key in values):
                    self.change("category", identifier, "update", values)
                else:
                    self.verify("category", identifier)
            done.add(ref)

        for ref in fixtures:
            visit(ref, frozenset())

    def resolve_text(self, value: str) -> str:
        def resolve(match: re.Match[str]) -> str:
            ref = match[1]
            if self.item_selector(ref) is None:
                return code(self.ids.section("items")[ref]["code"])
            return code(self.values("item", self.item(ref)).get("code"))

        text = CODE_TOKEN.sub(resolve, value)
        if "{{code:" in text or "\x00" in text:
            raise InputError("unresolved catalog code token or invalid text")
        return text

    def write_items(self) -> set[str]:
        notes = object_(self.inputs.extras.get("notes_file", {}), "final notes")
        overrides = object_(
            self.inputs.config.get("item_overrides", {}), "item overrides"
        )
        if set(overrides) - self.new_items.keys():
            raise InputError("item override has no new item in the reviewed package")
        dependencies: dict[str, set[str]] = {}
        new_values: dict[str, Object] = {}
        for ref, row in self.new_items.items():
            override = object_(overrides.get(ref, {}), "item override")
            spec = self.ids.section("items").get(ref, {})
            name = string(override.get("item_name", row.get("item_name")), "item name")
            metadata = notes.get(ref, row.get("note_hint") or "")
            if not isinstance(metadata, str):
                raise InputError("reviewed item note must be text")
            dependencies[ref] = set(CODE_TOKEN.findall(name)) & self.new_items.keys()
            unit = base_unit(row.get("stock_uom", "Nos"))
            tracking = (
                "serial"
                if row.get("has_serial_no")
                else (
                    "lot"
                    if row.get("has_expiry_date") or row.get("has_batch_no")
                    else "none"
                )
            )
            self.ids.scale(unit)
            identifier = self.item(ref)
            if self.item_selector(ref) is not None:
                existing = self.values("item", identifier)
                if (
                    existing.get("name") != self.resolve_text(name)
                    or existing.get("baseUnit") != unit
                    or existing.get("tracking") != tracking
                ):
                    raise InputError(
                        "mapped existing product disagrees with its reviewed new-item record"
                    )
                continue
            canonical_code = code(spec.get("code"))
            aliases = sorted(
                {
                    code(alias)
                    for alias in array(spec.get("aliases", []), "item aliases")
                }
            )
            if canonical_code in aliases:
                raise InputError(
                    "canonical item code cannot also be submitted as an alias"
                )
            values = {
                "name": self.resolve_text(name),
                "code": canonical_code,
                "aliases": aliases,
                "description": self.resolve_text(metadata),
                "baseUnit": unit,
                "tracking": tracking,
                "categoryId": self.category(
                    spec.get(
                        "category", override.get("item_group", row.get("item_group"))
                    )
                ),
                "category": None,
                "variant": spec.get("variant"),
                "isSet": spec.get("isSet", False),
                "compositionNote": spec.get("compositionNote"),
                "conversions": [],
            }
            if "barcodes" in spec:
                values["barcodes"] = sorted(
                    {
                        string(value, "barcode")
                        for value in array(spec["barcodes"], "barcodes")
                    }
                )
            new_values[ref] = values

        cleared: set[str] = set()

        def visit(ref: str, trail: frozenset[str]) -> None:
            if ref in cleared:
                return
            if ref in trail:
                raise InputError("reviewed product name references contain a cycle")
            for dependency in dependencies[ref]:
                visit(dependency, trail | {ref})
            if ref in new_values:
                self.change("item", self.item(ref), "create", new_values[ref])
            cleared.add(ref)

        for ref in dependencies:
            visit(ref, frozenset())

        disabled: set[str] = set()
        seen_ids: set[str] = set()
        for ref, spec in self.updates.items():
            identifier = self.item(ref)
            if identifier in seen_ids or ("item", identifier) not in self.basis.catalog:
                raise InputError(
                    "existing item update requires one guarded existing item"
                )
            seen_ids.add(identifier)
            expected_seed = spec.get("ti_import_ref")
            if expected_seed and self.item(expected_seed) != identifier:
                raise InputError(
                    "existing-item update source identity and code disagree"
                )
            if spec.get("remove_files"):
                retained = self.ids.section("retainedLegacyMedia").get(ref)
                if not retained:
                    raise InputError(
                        "legacy attachment removal requires reviewed retention mapping",
                        "MAPPING_GAP",
                    )
                string(retained, "reason for retaining legacy media")
            before = object_(spec.get("from") or {}, "existing item reviewed from")
            after = object_(spec.get("to") or {}, "existing item reviewed to")
            allowed = {
                "item_name": "name",
                "description": "description",
                "disabled": "retired",
                "item_group": "categoryId",
                "cover": "cover",
            }
            if set(after) - allowed.keys():
                raise InputError("unsupported existing item change")
            native = self.values("item", identifier)
            patch: Object = {}
            for field_name, value in after.items():
                if field_name == "cover":
                    continue
                if field_name not in before:
                    raise InputError("existing item patch lacks a reviewed prior value")
                old = before[field_name]
                if field_name == "item_group":
                    value, old = self.category(value), self.category(old)
                elif field_name == "disabled":
                    value, old = (
                        boolean(value, "reviewed item retirement"),
                        boolean(old, "prior retirement"),
                    )
                    if value:
                        disabled.add(identifier)
                elif value is None or (isinstance(value, str) and not value.strip()):
                    continue
                else:
                    value = self.resolve_text(string(value, "reviewed item patch"))
                    old = self.resolve_text(old) if isinstance(old, str) else old
                field = allowed[field_name]
                if native.get(field) != value:
                    if native.get(field) != old:
                        raise InputError(
                            "existing item patch disagrees with guarded prior value"
                        )
                    patch[field] = value
            if patch:
                self.change("item", identifier, "update", patch)
        return disabled

    def finish_stock(
        self, disabled: set[str], approved_at: str | None
    ) -> tuple[Projection, list[Object]]:
        relevant = self.selection.rooms
        # An offline snapshot may contain more rooms than this reviewed plan selects.
        scoped = Basis(
            {
                **self.basis.data,
                "rooms": [self.basis.rooms[room] for room in sorted(relevant)],
            }
        )
        projection = Projection(self, scoped, self.new_rooms)
        projection.movements(self.moves)
        projection.corrections(self.corrections)
        projection.targets(self.stock_targets, disabled)
        projection.remove(disabled, self.ids.scope() if disabled else set())
        explicit_empty: set[str] = set()
        explicit_verify: set[str] = set()
        for flag, selected in (
            ("emptyRooms", explicit_empty),
            ("verifyRooms", explicit_verify),
        ):
            for ref in self.inputs.mapping.get(flag, []):
                room, place = self.locate(ref)
                if room != place or room in selected:
                    raise InputError(
                        "explicit room action must name a unique whole room"
                    )
                selected.add(room)
        if explicit_empty & explicit_verify:
            raise InputError(
                "room cannot be both explicitly emptied and asserted unchanged"
            )
        for room in explicit_empty:
            if room in projection.touched and projection.current[room]:
                raise InputError(
                    "explicit empty room conflicts with projected positive targets"
                )
            projection.current[room] = {}
        projection.validate_serials()
        rooms = []
        for room in sorted(projection.touched | explicit_empty | explicit_verify):
            prior = self.basis.rooms.get(room, {})
            before, after = projection.before[room], projection.current[room]
            if room in explicit_verify and before != after:
                raise InputError("verify room conflicts with a reviewed stock change")
            action = (
                "replace" if before != after or room in explicit_empty else "verify"
            )
            if action == "replace" and (
                prior.get("phase") == "live" or room in explicit_verify
            ):
                raise InputError(
                    "replacement requires a commissioning room", "ROOM_PHASE"
                )
            if (
                action == "replace"
                and prior.get("openingEventId") is None
                and approved_at is None
            ):
                raise InputError(
                    "a first replacement requires a reviewed batch instant"
                )
            for place, item, condition, lot, serial in before.keys() | after.keys():
                amount = after.get((place, item, condition, lot, serial))
                self.verify("item", item)
                _, tracking, scale = self.unit_tracking(item)
                if amount is not None and (
                    quantity(amount, scale) != amount
                    or (tracking == "lot") != (lot is not None)
                    or (tracking == "serial") != (serial is not None)
                    or (serial is not None and amount != 1)
                ):
                    raise InputError(
                        "target is incompatible with pinned item quantity or tracking"
                    )
                if serial is not None:
                    self.verify("unit", serial)
                    if self.values("unit", serial).get("itemId") != item:
                        raise InputError("target serial belongs to a different item")
                if lot is not None:
                    self.verify("lot", lot)
                    if self.values("lot", lot).get("itemId") != item:
                        raise InputError("target lot belongs to a different item")
            rooms.append(
                {
                    "roomId": room,
                    "expectedRevision": prior.get("revision", 0),
                    "action": action,
                    "previousOpeningEventId": prior.get("openingEventId"),
                    "targets": wire_targets(after),
                }
            )
        return projection, rooms


def plan_batch(
    inputs: Inputs,
    version: int,
    part: str | None,
    client: BasisClient | None,
    offline: Object | None = None,
) -> Object:
    from .evidence import Evidence
    from .observations import Observations

    integer(version, "plan version", 1)
    safe_ref(inputs.batch_ref, "batch reference")
    if part is not None:
        safe_ref(part, "part reference")
    planner = Planner(inputs, part)
    planner.select_stock()
    planner.select_catalog()
    observations = Observations(planner)
    observations.collect()
    evidence = Evidence(planner, observations)
    evidence.collect()

    planner.basis = fetch_basis(planner.selection, client, offline)
    first_selection = planner.selection.body()
    evidence.select_covers()
    for room in planner.selection.rooms:
        for row in planner.basis.rooms[room]["targets"]:
            key = row["key"]
            for entity, name in (
                ("item", "itemId"),
                ("lot", "lotId"),
                ("unit", "unitId"),
            ):
                if identifier := key[name]:
                    planner.selection.catalog.add((entity, "id", identifier))
    selected_ids = {
        (entity, value)
        for entity, member, value in planner.selection.catalog
        if member == "id"
    }
    planner.selection.catalog = {
        selector
        for selector in planner.selection.catalog
        if selector[1] != "code"
        or ("item", planner.basis.codes[selector[2]]["id"]) not in selected_ids
    }
    if planner.selection.body() != first_selection:
        planner.basis = fetch_basis(planner.selection, client, offline)
        # The second snapshot is authoritative; a newly discovered dependency requires a fresh plan.
        evidence.select_covers()
        planner.basis.assert_selection(planner.selection)

    approved_at = inputs.approved_at()
    planner.write_locations()
    planner.write_categories()
    disabled = planner.write_items()
    projection, rooms = planner.finish_stock(disabled, approved_at)
    room_commands = {row["roomId"] for row in rooms}
    collections, observation_rows, skips = observations.build(projection, room_commands)
    declared, links, media = evidence.build(room_commands)
    for skip in records(inputs.mapping.get("reviewedSkips", []), "reviewed skips"):
        skips.append(
            {
                "rowId": ident(skip.get("rowId"), "reviewed skip row ID"),
                "reason": string(skip.get("reason"), "reviewed skip reason"),
            }
        )
    skip_by_id = unique_index(skips, lambda skip: skip["rowId"])
    plan = {
        "schemaVersion": 1,
        "planId": stable("plan", inputs.batch_ref, part),
        "version": version,
        "mode": "commissioning",
        "source": {
            "system": SYSTEM,
            "batchRef": inputs.batch_ref,
            "partRef": part,
            "packageDigest": inputs.package.digest,
            "batchDigest": inputs.batch_digest,
            "approvedBatchAt": approved_at,
        },
        "catalog": sorted(planner.changes.values(), key=lambda row: row["changeId"]),
        "rooms": rooms,
        "collections": collections,
        "observations": observation_rows,
        "skips": [skip_by_id[identifier] for identifier in sorted(skip_by_id)],
        "evidence": declared,
        "evidenceLinks": links,
        "media": media,
    }
    if (
        len(rooms) > 32
        or len(plan["catalog"]) > MAX_ROWS
        or sum(len(row["targets"]) for row in rooms) > MAX_ROWS
        or len(collections) + len(observation_rows) > MAX_ROWS
        or len(skips) > MAX_ROWS
        or len(declared) > 256
        or len(links) + len(media) > MAX_ROWS
        or sum(row["bytes"] for row in declared) > 256 * 1024 * 1024
    ):
        raise InputError(
            "plan exceeds the frozen M5 limit; review independent parts", "LIMIT"
        )
    if len(canonical(plan)) > MAX_BODY:
        raise JsonBodyLimit("plan JSON exceeds 16 MiB; review independent parts")
    return {
        "plan": plan,
        "reviewDigest": review_digest(plan),
        "evidenceFiles": evidence.files,
        "roomBasis": [
            {
                "roomId": row["roomId"],
                "targets": wire_targets(projection.before[row["roomId"]]),
            }
            for row in rooms
        ],
        "inputHashes": [
            {"path": name, "sha256": value}
            for name, value in sorted(inputs.manifest.items())
        ],
    }
