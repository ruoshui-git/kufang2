"""Wire normalization and independent acceptance checks for explicit live plans."""

from __future__ import annotations

from .model import (
    MAX_ROWS,
    InputError,
    Object,
    boolean,
    canonical,
    decimal_text,
    digest,
    ident,
    instant,
    integer,
    key_order,
    key_tuple,
    object_,
    quantity,
    records,
    sha,
    string,
)

KINDS = ("recount", "transfer", "lot_issue")
SOURCE_TEXT = (
    "title",
    "quantity",
    "unit",
    "countDetail",
    "dimensions",
    "normalizedDimensions",
    "notes",
    "entryNotes",
    "expiry",
)


def event_id(value: object) -> str:
    if (
        not isinstance(value, str)
        or not value.isascii()
        or not value.isdigit()
        or value.startswith("0")
        or len(value) > 19
        or int(value) >= 2**63
    ):
        raise InputError("invalid native event or delta ID")
    return value


def fields(row: Object, required: set[str], optional: set[str]) -> Object:
    if not required <= row.keys() or row.keys() - required - optional:
        raise InputError("invalid fields in the live-operation input")
    return {**dict.fromkeys(optional), **row}


def ordered(rows: object, *keys: str) -> list[Object]:
    entries = records(rows, "live plan rows")
    decorated = [(tuple(row.get(key) or "" for key in keys), row) for row in entries]
    if len({key for key, _ in decorated}) != len(entries):
        raise InputError("repeated identity in live plan")
    return [row for _, row in sorted(decorated, key=lambda entry: entry[0])]


def planned_key(raw: object) -> Object:
    key = fields(
        object_(raw, "holding key"),
        {"placeId", "itemId", "condition"},
        {"lotId", "unitId"},
    )
    key_tuple(key)
    return key


def normalize_operation(operation: Object) -> Object:
    row = fields(operation, {"id", "kind", "input"}, {"basisDigest"})
    ident(row["id"], "operation ID")
    if row["basisDigest"] is not None:
        digest(row["basisDigest"], "operation basis digest")
    kind = row["kind"]
    raw = object_(row["input"], "native operation input")
    if kind == "recount":
        native = fields(raw, {"placeIds", "observations"}, {"observedAt"})
        places = [ident(place, "count place") for place in native["placeIds"]]
        if not places or len(places) != len(set(places)):
            raise InputError("recounts require distinct selected places")
        native["placeIds"] = sorted(places)
        observations = []
        for raw_observation in records(native["observations"], "count observations"):
            observation = fields(
                raw_observation, {"key", "qty"}, {"reason", "damageFrom"}
            )
            key = planned_key(observation["key"])
            if (
                key["placeId"] not in native["placeIds"]
                or key["lotId"]
                or key["unitId"]
            ):
                raise InputError("recounts require untracked keys at selected places")
            observation.update(
                key=key,
                qty=decimal_text(quantity(observation["qty"], wire=True)),
                damageFrom=damage_uses(observation["damageFrom"]),
            )
            observations.append(observation)
        keys = [key_tuple(observation["key"]) for observation in observations]
        if not keys or len(keys) != len(set(keys)):
            raise InputError("recounts require distinct observations")
        native["observations"] = sorted(
            observations, key=lambda item: key_order(key_tuple(item["key"]))
        )
        if native["observedAt"] is not None:
            native["observedAt"] = instant(native["observedAt"])
        return {**row, "input": native}
    if kind not in KINDS:
        raise InputError("unknown explicit live operation")
    issue = kind == "lot_issue"
    native = fields(
        raw,
        {"lines", "purpose"} if issue else {"lines"},
        {
            "effectiveAt",
            "note",
            "replacesCorrectionId",
            "activityId",
            "recorderId",
            "handlerId",
            "witnessId",
        },
    )
    if issue and native["purpose"] != "distribution":
        raise InputError("lot issues require distribution")
    for name in ("activityId", "recorderId", "handlerId", "witnessId"):
        if native[name] is None:
            native.pop(name)
        else:
            ident(native[name], name)
    if native["effectiveAt"] is not None:
        native["effectiveAt"] = instant(native["effectiveAt"])
    if native["replacesCorrectionId"] is not None:
        event_id(native["replacesCorrectionId"])
    lines = []
    for raw_line in records(native["lines"], "movement lines"):
        required = {"itemId", "condition", "from", "entryUnit", "qty", "allocations"}
        line = fields(
            raw_line,
            required if issue else required | {"to"},
            {"confirmExpired"} if issue else set(),
        )
        ident(line["itemId"], "movement item")
        origin = ident(line["from"], "movement source")
        if issue:
            if line["condition"] != "fit":
                raise InputError("lot issues require fit stock")
            line["confirmExpired"] = boolean(
                raw_line.get("confirmExpired", False), "expiry confirmation"
            )
        elif ident(line["to"], "transfer destination") == origin or line[
            "condition"
        ] not in ("fit", "damaged"):
            raise InputError(
                "transfer requires distinct endpoints and a stock condition"
            )
        string(line["entryUnit"], "entry unit")
        line["qty"] = positive(line["qty"])
        allocations = []
        for raw_allocation in records(line["allocations"], "movement allocations"):
            allocation = fields(
                raw_allocation, {"qty"}, {"lotId", "unitId", "damageFrom"}
            )
            if (
                allocation["unitId"] is not None
                or (allocation["lotId"] is not None) != issue
            ):
                raise InputError("unsupported allocation for the live operation")
            if issue:
                ident(allocation["lotId"], "issue lot")
            allocation.update(
                qty=positive(allocation["qty"]),
                damageFrom=damage_uses(allocation["damageFrom"]),
            )
            allocations.append(allocation)
        lines.append({**line, "allocations": allocations})
    if not lines:
        raise InputError("live movement operations require lines")
    return {**row, "input": {**native, "lines": lines}}


