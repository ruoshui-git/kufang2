"""Aggregate ledger and observation reconciliation against a synthetic-ready CSV adapter."""

from __future__ import annotations

from collections import Counter, defaultdict
from decimal import Decimal
from typing import TypeVar

from .basis import Basis, BasisClient, Identities, Selection, Selector, fetch_basis
from .client import APIError
from .model import (
    MAX_ROWS,
    InputError,
    Object,
    base_unit,
    decimal_text,
    exact_sum,
    ident,
    integer,
    object_,
    quantity,
    read_targets,
    records,
)
from .observations import STATUSES, entry_identity, register_status

T = TypeVar("T")


def groups(sequence: list[T], size: int) -> list[list[T]]:
    return [sequence[index : index + size] for index in range(0, len(sequence), size)]


def read_items(
    ids: set[Selector], codes: set[Selector], client: BasisClient
) -> dict[tuple[str, str], Object]:
    catalog: dict[tuple[str, str], Object] = {}
    known_codes: set[str] = set()

    def retain(result: Basis) -> None:
        catalog.update(result.catalog)
        known_codes.update(result.codes)

    for chunk in groups(sorted(ids), MAX_ROWS):
        retain(fetch_basis(Selection(catalog=set(chunk)), client, None))

    def resolve(chunk: list[Selector]) -> None:
        pending = [selector for selector in chunk if selector[2] not in known_codes]
        if not pending:
            return
        try:
            retain(fetch_basis(Selection(catalog=set(pending)), client, None))
        except APIError as exc:
            missing = (exc.status, exc.code) == (404, "NOT_FOUND")
            # The basis route uses the bare selector pointer for duplicates
            # discovered after code-to-UUID resolution.
            duplicate = (exc.status, exc.code) == (422, "INVALID_FIELD") and any(
                exc.field == f"/catalog/{index}" for index in range(1, len(pending))
            )
            if not (missing or duplicate):
                raise
            if len(pending) > 1:
                middle = len(pending) // 2
                resolve(pending[:middle])
                resolve(pending[middle:])

    for chunk in groups(sorted(codes), MAX_ROWS):
        resolve(chunk)
    return catalog


