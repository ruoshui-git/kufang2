import base64
import binascii
import hashlib
import hmac
from dataclasses import dataclass, field
from datetime import datetime

from django.http import HttpRequest

from . import db
from .wire import MAX_VERSION, Error


def b64(raw: bytes) -> str:
    return base64.urlsafe_b64encode(raw).decode().rstrip("=")


def unb64(token: str) -> bytes:
    try:
        data = base64.b64decode(token + "=" * (-len(token) % 4), altchars=b"-_", validate=True)
    except (ValueError, binascii.Error):
        raise ValueError from None
    if b64(data) != token:
        raise ValueError
    return data


def token_digest(token: str) -> str:
    data = unb64(token)
    if len(data) != 32:
        raise ValueError
    return hashlib.sha256(data).hexdigest()


def authenticate(
    request: HttpRequest, now: datetime, *, write: bool, account_to_change: str | None = None
) -> str:
    try:
        digest = token_digest(request.COOKIES.get("kufang_session", ""))
    except ValueError:
        raise Error("UNAUTHENTICATED") from None

    tentative = db.value("SELECT account_id FROM auth_session WHERE token_digest = %s", (digest,))
    if tentative is None:
        raise Error("UNAUTHENTICATED")
    if write:
        for account_id in sorted({tentative, account_to_change} - {None}):
            mode = "UPDATE" if account_id == account_to_change else "SHARE"
            db.run(f"SELECT id FROM account WHERE id = %s FOR {mode}", (account_id,))
    lock = " FOR SHARE OF s" if write else ""
    row = db.one(
        "SELECT s.account_id, s.expires_at, s.csrf_digest, s.auth_rev = a.auth_rev AS current, a.enabled "
        "FROM auth_session s JOIN account a ON a.id = s.account_id "
        f"WHERE s.token_digest = %s{lock}",
        (digest,),
    )
    if row is None or row["account_id"] != tentative or not row["current"] or not row["enabled"]:
        raise Error("UNAUTHENTICATED")
    if row["expires_at"] <= now:
        raise Error("UNAUTHENTICATED")
    if write:
        try:
            csrf = token_digest(request.headers.get("X-CSRF-Token", ""))
        except ValueError:
            raise Error("CSRF") from None
        if not hmac.compare_digest(csrf, row["csrf_digest"]):
            raise Error("CSRF")
    return tentative


@dataclass
class Scope:
    places: set[str] = field(default_factory=set)
    items: set[str] = field(default_factory=set)
    uploads: set[str] = field(default_factory=set)
    attachments: set[str] = field(default_factory=set)
    resources: list[dict] = field(default_factory=list)

    def wire(self) -> dict:
        return {
            "placeIds": sorted(self.places),
            "itemIds": sorted(self.items),
            "uploadIds": sorted(self.uploads),
            "attachmentIds": sorted(self.attachments),
            "resources": sorted(self.resources, key=lambda r: (r["type"], r["id"])),
        }

    @classmethod
    def from_wire(cls, data: dict) -> "Scope":
        return cls(
            set(data["placeIds"]),
            set(data["itemIds"]),
            set(data["uploadIds"]),
            set(data["attachmentIds"]),
            data["resources"],
        )


