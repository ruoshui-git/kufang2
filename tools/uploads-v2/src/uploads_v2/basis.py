"""Explicit identity mappings and guarded intake basis."""

from __future__ import annotations

from dataclasses import dataclass, field
from typing import Protocol

from .client import APIError, BasisResponseTooLarge
from .model import (
    MAX_ROWS,
    InputError,
    Object,
    array,
    code,
    ident,
    integer,
    object_,
    read_targets,
    records,
    stable,
    string,
)

ENTITIES = ("category", "place", "item", "lot", "unit")
MAX_BASIS_ROOMS = 32
type Selector = tuple[str, str, str]


class BasisClient(Protocol):
    def basis(self, selection: Object) -> Object: ...


@dataclass
class Identities:
    raw: Object
    room_ids: dict[str, str] = field(default_factory=dict)
    place_ids: dict[str, str] = field(default_factory=dict)
    paths: dict[str, Object] = field(default_factory=dict)

    def __post_init__(self) -> None:
        if self.raw.get("schemaVersion") != 1:
            raise InputError("reviewed mapping requires schemaVersion 1")
        self.paths = object_(self.raw.get("places", {}), "mapped places")
        for path, value in self.paths.items():
            if any(not part.strip() for part in path.split("/")):
                raise InputError("invalid reviewed logical place path")
            row = object_(value, "mapped place")
            self.place_ids[path] = (
                ident(row["id"], "existing place")
                if "id" in row
                else stable(
                    "place", string(row.get("sourceKey"), "new place stable key")
                )
            )
        for path, row in self.paths.items():
            kind = row.get("kind")
            if kind == "room":
                self.room_ids[path] = self.place_ids[path]
            elif kind == "shelf":
                room_path = string(row.get("room"), "shelf's reviewed room")
                if self.paths.get(room_path, {}).get("kind") != "room":
                    raise InputError("mapped shelf requires a mapped parent room")
                self.room_ids[path] = self.place_ids[room_path]
            elif kind not in ("temple", "area"):
                raise InputError("unknown mapped place kind")
        if len(set(self.place_ids.values())) != len(self.place_ids):
            raise InputError(
                "place UUID is assigned to multiple paths; put aliases in locations"
            )
        for alias, path in self.section("locations").items():
            if path not in self.paths or (alias in self.paths and alias != path):
                raise InputError("ambiguous or unknown reviewed location alias")

    def section(self, name: str) -> Object:
        return object_(self.raw.get(name, {}), name)

    def place_path(self, ref: str) -> str:
        path = self.section("locations").get(ref, ref)
        if path not in self.paths:
            raise InputError(
                "no reviewed full logical path for source location", "MAPPING_GAP"
            )
        return path

    def locate(self, ref: str) -> tuple[str, str]:
        path = self.place_path(ref)
        if path not in self.room_ids:
            raise InputError("source location does not resolve to a room or shelf")
        return self.room_ids[path], self.place_ids[path]

    def scope(self) -> set[str]:
        result = set()
        for ref in array(self.raw.get("roomScope", []), "roomScope"):
            path = self.place_path(string(ref, "roomScope entry"))
            if self.paths[path]["kind"] != "room":
                raise InputError("roomScope must name rooms")
            result.add(self.room_ids[path])
        return result

    def scale(self, unit: str) -> int:
        config = self.section("unitScales")
        scale = integer(config.get(unit), "reviewed configured unit scale")
        if (unit == "ea" and scale != 0) or (unit == "lb" and scale > 6):
            raise InputError("configured unit scale is incompatible")
        return scale

    def catalog_id(self, entity: str, ref: str) -> str | None:
        section = {
            "item": "items",
            "category": "categories",
            "lot": "lots",
            "unit": "units",
        }[entity]
        row = self.section(section).get(ref)
        if row is None:
            return None
        mapped = object_(row, f"mapped {entity}")
        return ident(mapped["id"], f"mapped {entity} ID") if "id" in mapped else None

    def item_selector(self, ref: str, legacy_code: str | None = None) -> Selector:
        row = object_(self.section("items").get(ref, {}), "mapped item")
        if "id" in row:
            return ("item", "id", ident(row["id"], "existing item"))
        return ("item", "code", code(row.get("code", legacy_code or ref)))