def reconcile(
    register: list[dict[str, str]],
    mapping: Object,
    accepted: list[Object],
    client: BasisClient | None,
    offline: Object | None = None,
) -> Object:
    identities = Identities(mapping)
    rooms = identities.scope()
    if not rooms:
        raise InputError("reconciliation requires an explicit authoritative roomScope")
    gaps: Counter[str] = Counter()
    if mapping.get("completeRoomScope") is not True:
        gaps["room_scope_unconfirmed"] += 1
    saved = None if offline is None else Basis(offline)
    if saved is not None:
        saved.assert_selection(Selection(rooms=rooms))
        room_state = {room: saved.rooms[room] for room in rooms}
    else:
        if client is None:
            raise InputError(
                "an intake client or a verified basis snapshot is required"
            )
        room_state = fetch_basis(Selection(rooms=rooms), client, None).rooms

    actual: dict[tuple[str, str], Decimal] = defaultdict(Decimal)
    for room, state in room_state.items():
        for key, amount in read_targets(state["targets"]).items():
            actual[key[1], room] = exact_sum([actual[key[1], room], amount])

    ids = {("item", "id", item) for item, _ in actual}
    codes = set()
    for row in register:
        if value := row["Item 编号"]:
            try:
                selector = identities.item_selector(value)
            except InputError:
                continue
            if selector[1] == "id":
                ids.add(selector)
            else:
                codes.add(selector)
    if saved is not None:
        catalog = saved.catalog
    else:
        assert client is not None
        catalog = read_items(ids, codes, client)

    by_code = Basis(
        {
            "rooms": [],
            "catalog": list(catalog.values()),
            "collections": [],
            "observations": [],
            "covers": [],
        }
    )
    expected: dict[tuple[str, str], tuple[str, Decimal]] = {}
    register_pairs: set[tuple[str, str]] = set()
    invalid_pairs: set[tuple[str, str]] = set()
    repeated_pairs = 0
    unique_observations: dict[str, str] = {}
    observation_invalid: set[str] = set()
    duplicates: Counter[str] = Counter()
    source = identities.section("entries")
    for row in register:
        capture = row["entry_id"]
        status = register_status(row["状态"])
        if not capture:
            gaps["missing_register_observation_id"] += 1
        elif capture in unique_observations:
            duplicates[capture] += 1
            if unique_observations[capture] != status:
                observation_invalid.add(capture)
        else:
            unique_observations[capture] = status

        if not row["Item 编号"]:
            if row["线上数量(本房间)"] or status == "imported":
                gaps["missing_register_item"] += 1
            continue
        try:
            room, _ = identities.locate(
                source.get(capture, {}).get("location") or row["房间"]
            )
        except InputError:
            gaps["unmapped_register_room"] += 1
            continue
        if room not in rooms:
            gaps["register_room_outside_scope"] += 1
            continue
        try:
            ref = row["Item 编号"]
            native = by_code.item(
                identities.item_selector(ref),
                identities.section("items").get(ref, {}).get("code"),
            )
        except InputError:
            gaps["unmapped_register_item"] += 1
            continue
        pair = (native["id"], room)
        register_pairs.add(pair)
        if not row["线上数量(本房间)"]:
            if status == "imported":
                gaps["missing_register_balance"] += 1
            continue
        try:
            unit = base_unit(row["单位(线上)"])
            if unit != base_unit(native["values"].get("baseUnit")):
                raise InputError("register unit disagrees with catalog")
            value = quantity(
                row["线上数量(本房间)"], identities.scale(unit), aggregate=True
            )
        except InputError:
            gaps["invalid_register_quantity_or_unit"] += 1
            invalid_pairs.add(pair)
            continue
        if pair in expected:
            if expected[pair] == (unit, value):
                repeated_pairs += 1
            else:
                invalid_pairs.add(pair)
        else:
            expected[pair] = (unit, value)
    gaps["conflicting_or_invalid_balance_pairs"] = len(invalid_pairs)
    gaps["duplicate_register_observations"] = len(duplicates)
    gaps["conflicting_register_observation_status"] = len(observation_invalid)

    declared: dict[str, tuple[int, str, bool]] = {}
    for result in accepted:
        payload = object_(result.get("data", result), "accepted plan result")
        for observation in records(
            payload.get("observations"), "accepted observations"
        ):
            identifier = ident(observation["id"], "accepted observation ID")
            revision = integer(
                observation["revision"], "accepted observation revision", 1
            )
            state = observation["status"]
            if (
                state not in STATUSES
                or type(observation.get("needsReview")) is not bool
            ):
                raise InputError("invalid accepted observation outcome")
            current = declared.get(identifier)
            outcome = revision, state, observation["needsReview"]
            if current is None or revision > current[0]:
                declared[identifier] = outcome
            elif revision == current[0] and current != outcome:
                raise InputError(
                    "accepted results disagree about the same observation revision"
                )

    observed_revisions = {}
    selected_observations: dict[str, str] = {}
    for entry in unique_observations:
        definition = source.get(entry, {})
        collection = definition.get("collection")
        if not isinstance(collection, str) or not collection.strip():
            gaps["unmapped_register_observations"] += 1
            continue
        identifier = entry_identity(collection, entry)
        selected_observations[entry] = identifier
    observations_to_check = set(declared) | set(selected_observations.values())
    if saved is not None:
        observed_revisions.update(saved.observations)
    elif client is not None:

        def resolve_observations(selectors: list[str]) -> None:
            try:
                observed_revisions.update(
                    fetch_basis(
                        Selection(observations=set(selectors)), client, None
                    ).observations
                )
            except APIError as exc:
                if (exc.status, exc.code) != (404, "NOT_FOUND"):
                    raise
                if len(selectors) > 1:
                    middle = len(selectors) // 2
                    resolve_observations(selectors[:middle])
                    resolve_observations(selectors[middle:])

        for chunk in groups(sorted(observations_to_check), 1000):
            resolve_observations(chunk)

    register_statuses: Counter[str] = Counter()
    native_statuses: Counter[str] = Counter()
    for identifier in sorted(observed_revisions.keys() & declared.keys()):
        revision, state, review = declared[identifier]
        if revision == observed_revisions[identifier]["revision"]:
            native_statuses[state] += 1
            gaps["observations_needing_review"] += int(review)
    for entry, status in unique_observations.items():
        if entry in observation_invalid:
            continue
        register_statuses[status if status in STATUSES else "unknown"] += 1
        if status not in STATUSES:
            gaps["unhandled_register_observation_status"] += 1
        if entry not in selected_observations:
            continue
        identifier = selected_observations[entry]
        if identifier not in observed_revisions:
            gaps["missing_native_observation"] += 1
        elif identifier not in declared:
            gaps["missing_accepted_observation_status"] += 1
        elif declared[identifier][0] != observed_revisions[identifier]["revision"]:
            gaps["stale_accepted_observation_status"] += 1
        elif declared[identifier][1] != status:
            gaps["observation_status_mismatch"] += 1
    gaps["native_observations_outside_register"] = len(
        (observed_revisions.keys() & declared.keys())
        - set(selected_observations.values())
    )

    units: dict[str, dict[str, Decimal]] = defaultdict(lambda: defaultdict(Decimal))
    for pair, (unit, amount) in expected.items():
        if pair in invalid_pairs:
            continue
        units[unit]["register"] = exact_sum([units[unit]["register"], amount])
        if actual.get(pair, Decimal(0)) != amount:
            gaps["quantity_mismatch"] += 1
    for pair, amount in actual.items():
        if pair not in expected and pair not in invalid_pairs:
            gaps[
                "catalogue_only_balance"
                if pair not in register_pairs
                else "missing_expected_balance"
            ] += 1
        try:
            item = catalog["item", pair[0]]
            unit = base_unit(item["values"].get("baseUnit"))
            quantity(amount, identities.scale(unit), aggregate=True)
        except (InputError, KeyError):
            gaps["missing_or_incompatible_native_unit"] += 1
            continue
        units[unit]["native"] = exact_sum([units[unit]["native"], amount])
    serials: dict[tuple[str, str], set[str]] = defaultdict(set)
    for room, state in room_state.items():
        for key in read_targets(state["targets"]):
            if key[4] is not None:
                serials[key[1], room].add(key[4])
    reviewed_serials: dict[tuple[str, str], set[str]] = {}
    for row in records(
        mapping.get("serialEvidence", []), "reviewed serial reconciliation"
    ):
        item = by_code.item(identities.item_selector(row["item"]))["id"]
        room, _ = identities.locate(row["room"])
        pair = (item, room)
        if room not in rooms or pair in reviewed_serials:
            raise InputError("duplicate or out-of-scope serial reconciliation evidence")
        if not isinstance(row.get("units"), list):
            raise InputError("reviewed serial evidence must enumerate unit IDs")
        serial_ids = {ident(value, "reviewed serial UUID") for value in row["units"]}
        if len(serial_ids) != len(row["units"]):
            raise InputError("duplicate serial in reviewed reconciliation evidence")
        reviewed_serials[pair] = serial_ids
    for pair in serials.keys() | reviewed_serials.keys():
        if pair not in reviewed_serials:
            gaps["serial_evidence_gap"] += 1
        elif serials.get(pair, set()) != reviewed_serials[pair]:
            gaps["serial_identity_mismatch"] += 1
    return {
        "schemaVersion": 1,
        "matched": not any(gaps.values()),
        "rooms": len(rooms),
        "items": len({item for item, _ in actual.keys() | register_pairs}),
        "stockPairs": {
            "register": len(expected) - len(expected.keys() & invalid_pairs),
            "native": len(actual),
            "repeatedEqualRows": repeated_pairs,
        },
        "totalsByUnit": {
            unit: {side: decimal_text(totals[side]) for side in ("register", "native")}
            for unit, totals in sorted(units.items())
        },
        "observations": {
            "register": dict(sorted(register_statuses.items())),
            "native": dict(sorted(native_statuses.items())),
        },
        "gaps": {key: value for key, value in sorted(gaps.items()) if value},
    }
