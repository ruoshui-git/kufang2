from calendar import monthrange
from datetime import date, datetime
from decimal import Decimal

from . import db, ledger
from .access import Access, Scope, version
from .wire import GLOBAL, Error, decimal, instant


def audit(access: Access, now: datetime, resource: str, key: str, action: str, evidence: dict) -> None:
    db.insert(
        "audit",
        {
            "actor_id": access.actor,
            "at": now,
            "object_type": resource,
            "object_key": key,
            "action": action,
            "evidence": db.jsonb(evidence),
        },
    )


def item_result(identity: str) -> dict:
    item = ledger.master_item(identity)
    codes = db.rows("SELECT code, canonical FROM item_code WHERE item_id = %s ORDER BY code", (identity,))
    conversions = db.rows(
        'SELECT entry_unit,factor FROM conversion WHERE item_id = %s ORDER BY entry_unit COLLATE "C"',
        (identity,),
    )
    return {
        "id": identity,
        "code": next((code["code"] for code in codes if code["canonical"]), None),
        "aliases": [r["code"] for r in codes if not r["canonical"]],
        "name": item["name"],
        "description": item["description"],
        "category": item["category"],
        "variant": item["variant"],
        "baseUnit": item["base_unit"],
        "tracking": item["tracking"],
        "isSet": item["is_set"],
        "compositionNote": item["composition_note"],
        "retired": item["retired"],
        "version": item["revision"],
        "conversions": [{"entryUnit": c["entry_unit"], "factor": decimal(c["factor"])} for c in conversions],
    }


def item_guards(identity: str, body: dict) -> None:
    for code in sorted({body["baseUnit"], *(row["entryUnit"] for row in body["conversions"])}):
        db.advisory("unit", code, shared=True)
    db.advisory("item", identity)
    for code in sorted(
        {
            body["code"],
            *body.get("aliases", []),
            *(
                r["code"]
                for r in db.rows(
                    "SELECT code FROM item_code WHERE item_id = %s",
                    (identity,),
                )
            ),
        }
    ):
        db.advisory("item_code", code)


def save_item(
    access: Access,
    identity: str,
    body: dict,
    now: datetime,
    submitted_indices: tuple[int, ...],
    *,
    create: bool,
) -> dict:
    current = db.one("SELECT * FROM item WHERE id = %s", (identity,))
    if create and current is not None:
        raise Error("IDENTITY_CONFLICT")
    if not create and current is None:
        raise Error("NOT_FOUND")
    if current:
        version(body["expectedVersion"], current["revision"])
    access.require("catalog_write")
    if current and (current["base_unit"], current["tracking"]) != (body["baseUnit"], body["tracking"]):
        if db.value("SELECT EXISTS (SELECT 1 FROM event_line WHERE item_id = %s)", (identity,)):
            raise Error("REFERENCE_IN_USE")
    if body.get("retired") and db.value(
        "SELECT EXISTS (SELECT 1 FROM holding WHERE item_id = %s AND qty > 0) OR EXISTS "
        "(SELECT 1 FROM loan_allocation x JOIN allocation a "
        "ON (a.event_id,a.line_no,a.allocation_no) = (x.checkout_id,x.line_no,x.allocation_no) "
        "WHERE a.item_id = %s AND x.remaining > 0)",
        (identity, identity),
    ):
        raise Error("REFERENCE_IN_USE")
    units = {body["baseUnit"], *(r["entryUnit"] for r in body["conversions"])}
    if db.value("SELECT count(*) FROM unit WHERE code = ANY(%s::text[])", (sorted(units),)) != len(units):
        raise Error("NOT_FOUND")
    for index, conversion in zip(submitted_indices, body["conversions"], strict=True):
        if conversion["entryUnit"] == body["baseUnit"] and conversion["factor"] != "1":
            raise Error("INVALID_FIELD", f"/conversions/{index}/factor")
    aliases = body.get("aliases", [])
    if body["code"] in aliases:
        raise Error("INVALID_FIELD", "/aliases")
    codes = sorted({body["code"], *aliases})
    if db.value(
        "SELECT EXISTS (SELECT 1 FROM item_code WHERE code = ANY(%s::text[]) AND item_id <> %s)",
        (codes, identity),
    ):
        raise Error("IDENTITY_CONFLICT")
    values = {
        "name": body["name"],
        "description": body["description"],
        "category": body["category"],
        "variant": body["variant"],
        "base_unit": body["baseUnit"],
        "tracking": body["tracking"],
        "is_set": body["isSet"],
        "composition_note": body["compositionNote"],
        "retired": body.get("retired", False),
    }
    if current:
        pairs = ", ".join(f"{field} = %s" for field in values)
        db.run(
            f"UPDATE item SET {pairs}, revision = revision + 1 WHERE id = %s", (*values.values(), identity)
        )
        db.run("UPDATE item_code SET canonical = false WHERE item_id = %s AND canonical", (identity,))
        db.run("DELETE FROM conversion WHERE item_id = %s", (identity,))
    else:
        db.insert("item", {"id": identity, **values})
    for code in codes:
        # Existing codes are retained permanently, including aliases omitted from an edit.
        db.run(
            "INSERT INTO item_code (code,item_id,canonical) VALUES (%s,%s,%s) "
            "ON CONFLICT (code) DO UPDATE SET canonical = excluded.canonical",
            (code, identity, code == body["code"]),
        )
    db.many(
        "INSERT INTO conversion (item_id,entry_unit,factor) VALUES (%s,%s,%s)",
        ((identity, x["entryUnit"], Decimal(x["factor"])) for x in body["conversions"]),
    )
    result = item_result(identity)
    audit(access, now, "item", identity, "create" if create else "update", result)
    return result