def positive(value: object) -> str:
    amount = quantity(value, wire=True)
    if not amount:
        raise InputError("movement quantities must be positive")
    return decimal_text(amount)


def damage_uses(rows: object) -> list[Object]:
    uses = [
        {"deltaId": event_id(use.get("deltaId")), "qty": positive(use.get("qty"))}
        for use in records([] if rows is None else rows, "damaged arrivals")
    ]
    if len({use["deltaId"] for use in uses}) != len(uses):
        raise InputError("repeated damaged arrival")
    return sorted(uses, key=lambda use: int(use["deltaId"]))


def operation_places(operation: Object) -> list[str]:
    native = operation["input"]
    if operation["kind"] == "recount":
        return native["placeIds"]
    return sorted(
        {line[key] for line in native["lines"] for key in ("from", "to") if key in line}
    )


def normalize_transaction(plan: Object) -> Object:
    if (
        type(plan.get("schemaVersion")) is not int
        or plan["schemaVersion"] != 2
        or plan.get("mode") != "transaction"
        or "rooms" in plan
    ):
        raise InputError(
            "a live plan requires explicit schemaVersion 2 and mode transaction"
        )
    source = fields(
        object_(plan.get("source"), "live plan source"),
        {"system", "batchRef", "packageDigest", "batchDigest"},
        {"partRef", "approvedBatchAt"},
    )
    if source["approvedBatchAt"] is not None:
        source["approvedBatchAt"] = instant(source["approvedBatchAt"])
    operations = [
        normalize_operation(row)
        for row in records(plan.get("operations"), "live operations")
    ]
    if not 0 < len(operations) <= MAX_ROWS or len(
        {row["id"] for row in operations}
    ) != len(operations):
        raise InputError(
            "live plans require distinct operations within the operation limit"
        )
    lines = [line for row in operations for line in row["input"].get("lines", [])]
    observations = sum(len(row["input"].get("observations", [])) for row in operations)
    if (
        len(lines) + observations > MAX_ROWS
        or sum(len(line["allocations"]) for line in lines) > 5_000
    ):
        raise InputError("live plan exceeds movement or count bounds", "LIMIT")
    room_basis = ordered(plan.get("roomBasis"), "roomId")
    place_basis = ordered(plan.get("placeBasis"), "placeId")
    for row in room_basis:
        fields(row, {"roomId", "expectedRevision"}, set())
        ident(row["roomId"], "basis room")
        integer(row["expectedRevision"], "room revision")
    for row in place_basis:
        fields(row, {"placeId", "roomId", "expectedRevision"}, set())
        ident(row["placeId"], "basis place")
        ident(row["roomId"], "owning room")
        integer(row["expectedRevision"], "place revision")
    if {row["placeId"] for row in place_basis} != {
        place for row in operations for place in operation_places(row)
    } or {row["roomId"] for row in room_basis} != {
        row["roomId"] for row in place_basis
    }:
        raise InputError("live plan requires the exact room and place basis")
    normalized = {
        **plan,
        "source": source,
        "roomBasis": room_basis,
        "placeBasis": place_basis,
        "operations": operations,
    }
    for key, order in (
        ("catalog", ("changeId",)),
        ("collections", ("id",)),
        ("observations", ("id",)),
        ("skips", ("rowId",)),
        ("evidence", ("digest",)),
        (
            "evidenceLinks",
            (
                "collectionId",
                "observationId",
                "roomId",
                "operationId",
                "digest",
                "filename",
            ),
        ),
        ("media", ("itemId", "placeId", "role", "digest")),
    ):
        normalized[key] = ordered(plan.get(key), *order)
    normalized["collections"] = [
        {"deferredReason": None, "expectedRevision": None, **row}
        for row in normalized["collections"]
    ]
    normalized["observations"] = [
        normalize_observation(row) for row in normalized["observations"]
    ]
    normalized["catalog"] = [{"expected": None, **row} for row in normalized["catalog"]]
    normalized["evidenceLinks"] = [
        {
            "collectionId": None,
            "observationId": None,
            "roomId": None,
            "operationId": None,
            **row,
        }
        for row in normalized["evidenceLinks"]
    ]
    normalized["media"] = [{"placeId": None, **row} for row in normalized["media"]]
    return normalized