@dataclass
class Selection:
    rooms: set[str] = field(default_factory=set)
    catalog: set[Selector] = field(default_factory=set)
    observations: set[str] = field(default_factory=set)
    collections: set[str] = field(default_factory=set)
    covers: set[tuple[str, str | None]] = field(default_factory=set)

    def body(self) -> Object:
        return {
            "roomIds": sorted(self.rooms),
            "catalog": [
                {"entity": entity, field: value}
                for entity, field, value in sorted(self.catalog)
            ],
            "observationIds": sorted(self.observations),
            "collectionIds": sorted(self.collections),
            "covers": [
                {"itemId": item, "placeId": place}
                for item, place in sorted(
                    self.covers, key=lambda pair: (pair[0], pair[1] or "")
                )
            ],
        }

    def validate(self) -> None:
        if (
            len(self.catalog) > MAX_ROWS
            or len(self.covers) > MAX_ROWS
            or len(self.collections) + len(self.observations) > MAX_ROWS
        ):
            raise InputError(
                "basis selection exceeds M5 bounds; review independent parts", "LIMIT"
            )


def unique_index(rows: list[Object], key) -> dict:
    result = {}
    for row in rows:
        value = key(row)
        if value in result:
            raise InputError("duplicate identity in reviewed input or basis")
        result[value] = row
    return result


@dataclass
class Basis:
    data: Object
    rooms: dict[str, Object] = field(init=False)
    catalog: dict[tuple[str, str], Object] = field(init=False)
    codes: dict[str, Object] = field(init=False)
    collections: dict[str, Object] = field(init=False)
    observations: dict[str, Object] = field(init=False)
    covers: dict[tuple[str, str | None], str | None] = field(init=False)

    def __post_init__(self) -> None:
        self.rooms = unique_index(
            records(self.data.get("rooms"), "basis rooms"),
            lambda r: ident(r.get("roomId"), "basis room"),
        )
        self.catalog = unique_index(
            records(self.data.get("catalog"), "basis catalog"),
            lambda r: (r["entity"], ident(r.get("id"), "basis catalog ID")),
        )
        self.codes = {}
        for (entity, _), row in self.catalog.items():
            if entity not in ENTITIES:
                raise InputError("unknown basis catalog entity")
            values = object_(row.get("values"), "basis native catalog values")
            integer(
                row.get("version"),
                "basis catalog version",
                0 if entity == "place" else 1,
            )
            if entity == "item":
                for value in [
                    values.get("code"),
                    *array(values.get("aliases", []), "item aliases"),
                ]:
                    alias = code(value)
                    if alias in self.codes and self.codes[alias] is not row:
                        raise InputError("ambiguous item code in basis")
                    self.codes[alias] = row
        self.observations = self.heads("observations")
        self.collections = self.heads("collections")
        cover_rows = unique_index(
            records(self.data.get("covers"), "basis covers"),
            lambda r: (r["itemId"], r["placeId"]),
        )
        self.covers = {key: row["digest"] for key, row in cover_rows.items()}
        for row in self.rooms.values():
            integer(row.get("revision"), "basis room revision")
            if row.get("phase") not in ("commissioning", "live"):
                raise InputError("invalid basis room phase")
            event = row["openingEventId"]
            if event is not None and (
                not isinstance(event, str)
                or not event.isascii()
                or not event.isdigit()
                or event.startswith("0")
                or len(event) > 19
                or int(event) > 2**63 - 1
            ):
                raise InputError("invalid basis opening event ID")
            read_targets(row.get("targets"))

    def heads(self, name: str) -> dict[str, Object]:
        result = unique_index(
            records(self.data.get(name), f"basis {name}"),
            lambda r: ident(r.get("id"), "source head ID"),
        )
        for row in result.values():
            integer(row.get("revision"), "source head revision", 1)
            string(row.get("sourceRevision"), "source head revision label")
        return result

    def assert_selection(self, selection: Selection) -> None:
        if (
            not selection.rooms <= self.rooms.keys()
            or not selection.observations <= self.observations.keys()
            or not selection.collections <= self.collections.keys()
            or not selection.covers <= self.covers.keys()
        ):
            raise InputError(
                "basis omitted a selected room, source revision or cover",
                "MISSING_BASIS",
            )
        for entity, member, value in selection.catalog:
            if (
                member == "id"
                and (entity, value) not in self.catalog
                or member == "code"
                and value not in self.codes
            ):
                raise InputError(
                    "basis omitted a selected catalog identity", "MISSING_BASIS"
                )

    def item(self, selector: Selector, check_code: str | None = None) -> Object:
        _, field, value = selector
        row = (
            self.catalog.get(("item", value))
            if field == "id"
            else self.codes.get(value)
        )
        if row is None:
            raise InputError("item requires a readable reviewed basis", "MISSING_BASIS")
        if check_code is not None and self.codes.get(check_code) is not row:
            raise InputError(
                "reviewed item source reference and code disagree", "MAPPING_GAP"
            )
        return row