def lot_guards(identity: str, item: str, code: str | None) -> None:
    db.advisory("item", item, shared=True)
    for key in sorted({identity, f"{item}/{code}"} if code is not None else {identity}):
        db.advisory("lot", key)


def save_lot(access: Access, identity: str, body: dict, now: datetime, create: bool) -> dict:
    current = db.one("SELECT * FROM lot WHERE id = %s", (identity,))
    if create and current is not None:
        raise Error("IDENTITY_CONFLICT")
    revision = 1
    if current:
        old = ledger.lot_latest(identity)["revision"]
        version(body["expectedVersion"], old)
        revision = old + 1
    access.require("catalog_write")
    item = current["item_id"] if current else body["itemId"]
    if ledger.master_item(item)["tracking"] != "lot":
        raise Error("ALLOCATION_MISMATCH")
    code = current["code"] if current else body["code"]
    if create and db.value("SELECT id FROM lot WHERE item_id = %s AND code = %s", (item, code)):
        raise Error("IDENTITY_CONFLICT")
    first = date.fromisoformat(body["first"]) if body["first"] else None
    last = date.fromisoformat(body["last"]) if body["last"] else None
    made = date.fromisoformat(body["manufacturedOn"]) if body["manufacturedOn"] else None
    precision = body["precision"]
    if precision == "unknown":
        if first is not None or last is not None:
            raise Error("INVALID_FIELD", "/first" if first else "/last")
    else:
        if first is None or last is None or first > last:
            raise Error("INVALID_FIELD", "/first" if first is None else "/last")
        if precision == "day" and first != last:
            raise Error("INVALID_FIELD", "/last")
        if precision == "month" and (
            first.day != 1 or last != first.replace(day=monthrange(first.year, first.month)[1])
        ):
            raise Error("INVALID_FIELD", "/first" if first.day != 1 else "/last")
        if made and made > last:
            raise Error("INVALID_FIELD", "/manufacturedOn")
    if create:
        db.insert("lot", {"id": identity, "item_id": item, "code": code})
    db.insert(
        "lot_revision",
        {
            "lot_id": identity,
            "revision": revision,
            "manufactured_on": made,
            "expiry_first": first,
            "expiry_last": last,
            "precision": precision,
            "source_note": body["sourceNote"],
        },
    )
    result = {k: v for k, v in body.items() if k != "expectedVersion"}
    result.update(id=identity, itemId=item, code=code, version=revision)
    audit(access, now, "lot", identity, "create" if create else "update", result)
    return result