def normalize_observation(row: Object) -> Object:
    if boolean(row.get("resolveReview", False), "observation review flag"):
        raise InputError("live intake cannot resolve a flagged observation")
    observed = row.get("observedAt")
    return {
        "expectedRevision": None,
        "reason": None,
        "followUp": None,
        "itemId": None,
        "placeId": None,
        **row,
        "observedAt": None if observed is None else instant(observed),
        "sourceText": {
            **dict.fromkeys(SOURCE_TEXT),
            **object_(row.get("sourceText"), "source text"),
        },
        "resolveReview": False,
        "reviewedTargets": sorted(
            [
                planned_key(key)
                for key in records(row.get("reviewedTargets"), "reviewed targets")
            ],
            key=lambda key: key_order(key_tuple(key)),
        ),
    }


def operation_digests(
    plan: Object, preview: Object, *, proposals: bool = False
) -> list[str]:
    planned = plan["operations"]
    actual = records(preview.get("operations"), "preview operations")
    if len(planned) != len(actual):
        raise InputError(
            "preview operation count differs from the live plan", "REVIEW_REQUIRED"
        )
    digests = []
    for operation, row in zip(planned, actual, strict=True):
        review = object_(row.get("review"), "live operation preview")
        places = set(operation_places(operation))
        value = digest(row.get("basisDigest"), "preview operation digest")
        expected_scope = [pin for pin in plan["placeBasis"] if pin["placeId"] in places]
        preimage = {
            **{key: operation[key] for key in ("id", "kind", "input")},
            **review,
        }
        if (
            row.get("id") != operation["id"]
            or review.get("scope") != expected_scope
            or set(review) != {"scope", "time", "before", "effects"}
            or sha(canonical(preimage)) != value
            or (not proposals and value != operation["basisDigest"])
        ):
            raise InputError(
                "preview differs from the reviewed live operation", "REVIEW_REQUIRED"
            )
        digests.append(value)
    return digests


def check_accepted_transaction(result: Object, plan: Object) -> None:
    def require(condition: bool) -> None:
        if not condition:
            raise InputError(
                "committed operations or source lineage differ from the live plan",
                "ACCEPTED_VERSION_MISMATCH",
            )

    operations = records(result.get("operations"), "accepted operations")
    require("rooms" not in result and len(operations) == len(plan["operations"]))
    event_ids = set()
    for expected, row in zip(plan["operations"], operations, strict=True):
        event = event_id(row.get("eventId"))
        require(event not in event_ids)
        event_ids.add(event)
        require(
            all(
                row.get(field) == expected[field]
                for field in ("id", "kind", "basisDigest")
            )
            and row.get("placeIds") == operation_places(expected)
            and row.get("countId")
            == (expected["id"] if expected["kind"] == "recount" else None)
            and row.get("effectiveAt") == instant(row.get("effectiveAt"))
        )
    require(result.get("skips") == plan["skips"])
    for name, identity in (
        ("observations", ("id", "status")),
        ("catalog", ("changeId", "id")),
        ("media", ("itemId", "placeId", "role", "digest")),
    ):
        accepted = records(result.get(name), f"accepted {name}")
        require(
            [tuple(row.get(key) for key in identity) for row in accepted]
            == [tuple(row[key] for key in identity) for row in plan[name]]
        )
        for expected, row in zip(plan[name], accepted, strict=True):
            if name == "observations":
                revision = integer(
                    row.get("revision"), "accepted observation revision", 1
                )
                previous = expected["expectedRevision"]
                require(
                    (
                        revision == 1
                        if previous is None
                        else revision in (previous, previous + 1)
                    )
                    and type(row.get("needsReview")) is bool
                )
            elif name == "catalog":
                skipped = expected["operation"] == "skip"
                require(
                    row.get("outcome") == ("skipped" if skipped else "unchanged")
                    and (skipped or row.get("version") == expected["expected"])
                )
            else:
                ident(row.get("attachmentId"), "accepted attachment ID")
