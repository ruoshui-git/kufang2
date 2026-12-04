import json
from collections.abc import Callable
from datetime import datetime

from . import catalog, db, inventory, ledger, workflows
from .access import Access, Scope, event_places
from .wire import Error

type Clock = Callable[[], datetime]


def discover(access: Access, route: str, target: dict, body: dict) -> Scope:
    if route in inventory.MOVEMENTS:
        return inventory.scope_for(access, inventory.MOVEMENTS[route], target, body)
    scope = Scope()
    if route == "POST /counts":
        scope.places.update(body["placeIds"])
        lots, units = inventory.references(body, scope)
        inventory.damage_scope(scope, inventory.damage_source_ids(body))
        inventory.trace_visibility(access, scope, lots, units)
    elif route == "POST /counts/{id}/confirm":
        scope, _, _ = workflows.count_scope(access, target["id"])
    elif route in {"POST /openings/replace", "POST /rooms/{id}/go-live"}:
        room = body["roomId"] if route == "POST /openings/replace" else target["id"]
        scope = workflows.room_scope(access, room)
        submitted = Scope()
        lots, units = inventory.references(body, submitted)
        inventory.trace_visibility(access, submitted, lots, units)
        scope.places.update(submitted.places)
        scope.items.update(submitted.items)
        if not scope.places:
            scope.places.add(room)
    elif route == "POST /places/{id}/retire":
        location = target["id"]
        access.visible_places({location})
        scope.places.update(p for p in access.descendants(location) if access.places[p]["storable"])
        if not scope.places:
            scope.places.add(location)
    elif route in {"POST /lots", "POST /units/tracked"}:
        scope.items.add(body["itemId"])
    elif route == "PUT /lots/{id}":
        scope.items.add(ledger.lot_latest(target["id"])["item_id"])
    elif route == "PUT /items/{id}":
        scope.items.add(target["id"])
    elif route == "PUT /admin/grants":
        scope.places.update(item["placeId"] for item in body["grants"] if item["placeId"])
    access.check_scope(scope)
    return scope


def execute(
    access: Access,
    route: str,
    target: dict,
    body: dict,
    scope: Scope,
    clock: Clock,
    checkpoint: Callable[[str], None],
    *,
    submitted_indices: tuple[int, ...],
    damage_fields: dict[str, dict[int, str]],
) -> dict:
    if route in inventory.MOVEMENTS:
        return movement(
            access, route, target, body, scope, clock, checkpoint, submitted_indices, damage_fields
        )
    identity = target.get("id", body.get("id", ""))
    if route in {"POST /items", "PUT /items/{id}"}:
        catalog.item_guards(identity, body)
        checkpoint("After-Guards")
        result = catalog.save_item(
            access, identity, body, clock(), submitted_indices, create=route.startswith("POST ")
        )
        scope.items.add(identity)
        return result
    if route in {"POST /lots", "PUT /lots/{id}"}:
        catalog.lot_guards(identity, next(iter(scope.items)), body.get("code"))
        checkpoint("After-Guards")
        return catalog.save_lot(access, identity, body, clock(), create=route.startswith("POST "))
    if route == "POST /units/tracked":
        catalog.unit_guards(body)
        checkpoint("After-Guards")
        return catalog.save_unit(access, body, clock())
    if route == "PUT /admin/grants":
        access.lock_places(set(), scope.places)
        checkpoint("After-Guards")
        return catalog.edit_grants(access, body, clock(), submitted_indices)
    if route == "POST /places/{id}/retire":
        access.lock_places(access.touched(scope.places | {identity}))
        checkpoint("After-Guards")
        return catalog.retire(access, identity, scope, body["expectedRevision"], clock())
    if route in {"POST /openings/replace", "POST /rooms/{id}/go-live"}:
        room = body.get("roomId", identity)
        operational = workflows.room_scope(access, room)
        operational.items.update(scope.items)
        before = workflows.opening_guards(access, operational, room, body)
        scope.items.update(operational.items)
        scope.places.update(operational.places)
        checkpoint("After-Guards")
        now = clock()
        if route == "POST /rooms/{id}/go-live":
            return workflows.go_live(access, operational, room, body["expectedRevision"], now)
        return workflows.opening_replace(access, operational, body, before, now, submitted_indices)
    if route in {"POST /counts", "POST /counts/{id}/confirm"}:
        db.advisory("count", identity)
        if route == "POST /counts":
            selected = set(body["placeIds"])
            access.lock_places(access.touched(selected), scope.places - selected)
            keys = {
                ledger.Key.row(row)
                for row in db.rows(
                    "SELECT * FROM holding WHERE place_id = ANY(%s::uuid[])",
                    (sorted(selected),),
                )
            }
            guard_scope = Scope(items=scope.items | {key.item for key in keys})
            inventory.master_guards(body, guard_scope, keys)
            checkpoint("After-Guards")
            return workflows.count_preview(access, scope, body, clock(), submitted_indices)
        db.run("SELECT id FROM count_session WHERE id = %s FOR UPDATE", (identity,))
        submitted, review, records = workflows.count_scope(access, identity)
        access.lock_places(access.touched(submitted.places))
        inventory.master_guards(body, submitted, {ledger.Key.row(r) for r in records})
        checkpoint("After-Guards")
        try:
            return workflows.count_confirm(access, submitted, review, records, body["reviewDigest"], clock())
        except Error as error:
            if error.field is None:
                raise
            raise Error(error.code) from None
    raise Error("NOT_FOUND")


