"""Exact offline projection of the uploads initial-count stock sequence."""

from __future__ import annotations

from collections import defaultdict
from dataclasses import dataclass, field
from decimal import Decimal
from typing import Protocol

from .basis import Basis
from .model import (
    InputError,
    Key,
    Object,
    base_unit,
    exact_sum,
    object_,
    quantity,
    read_targets,
    records,
    string,
)

type Balances = dict[Key, Decimal]
type Pair = tuple[str, str]


class Resolver(Protocol):
    def locate(self, ref: str) -> tuple[str, str]: ...
    def item(self, ref: str) -> str: ...
    def unit_tracking(self, item: str) -> tuple[str, str, int]: ...
    def lot(self, item: str, ref: str, allocation: Object | None = None) -> str: ...
    def unit(self, item: str, allocation: Object) -> str: ...


@dataclass
class Projection:
    resolver: Resolver
    basis: Basis
    new_rooms: set[str]
    before: dict[str, Balances] = field(init=False)
    current: dict[str, Balances] = field(init=False)
    touched: set[str] = field(default_factory=set)
    changed_pairs: set[tuple[str, str, str]] = field(default_factory=set)
    references: dict[tuple[str, str], set[Key]] = field(
        default_factory=lambda: defaultdict(set)
    )

    def __post_init__(self) -> None:
        self.before = {
            room: read_targets(row["targets"]) for room, row in self.basis.rooms.items()
        }
        for room in self.new_rooms:
            if room in self.before:
                raise InputError("room marked new is present in the basis")
            self.before[room] = {}
        self.current = {room: rows.copy() for room, rows in self.before.items()}

    def pair(self, location: str, reference: str) -> tuple[str, str, str]:
        room, place = self.resolver.locate(location)
        if room not in self.current:
            raise InputError("affected room lacks a guarded basis", "MISSING_BASIS")
        return room, place, self.resolver.item(reference)

    def rows(self, pair: tuple[str, str, str]) -> Balances:
        room, place, item = pair
        return {
            key: value
            for key, value in self.current[room].items()
            if key[:2] == (place, item)
        }

    def amount(self, pair: tuple[str, str, str]) -> Decimal:
        return exact_sum(self.rows(pair).values())

    def expect(
        self, pair: tuple[str, str, str], expected: Decimal, operation: str
    ) -> None:
        if self.amount(pair) != expected:
            raise InputError(
                f"{operation} does not match the complete room basis", "BALANCE_GAP"
            )

    def set(self, pair: tuple[str, str, str], rows: Balances) -> None:
        self.touched.add(pair[0])
        self.changed_pairs.add(pair)
        balance = self.current[pair[0]]
        for key in self.rows(pair):
            del balance[key]
        balance.update({key: amount for key, amount in rows.items() if amount})

    def require_untracked(
        self, pair: tuple[str, str, str], *, counted: bool = False
    ) -> int:
        unit, tracking, scale = self.resolver.unit_tracking(pair[2])
        if (
            tracking != "none"
            or (counted and unit != "ea")
            or any(key[2:] != ("fit", None, None) for key in self.rows(pair))
        ):
            raise InputError(
                "legacy untracked movement has unsupported tracking, condition or unit"
            )
        return scale

    def untracked(self, pair: tuple[str, str, str], amount: Decimal) -> None:
        self.set(pair, {(pair[1], pair[2], "fit", None, None): amount})

    def movements(self, moves: Object) -> None:
        sources: dict[tuple[str, str, str], Decimal] = {}
        outbound: dict[tuple[str, str, str], Decimal] = defaultdict(Decimal)
        deltas: dict[tuple[str, str, str], Decimal] = defaultdict(Decimal)
        docs: set[str] = set()
        if set(moves) - {
            "posting_date",
            "posting_time",
            "room_renames",
            "transfers",
            "count_adjustments",
        }:
            raise InputError("unknown movement section")
        for transfer in records(moves.get("transfers", []), "transfers"):
            self.document(transfer, docs)
            for row in records(transfer["rows"], "transfer rows"):
                source = self.pair(row["from"], row["item_code"])
                target = self.pair(row["to"], row["item_code"])
                if source == target:
                    raise InputError(
                        "transfer source and destination resolve to the same holding"
                    )
                self.require_untracked(source, counted=True)
                self.require_untracked(target, counted=True)
                before, amount = (
                    quantity(row["from_before"], 0),
                    quantity(row["qty"], 0),
                )
                if not amount or sources.setdefault(source, before) != before:
                    raise InputError("inconsistent or zero legacy transfer")
                outbound[source] += amount
                deltas[source] -= amount
                deltas[target] += amount
        for pair, expected in sources.items():
            self.expect(pair, expected, "transfer before")
            if outbound[pair] > expected:
                raise InputError(
                    "legacy transfer exceeds gross source balance", "BALANCE_GAP"
                )
        for pair, delta in deltas.items():
            self.untracked(pair, quantity(self.amount(pair) + delta, 0))

        for count in records(moves.get("count_adjustments", []), "adjustments"):
            self.document(count, docs)
            kind = count.get("kind", "recount")
            if kind not in ("issue", "recount"):
                raise InputError("unknown stock adjustment kind")
            for row in records(count["rows"], "adjustment rows"):
                self.adjust(count["warehouse"], kind, row)

    @staticmethod
    def document(row: Object, seen: set[str]) -> None:
        doc = string(row.get("doc"), "legacy movement document")
        if doc in seen or not row.get("rows"):
            raise InputError("duplicate or empty legacy movement document")
        seen.add(doc)

    def adjust(self, room: str, kind: str, row: Object) -> None:
        pair = self.pair(room, row["item_code"])
        unit, track, _ = self.resolver.unit_tracking(pair[2])
        before, after = quantity(row["before"], 0), quantity(row["after"], 0)
        self.expect(pair, before, "recount/issue before")
        batches = records(row.get("batches", []), "issue lots")
        if unit != "ea" or before == after or (kind == "issue" and after > before):
            raise InputError("invalid legacy recount or issue")
        if not batches:
            self.require_untracked(pair, counted=True)
            self.untracked(pair, after)
            return
        if kind != "issue" or track != "lot":
            raise InputError("issue allocations require a lot-tracked item")
        remaining = self.rows(pair)
        seen: set[str] = set()
        for allocation in batches:
            lot = self.resolver.lot(pair[2], allocation["batch_id"])
            key = (pair[1], pair[2], "fit", lot, None)
            amount = quantity(allocation["qty"], 0)
            if lot in seen or not amount or remaining.get(key, Decimal(0)) < amount:
                raise InputError(
                    "duplicate, zero or insufficient legacy issue allocation"
                )
            seen.add(lot)
            remaining[key] -= amount
        if exact_sum(remaining.values()) != after:
            raise InputError(
                "legacy issue allocations do not sum to the reviewed decrease"
            )
        self.set(pair, remaining)

    def corrections(self, corrections: list[Object]) -> None:
        seen = set()
        for row in corrections:
            doc = string(row.get("doc"), "opening correction document")
            if doc in seen or row.get("doctype") != "Stock Reconciliation":
                raise InputError("duplicate or unsupported opening correction document")
            seen.add(doc)
            before = object_(row["expected_rows"], "correction before")
            after = object_(row["amended_rows"], "correction after")
            moved = object_(row.get("moved_to") or {}, "correction destination")
            moves = object_(moved.get("rows", {}), "correction moved quantities")
            if not before or not (after.keys() | moves.keys()) <= before.keys():
                raise InputError(
                    "correction must identify every affected source balance"
                )
            for item, amount in before.items():
                source = self.pair(row["warehouse"], item)
                scale = self.require_untracked(source)
                initial, amended, transferred = (
                    quantity(v, scale)
                    for v in (amount, after.get(item, 0), moves.get(item, 0))
                )
                if initial != exact_sum([amended, transferred]):
                    raise InputError(
                        "opening correction does not conserve reviewed balances"
                    )
                self.expect(source, initial, "opening correction before")
                if transferred:
                    target = self.pair(moved["warehouse"], item)
                    if source == target:
                        raise InputError("opening correction source equals destination")
                    self.require_untracked(target)
                    self.expect(target, Decimal(0), "opening correction destination")
                    self.untracked(target, transferred)
                self.untracked(source, amended)

    def targets(self, targets: list[Object], disabled: set[str]) -> None:
        for row in targets:
            refs = [
                row[key] for key in ("item_seed_key", "old_seed_key") if row.get(key)
            ]
            if len(refs) != 1:
                raise InputError("stock target requires one reviewed item reference")
            pair = self.pair(row["warehouse"], refs[0])
            room, place, item = pair
            unit, track, scale = self.resolver.unit_tracking(item)
            if (
                pair in self.changed_pairs
                or item in disabled
                or base_unit(row.get("stock_uom", "Nos")) != unit
            ):
                raise InputError(
                    "stock target overlaps another change or uses incompatible unit"
                )
            amount = quantity(row["target_quantity"], scale)
            lots = records(row.get("batches", []), "target lots")
            units = records(row.get("units", []), "target serials")
            keys: Balances = {}
            relocated: set[Key] = set()
            if track == "lot" and lots and not units:
                for allocation in lots:
                    lot = self.resolver.lot(item, allocation["batch_id"], allocation)
                    key = (place, item, "fit", lot, None)
                    allocated = quantity(allocation["quantity"], scale)
                    if not allocated:
                        raise InputError("lot allocations must be positive")
                    # Different legacy lot references with the same reviewed expiry can share a native lot.
                    keys[key] = exact_sum([keys.get(key, Decimal(0)), allocated])
                if len({lot["batch_id"] for lot in lots}) != len(lots):
                    raise InputError("duplicate lot allocation")
            elif track == "serial" and units and not lots:
                for allocation in units:
                    serial = self.resolver.unit(item, allocation)
                    condition = allocation.get("condition", "fit")
                    key = (place, item, condition, None, serial)
                    if condition not in ("fit", "damaged") or key in keys:
                        raise InputError("duplicate serial or invalid serial condition")
                    keys[key] = Decimal(1)
                    if location := allocation.get("from"):
                        self.relocate_serial(room, place, item, serial, location)
                        relocated.add(key)
            elif track == "none" and not (lots or units):
                keys[(place, item, "fit", None, None)] = amount
            else:
                raise InputError(
                    "target requires explicitly reviewed lot or serial allocations"
                )
            if not amount or exact_sum(keys.values()) != amount:
                raise InputError(
                    "stock target allocations must equal its positive reviewed quantity"
                )
            if current := self.rows(pair):
                if current != keys and (
                    not relocated
                    or current
                    != {
                        key: value
                        for key, value in keys.items()
                        if key not in relocated
                    }
                ):
                    raise InputError(
                        "additive stock target differs from a nonempty basis",
                        "BALANCE_GAP",
                    )
            self.set(pair, keys)
            for entry in row.get("source_capture_entry_ids", []):
                self.references[room, entry].update(keys)

    def relocate_serial(
        self, room: str, destination: str, item: str, unit: str, source: str
    ) -> None:
        source_room, source_place = self.resolver.locate(source)
        if room != source_room or source_place == destination:
            raise InputError(
                "serial relocation must name different places in the same room"
            )
        pair = (room, source_place, item)
        previous = self.rows(pair)
        matching = [key for key in previous if key[4] == unit]
        if len(matching) != 1 or self.before[room].get(matching[0]) != 1:
            raise InputError(
                "reviewed serial relocation does not match its guarded source",
                "BALANCE_GAP",
            )
        del previous[matching[0]]
        self.set(pair, previous)

    def remove(self, disabled: set[str], scope: set[str]) -> None:
        for room, rows in self.current.items():
            for place, item in sorted({key[:2] for key in rows if key[1] in disabled}):
                if room not in scope:
                    raise InputError(
                        "disabled item found outside reviewed inventory room scope"
                    )
                self.set((room, place, item), {})

    def validate_serials(self) -> None:
        before = {
            key[4]: room for room, rows in self.before.items() for key in rows if key[4]
        }
        seen = set()
        for room, rows in self.current.items():
            for key in rows:
                serial = key[4]
                if serial is None:
                    continue
                if serial in seen or (serial in before and before[serial] != room):
                    raise InputError(
                        "duplicate serial or cross-room commissioning move"
                    )
                seen.add(serial)