def read_basis(selection: Selection, client: BasisClient) -> Object:
    body = selection.body()
    result = {
        name: []
        for name in ("rooms", "catalog", "observations", "collections", "covers")
    }
    response_names = {
        "roomIds": "rooms",
        "catalog": "catalog",
        "observationIds": "observations",
        "collectionIds": "collections",
        "covers": "covers",
    }
    # Start with the standard request. Split contiguous selector ranges so both
    # per-list ordering and the room-only server target limit are preserved.
    selectors = [
        (name, value) for name, values in reversed(body.items()) for value in values
    ]

    def read(chunk: list) -> None:
        request = {name: [] for name in body}
        for name, value in chunk:
            request[name].append(value)
        rooms = len(request["roomIds"])
        split_at = len(chunk) // 2
        if rooms > MAX_BASIS_ROOMS:
            split_at = len(chunk) - rooms + rooms // 2
        else:
            try:
                response = client.basis(request)
            except BasisResponseTooLarge as error:
                if len(chunk) < 2:
                    raise InputError(
                        "one basis selection exceeds 16 MiB", "LIMIT"
                    ) from error
            except APIError as error:
                if error.status != 413 or error.code != "LIMIT" or len(chunk) < 2:
                    raise
                if rooms > 1:
                    split_at = len(chunk) - rooms + rooms // 2
            else:
                assert_basis_chunk(request, response)
                for name in result:
                    result[name].extend(response[name])
                return
        read(chunk[:split_at])
        read(chunk[split_at:])

    def assert_basis_chunk(request: Object, response: Object) -> None:
        part = Basis(response)
        part.assert_selection(
            Selection(
                rooms=set(request["roomIds"]),
                catalog={
                    (row["entity"], "id", row["id"])
                    if "id" in row
                    else (row["entity"], "code", row["code"])
                    for row in request["catalog"]
                },
                observations=set(request["observationIds"]),
                collections=set(request["collectionIds"]),
                covers={(row["itemId"], row["placeId"]) for row in request["covers"]},
            )
        )
        if any(
            len(request[key]) != len(response[name])
            for key, name in response_names.items()
        ):
            raise InputError(
                "basis does not match the requested selection", "MISSING_BASIS"
            )

    read(selectors)
    return result


def fetch_basis(
    selection: Selection, client: BasisClient | None, offline: Object | None
) -> Basis:
    selection.validate()
    if offline is None and client is None:
        raise InputError("an intake client or a verified basis snapshot is required")
    if offline is not None:
        result = Basis(offline)
    else:
        assert client is not None
        result = Basis(read_basis(selection, client))
    result.assert_selection(selection)
    return result