def movement(
    access: Access,
    route: str,
    target: dict,
    body: dict,
    scope: Scope,
    clock: Clock,
    checkpoint: Callable[[str], None],
    submitted_indices: tuple[int, ...],
    damage_fields: dict[str, dict[int, str]],
) -> dict:
    kind = inventory.MOVEMENTS[route]
    affected = Scope()
    if kind == "correction":
        inventory.inherit_event(affected, target["E"])
    elif kind == "custody_recovery":
        affected.places.update(scope.places)
    else:
        inventory.references(body, affected)
        for loan in inventory.existing_loans(kind, body, target):
            affected.places.add(ledger.loan_row(loan)["source_place_id"])
    access.lock_places(access.touched(affected.places), scope.places - affected.places)
    original = int(target["E"]) if kind == "correction" else None
    inventory.master_guards(body, scope, original=original)
    inventory.lock_dependencies(kind, target, body)
    if kind == "custody_recovery":
        access.visible_unit(body["unitId"])
    for upload in sorted(scope.uploads):
        db.advisory("upload", upload)
    checkpoint("After-Guards")
    post = inventory.prepare(access, scope, kind, target, body, clock(), submitted_indices, damage_fields)
    identity = ledger.post_event(access, post)
    if kind == "custody_recovery":
        # Retain the full source read scope even when only one unit changed custody.
        scope.places.update(event_places(body["sourceEventId"]))
    if body.get("evidence"):
        # Staged byte publication is a P3b surface. Roll back the whole ledger command
        # when a requested association cannot be published by this prototype.
        raise Error("FILE_REQUIRED")
    return ledger.posted(identity)


def replay(ar: db.Row, access: Access, expected_digest: str) -> tuple[int, dict]:
    scope = Scope.from_wire(json.loads(ar["targets_text"]))
    response = json.loads(ar["response_text"])
    if response["data"].get("kind") == "custody_recovery":
        # Earlier receipts recorded only the recovered unit's endpoints.
        scope.places.update(event_places(response["data"]["originalId"]))
        unit = db.value(
            "SELECT tracked_unit_id FROM custody_recovery WHERE event_id = %s", (response["data"]["eventId"],)
        )
        if unit is None:
            raise Error("NOT_FOUND")
        access.visible_unit(unit)
    access.check_scope(scope)
    if ar["digest"] != expected_digest:
        raise Error("KEY_CONFLICT")
    return ar["http_status"], response