class Access:
    def __init__(self, actor: str):
        self.actor = actor
        self.places = {p["id"]: p for p in db.rows("SELECT * FROM place")}
        self.grants = {
            (row["name"], row["place_id"]): row["mode"]
            for row in db.rows("SELECT name, place_id, mode FROM capability WHERE account_id = %s", (actor,))
        }

    def ancestors(self, place: str) -> list[str]:
        ancestors = []
        current: str | None = place
        while current is not None:
            if current in ancestors:
                raise Error("PLACE_INELIGIBLE")
            if current not in self.places:
                raise Error("NOT_FOUND")
            ancestors.append(current)
            current = self.places[current]["parent_id"]
        return ancestors

    def mode(self, capability: str, place: str | None = None) -> str:
        if place is not None:
            for ancestor in self.ancestors(place):
                match = self.grants.get((capability, ancestor))
                if match is not None:
                    return match
        return self.grants.get((capability, None), "deny")

    def require(self, capability: str, places: set[str] | None = None) -> None:
        endpoints = sorted(places) if places else [None]
        modes = {self.mode(capability, place) for place in endpoints}
        if "deny" in modes or ("approval" in modes and capability not in {"adjust", "dispose"}):
            raise Error("FORBIDDEN")
        if "approval" in modes:
            raise Error("APPROVAL_REQUIRED")

    def visible_places(self, places: set[str]) -> None:
        for place in sorted(places):
            if self.mode("read", place) != "direct":
                raise Error("NOT_FOUND")

    def unit_visible(self, unit: str) -> bool:
        place = db.value(
            """
            SELECT coalesce(cr.origin_id, h.place_id, x.source_place_id) FROM serial_presence s
            LEFT JOIN holding h ON h.id = s.holding_id
            LEFT JOIN loan_allocation x ON x.id = s.loan_allocation_id
            LEFT JOIN event inverse ON inverse.id = s.to_event_id AND inverse.kind = 'reverse'
            LEFT JOIN custody_recovery cr ON cr.event_id = inverse.original_id
                AND cr.event_id = s.from_event_id AND cr.tracked_unit_id = s.tracked_unit_id
            WHERE s.tracked_unit_id = %s AND (s.to_event_id IS NULL OR s.holding_id IS NOT NULL)
            ORDER BY (s.to_event_id IS NULL) DESC, lower(s.ord_span) DESC LIMIT 1
            """,
            (unit,),
        )
        mode = self.mode("catalog_read") if place is None else self.mode("read", place)
        return mode == "direct"

    def visible_unit(self, unit: str) -> None:
        if not db.value("SELECT id FROM tracked_unit WHERE id = %s", (unit,)) or not self.unit_visible(unit):
            raise Error("NOT_FOUND")

    def catalog_visible(self, item: str) -> bool:
        if self.mode("catalog_read") == "direct":
            return True
        candidates = self.scoped_leaves(None)
        return bool(
            db.value(
                "SELECT EXISTS (SELECT 1 FROM holding WHERE item_id = %s AND place_id = ANY(%s::uuid[]))",
                (item, candidates),
            )
        )

    def check_scope(self, scope: Scope) -> None:
        self.visible_places(scope.places)
        known_items = db.value("SELECT count(*) FROM item WHERE id = ANY(%s::uuid[])", (sorted(scope.items),))
        if known_items != len(scope.items) or any(
            not self.catalog_visible(item) for item in sorted(scope.items)
        ):
            raise Error("NOT_FOUND")
        for attachment in sorted(scope.attachments):
            self.attachment(attachment)
        for upload in sorted(scope.uploads):
            owner = db.value("SELECT actor_id FROM staged_upload WHERE id = %s", (upload,))
            if owner != self.actor:
                raise Error("NOT_FOUND")
        for resource in scope.resources:
            if resource["ownerId"] != self.actor:
                raise Error("NOT_FOUND")

    def attachment(self, attachment: str) -> None:
        row = db.one(
            "SELECT event_id, item_id, place_id, detached FROM attachment WHERE id = %s", (attachment,)
        )
        if row is None or row["detached"]:
            raise Error("NOT_FOUND")
        if row["event_id"]:
            self.visible_places(event_places(row["event_id"]))
        elif row["item_id"] and row["place_id"]:
            self.visible_places({row["place_id"]})
            if not self.catalog_visible(row["item_id"]):
                raise Error("NOT_FOUND")
        else:
            raise Error("NOT_FOUND")

    def scoped_leaves(self, root: str | None) -> list[str]:
        if root is not None:
            self.visible_places({root})
        return sorted(
            place
            for place, row in self.places.items()
            if row["storable"]
            and (root is None or root in self.ancestors(place))
            and self.mode("read", place) == "direct"
        )

    def descendants(self, root: str) -> set[str]:
        self.ancestors(root)
        return {place for place in self.places if root in self.ancestors(place)}

    def lock_places(self, update: set[str], other: set[str] | None = None) -> None:
        targets = update | (other or set())
        depth = {
            ancestor: depth
            for place in targets
            for depth, ancestor in enumerate(reversed(self.ancestors(place)))
        }
        for place in sorted(depth, key=lambda p: (depth[p], p)):
            mode = "UPDATE" if place in update else "SHARE"
            locked = db.one(f"SELECT * FROM place WHERE id = %s FOR {mode}", (place,))
            if locked is None:
                raise Error("RETRYABLE")
            self.places[place] = locked

    def touched(self, places: set[str]) -> set[str]:
        return places | {self.places[place]["room_id"] for place in places if self.places[place]["room_id"]}

    def active(self, place: str) -> bool:
        return not any(self.places[p]["retired"] for p in self.ancestors(place))

    def require_live(self, places: set[str], *, allow_group_room: bool = False) -> None:
        for place in sorted(places):
            row = self.places[place]
            usable = row["storable"] or (allow_group_room and row["kind"] == "room")
            if not usable or not self.active(place) or row["room_id"] is None:
                raise Error("PLACE_INELIGIBLE")
            room = self.places[row["room_id"]]
            if room["phase"] != "live":
                raise Error("ROOM_PHASE")

    def increment(self, targets: set[str]) -> None:
        if any(self.places[p]["revision"] >= MAX_VERSION for p in targets):
            raise Error("INVALID_FIELD")
        db.run("UPDATE place SET revision = revision + 1 WHERE id = ANY(%s::uuid[])", (sorted(targets),))


def event_places(event: int | str) -> set[str]:
    return {r["place_id"] for r in db.rows("SELECT place_id FROM event_place WHERE event_id = %s", (event,))}


def version(expected: int, current: int, *, revision: bool = False) -> None:
    if expected != current:
        raise Error("STALE_VERSION")
    if current >= MAX_VERSION:
        raise Error("INVALID_FIELD", "/expectedRevision" if revision else "/expectedVersion")