def unit_guards(body: dict) -> None:
    db.advisory("item", body["itemId"], shared=True)
    for key in sorted({body["id"], f"tag/{body['assetTag']}"}):
        db.advisory("tracked_unit", key)


def save_unit(access: Access, body: dict, now: datetime) -> dict:
    access.require("catalog_write")
    if ledger.master_item(body["itemId"])["tracking"] != "serial":
        raise Error("ALLOCATION_MISMATCH")
    if db.value(
        "SELECT EXISTS (SELECT 1 FROM tracked_unit WHERE id = %s OR asset_tag = %s)",
        (body["id"], body["assetTag"]),
    ):
        raise Error("IDENTITY_CONFLICT")
    db.insert(
        "tracked_unit",
        {
            "id": body["id"],
            "item_id": body["itemId"],
            "asset_tag": body["assetTag"],
            "manufacturer_serial": body["manufacturerSerial"],
        },
    )
    audit(access, now, "tracked_unit", body["id"], "create", body)
    return body


def place_result(access: Access, identity: str) -> dict:
    access.visible_places({identity})
    row = access.places[identity]
    return {
        "id": identity,
        "parentId": row["parent_id"],
        "roomId": row["room_id"],
        "code": row["code"],
        "label": row["label"],
        "kind": row["kind"],
        "storable": row["storable"],
        "retired": row["retired"],
        "phase": row["phase"],
        "revision": row["revision"],
        "liveAt": instant(row["live_at"]) if row["live_at"] else None,
    }


def retire(access: Access, identity: str, scope: Scope, expected: int, now: datetime) -> dict:
    row = access.places[identity]
    version(expected, row["revision"], revision=True)
    access.require("retire_place", scope.places | {identity})
    if not access.active(identity):
        raise Error("PLACE_INELIGIBLE")
    descendants = sorted(access.descendants(identity))
    if db.value(
        "SELECT EXISTS (SELECT 1 FROM holding WHERE place_id = ANY(%s::uuid[]) AND qty > 0) "
        "OR EXISTS (SELECT 1 FROM loan_allocation WHERE source_place_id = ANY(%s::uuid[]) AND remaining > 0)",
        (descendants, descendants),
    ):
        raise Error("REFERENCE_IN_USE")
    db.run("UPDATE place SET retired = true, revision = revision + 1 WHERE id = %s", (identity,))
    access.increment((access.touched(scope.places | {identity})) - {identity})
    audit(access, now, "place", identity, "retire", {"revision": expected + 1})
    return {"id": identity, "revision": expected + 1, "retired": True}


def edit_grants(access: Access, body: dict, now: datetime, submitted_indices: tuple[int, ...]) -> dict:
    access.require("manage_grants")
    target = body["accountId"]
    if not db.value("SELECT id FROM account WHERE id = %s", (target,)):
        raise Error("NOT_FOUND")
    for index, grant in zip(submitted_indices, body["grants"], strict=True):
        if grant["name"] in GLOBAL and grant["placeId"] is not None:
            raise Error("INVALID_FIELD", f"/grants/{index}/placeId")
        if grant["mode"] == "approval" and grant["name"] not in {"adjust", "dispose"}:
            raise Error("INVALID_FIELD", f"/grants/{index}/mode")
    db.run("DELETE FROM capability WHERE account_id = %s", (target,))
    db.many(
        "INSERT INTO capability (account_id,name,place_id,mode) VALUES (%s,%s,%s,%s)",
        ((target, g["name"], g["placeId"], g["mode"]) for g in body["grants"]),
    )
    audit(access, now, "account", target, "replace_grants", body)
    return body
