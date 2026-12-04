"""Stack tests. Require disposable schema owner access and a hook-enabled HTTP server."""

import concurrent.futures
import hashlib
import http.client
import json
import os
import time
import unittest
import uuid
from typing import Any
from urllib.parse import urlencode

import psycopg

from p3a_django.access import b64
from p3a_django.wire import GLOBAL, SCOPED
from tests.test_wire import COUNT_GOLDEN, FIXED, golden_id

EARLIER = "2026-10-10T16:00:00.000000Z"
EARLIEST = "2026-10-08T16:00:00.000000Z"
MIDPOINT = "2026-10-09T16:00:00.000000Z"


def uid() -> str:
    return str(uuid.uuid4())


class InventoryHTTPTests(unittest.TestCase):
    db: psycopg.Connection
    actor: str
    temple: str
    a: str
    b: str
    item: str
    auth: dict[str, str]

    def setUp(self):
        if "KUFANG_TEST_OWNER_DSN" not in os.environ:
            self.skipTest("Run via scripts/stack.sh test with disposable PostgreSQL")
        self.db = psycopg.connect(os.environ["KUFANG_TEST_OWNER_DSN"], autocommit=True)
        self.addCleanup(self.db.close)
        self.db.execute("SET search_path TO kufang, public")
        self.db.execute("INSERT INTO unit VALUES ('s3-ea','Synthetic each',0) ON CONFLICT DO NOTHING")
        self.actor, self.auth = self.principal()
        self.temple = uid()
        self.db.execute(
            "INSERT INTO place (id,code,label,kind,storable) VALUES (%s,%s,'Synthetic temple','temple',false)",
            (self.temple, self.temple),
        )
        self.a, self.b = self.room(), self.room()
        self.item = self.seed_item()

    def scalar(self, sql: str, params=()):
        result = self.db.execute(sql, params).fetchone()
        if result is None:
            self.fail("Scalar query produced no row")
        return result[0]

    def principal(self, grants: tuple | None = None) -> tuple[str, dict[str, str]]:
        actor = uid()
        session, csrf = uuid.UUID(actor).bytes * 2, uuid.uuid4().bytes * 2
        self.db.execute(
            "INSERT INTO account (id,login,password_hash) VALUES (%s,%s,'fixture-no-login')", (actor, actor)
        )
        self.db.execute(
            "INSERT INTO auth_session VALUES (%s,%s,1,%s,'2026-11-30T00:00Z')",
            (hashlib.sha256(session).hexdigest(), actor, hashlib.sha256(csrf).hexdigest()),
        )
        with self.db.cursor() as cursor:
            allowed = grants if grants is not None else tuple((g, None, "direct") for g in (*SCOPED, *GLOBAL))
            cursor.executemany("INSERT INTO capability VALUES (%s,%s,%s,%s)", ((actor, *g) for g in allowed))
        return actor, {"Cookie": f"kufang_session={b64(session)}", "X-CSRF-Token": b64(csrf)}

    def room(self, identity: str | None = None, phase: str = "live") -> str:
        identity = identity or uid()
        self.db.execute(
            "INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at) "
            "VALUES (%s,%s,%s,%s,'Synthetic room','room',true,%s,%s)",
            (
                identity,
                self.temple,
                identity,
                identity,
                phase,
                "2026-09-01T00:00Z" if phase == "live" else None,
            ),
        )
        return identity

    def seed_item(self, identity: str | None = None, tracking: str = "none") -> str:
        identity = identity or uid()
        self.db.execute(
            "INSERT INTO item(id,name,base_unit,tracking) VALUES (%s,'Synthetic item','s3-ea',%s)",
            (identity, tracking),
        )
        self.db.execute("INSERT INTO item_code VALUES (%s,%s,true)", ("S3-" + identity.upper(), identity))
        return identity

    def request(
        self,
        path: str,
        body: dict | None = None,
        *,
        method: str | None = None,
        key: str | None = None,
        auth: dict | None = None,
        hook: dict | None = None,
    ) -> tuple[int, dict, dict]:
        headers = self.auth.copy() if auth is None else auth.copy()
        if hook:
            headers.update(hook)
        if body is not None:
            headers |= {"Idempotency-Key": key or uid(), "Content-Type": "application/json"}
        client = http.client.HTTPConnection("127.0.0.1", 8330, timeout=20)
        try:
            client.request(
                method or ("GET" if body is None else "POST"),
                "/api/v1" + path,
                body=json.dumps(body) if body is not None else None,
                headers=headers,
            )
            reply = client.getresponse()
            raw = reply.read()
            if not reply.getheader("Content-Type", "").startswith("application/json"):
                self.fail(f"HTTP {reply.status} without a JSON envelope at {path}")
            return reply.status, json.loads(raw), dict(reply.getheaders())
        finally:
            client.close()

    def allowed(self, status: int, path: str, body: dict | None = None, **options: Any) -> dict:
        actual, wire, _ = self.request(path, body, **options)
        self.assertEqual(actual, status, wire)
        return wire["data"]

    def denied(self, code: str, status: int, path: str, body: dict | None = None, field=None, **options: Any):
        before = self.effects()
        actual, wire, _ = self.request(path, body, **options)
        self.assertEqual((actual, wire), (status, {"error": {"code": code, "field": field}}))
        self.assertEqual(self.effects(), before)

    def effects(self) -> tuple:
        values: list = []
        for table, column in (
            ("event", "actor_id"),
            ("audit", "actor_id"),
            ("request_receipt", "actor_id"),
            ("count_session", "actor_id"),
        ):
            values.append(self.scalar(f"SELECT count(*) FROM {table} WHERE {column} = %s", (self.actor,)))
        values.append(self.scalar("SELECT sum(revision) FROM place WHERE parent_id = %s", (self.temple,)))
        return tuple(values)

    def line(self, qty="1", **details):
        lot, unit = details.pop("lotId", None), details.pop("unitId", None)
        return {
            "itemId": details.pop("itemId", self.item),
            "entryUnit": "s3-ea",
            "qty": qty,
            "allocations": [{"qty": qty, "lotId": lot, "unitId": unit}],
            **details,
        }

    def holding(self, place: str, **details) -> dict:
        return {"placeId": place, "itemId": self.item, "condition": "fit", **details}

    def receipt(self, place: str, qty="1", **details):
        return {"lines": [self.line(qty, to=place, **details)]}

    def issue(self, place: str, qty="1", purpose="distribution"):
        return {"purpose": purpose, "lines": [self.line(qty, **{"from": place}, condition="fit")]}

    def balance(self, place: str, **filters):
        return self.allowed(200, "/balances?" + urlencode({"itemId": self.item, "placeId": place} | filters))

    def test_d023_site_date_floor(self):
        floor = "0001-01-01T04:56:02.000000Z"
        below_floor = "0001-01-01T04:56:01.999999Z"
        key = uid()
        for at in (below_floor, "0001-01-01T00:00:00-04:56"):
            self.denied(
                "INVALID_TIME",
                422,
                "/receipts",
                self.receipt(self.a) | {"effectiveAt": at},
                field="/effectiveAt",
                key=key,
            )
        posted = self.allowed(201, "/receipts", self.receipt(self.a) | {"effectiveAt": floor}, key=key)
        self.assertEqual((posted["effectiveAt"], posted["businessDate"]), (floor, "0001-01-01"))
        self.assertEqual(self.balance(self.a, asOf=floor)["fit"], "1")
        self.denied("INVALID_TIME", 422, "/holdings?" + urlencode({"asOf": below_floor}), field="/asOf")
        count = {
            "id": uid(),
            "placeIds": [self.a],
            "observations": [{"key": self.holding(self.a), "qty": "1"}],
        }
        self.denied("INVALID_TIME", 422, "/counts", count | {"observedAt": below_floor}, field="/observedAt")
        review = self.allowed(201, "/counts", count | {"observedAt": floor})
        self.assertEqual((review["observedAt"], review["rows"][0]["baseline"]), (floor, "1"))

    def test_d021_count_preview_http_golden_and_two_place_boundary(self):
        a, b, item, count = map(golden_id, (1, 2, 3, 7))
        self.room(a)
        self.room(b)
        self.seed_item(item)

        def clean_golden():
            with self.db.transaction():
                self.db.execute("DELETE FROM request_receipt WHERE actor_id = %s", (self.actor,))
                for table in ("count_row", "count_scope"):
                    self.db.execute(f"DELETE FROM {table} WHERE count_id = %s", (count,))
                self.db.execute("DELETE FROM count_session WHERE id = %s", (count,))
                self.db.execute("DELETE FROM audit WHERE actor_id = %s", (self.actor,))
                for table in ("stock_delta", "allocation", "event_line", "event_place"):
                    self.db.execute(
                        f"DELETE FROM {table} WHERE event_id IN (SELECT id FROM event WHERE actor_id = %s)",
                        (self.actor,),
                    )
                self.db.execute("DELETE FROM event WHERE actor_id = %s", (self.actor,))
                for table in ("holding", "item_code"):
                    self.db.execute(f"DELETE FROM {table} WHERE item_id = %s", (item,))
                self.db.execute("DELETE FROM item WHERE id = %s", (item,))
                self.db.execute("DELETE FROM place WHERE id IN (%s,%s)", (a, b))

        self.addCleanup(clean_golden)
        # Migration fixtures include the prior ledger evidence and keep room revisions at zero.
        recorded = "2026-10-15T15:30:00.000000Z"
        with self.db.transaction():
            event = self.scalar(
                "INSERT INTO event (kind,effective_at,recorded_at,actor_id) VALUES ('receipt',%s,%s,%s) RETURNING id",
                (recorded, recorded, self.actor),
            )
            holding = self.scalar(
                "INSERT INTO holding (item_id,place_id,condition,qty) VALUES (%s,%s,'fit',2) RETURNING id",
                (item, b),
            )
            self.db.execute("INSERT INTO event_place VALUES (%s,%s,'[]')", (event, b))
            self.db.execute(
                "INSERT INTO event_line VALUES (%s,1,%s,'s3-ea',2,1,2,'receipt',false)", (event, item)
            )
            self.db.execute("INSERT INTO allocation VALUES (%s,1,1,%s,NULL,NULL,NULL,2)", (event, item))
            self.db.execute(
                "INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty) "
                "VALUES (%s,1,1,%s,%s,2)",
                (event, recorded, holding),
            )
            self.db.execute(
                "INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence) "
                "VALUES (%s,%s,'event',%s,'post',%s,'{}')",
                (self.actor, recorded, str(event), event),
            )
        result = self.allowed(
            201,
            "/counts",
            {
                "id": count,
                "placeIds": [b, a],
                "observedAt": "2026-10-15T12:00:00-04:00",
                "observations": [
                    {"key": self.holding(b, itemId=item), "qty": "2.00", "reason": "Found"},
                    {"key": self.holding(a, itemId=item), "qty": "-0.000"},
                ],
            },
        )
        self.assertEqual(result["reviewDigest"], COUNT_GOLDEN)
        self.assertEqual(result["observedAt"], FIXED)
        self.assertEqual([row["baseline"] for row in result["rows"]], ["0", "2"])
        confirmed = self.allowed(201, f"/counts/{count}/confirm", {"reviewDigest": COUNT_GOLDEN})
        self.assertEqual((confirmed["placeIds"], confirmed["lineCount"]), ([a, b], 0))
        self.assertEqual(
            self.scalar("SELECT count(*) FROM stock_delta WHERE event_id = %s", (confirmed["eventId"],)), 0
        )
        for place in (a, b):
            self.denied(
                "COUNT_BOUNDARY",
                409,
                "/receipts",
                self.receipt(place, itemId=item) | {"effectiveAt": EARLIER},
            )

    def test_d022_wire_nul_same_place_and_c0(self):
        transfer = {"lines": [self.line(**{"from": self.a}, to=self.a, condition="fit")]}
        self.denied("INVALID_FIELD", 422, "/transfers", transfer, "/lines/0/to")
        self.denied("INVALID_FIELD", 422, "/receipts", self.receipt(self.a) | {"note": "broken\x00"}, "/note")
        nested = self.receipt(self.a)
        nested["lines"][0]["entryUnit"] += "\x00"
        nested["note"] = "\x00"
        self.denied("INVALID_FIELD", 422, "/receipts", nested, "/lines/0/entryUnit")
        self.denied(
            "INVALID_FIELD", 422, "/receipts", self.receipt(self.a) | {"x\x00~/": "value"}, "/x\x00~0~1"
        )
        self.denied("INVALID_FIELD", 422, "/holdings?q=%00", field="/q")
        recorded = self.allowed(201, "/receipts", self.receipt(self.a) | {"note": "tab\t unit separator\x1f"})
        self.assertEqual(
            self.scalar("SELECT note FROM event WHERE id = %s", (recorded["eventId"],)),
            "tab\t unit separator\x1f",
        )
        result = self.allowed(201, "/damage", {"lines": [self.line(**{"from": self.a}, to=self.a)]})
        self.assertEqual(
            self.scalar("SELECT count(*) FROM stock_delta WHERE event_id = %s", (result["eventId"],)), 2
        )
        balance = self.balance(self.a)
        self.assertEqual((balance["fit"], balance["damaged"]), ("0", "1"))

    def test_idempotency_normalization_scope_and_rollback(self):
        key = uid()
        body = self.receipt(self.a)
        self.denied(
            "RETRYABLE", 503, "/receipts", body, key=key, hook={"X-P3A-Fault": "rollback-before-commit"}
        )
        first = self.allowed(
            201, "/receipts", body, key=key, hook={"X-P3A-Fault": "serialization-once-before-commit"}
        )
        before = self.effects()
        replayed, data, headers = self.request("/receipts", self.receipt(self.a, "1.000"), key=key)
        self.assertEqual((replayed, data, headers["Idempotency-Replayed"]), (201, {"data": first}, "true"))
        self.assertEqual(before, self.effects())
        self.denied("KEY_CONFLICT", 409, "/receipts", self.receipt(self.a, "2"), key=key)
        self.db.execute("INSERT INTO capability VALUES (%s,'read',%s,'deny')", (self.actor, self.a))
        self.denied("NOT_FOUND", 404, "/receipts", self.receipt(self.b), key=key)
        self.denied("NOT_FOUND", 404, f"/events/{first['eventId']}")
        self.assertEqual(self.balance(self.b)["onHand"], "0")

    def test_history_gross_withdrawal_and_net_zero_transfer(self):
        self.allowed(201, "/receipts", self.receipt(self.a, "5") | {"effectiveAt": EARLIEST})
        self.allowed(201, "/issues", self.issue(self.a, "4") | {"effectiveAt": EARLIER})
        self.allowed(201, "/receipts", self.receipt(self.a, "5"))
        self.denied("NEGATIVE_PREFIX", 409, "/issues", self.issue(self.a, "2") | {"effectiveAt": MIDPOINT})
        self.assertEqual(self.balance(self.a, asOf=MIDPOINT)["onHand"], "5")
        self.assertEqual(self.balance(self.a)["onHand"], "6")
        self.allowed(201, "/receipts", self.receipt(self.b, "1"))
        pair = {
            "lines": [
                self.line(**{"from": self.a}, to=self.b, condition="fit"),
                self.line(**{"from": self.b}, to=self.a, condition="fit"),
            ]
        }
        result = self.allowed(201, "/transfers", pair)
        self.assertEqual(
            self.scalar("SELECT count(*) FROM stock_delta WHERE event_id = %s", (result["eventId"],)), 4
        )
        self.assertEqual((self.balance(self.a)["onHand"], self.balance(self.b)["onHand"]), ("6", "1"))
        invalid = {
            "lines": [pair["lines"][0], self.line("6", **{"from": self.a}, to=self.b, condition="fit")]
        }
        self.denied("INSUFFICIENT_STOCK", 409, "/transfers", invalid, "/lines/1")

    def test_damage_arrival_dependency_and_undo(self):
        self.allowed(201, "/receipts", self.receipt(self.a, "3"))
        damage = self.allowed(201, "/damage", {"lines": [self.line("3", **{"from": self.a}, to=self.a)]})
        arrival = self.scalar(
            "SELECT id FROM stock_delta WHERE event_id = %s AND qty > 0", (damage["eventId"],)
        )
        wrong_arrival = self.scalar(
            "SELECT id FROM stock_delta WHERE event_id = %s AND qty < 0", (damage["eventId"],)
        )
        repair = self.line("2", **{"from": self.a}, to=self.a)
        for source, qty, status, code, field in (
            (arrival, "1", 422, "ALLOCATION_MISMATCH", "/lines/0/allocations/0/damageFrom"),
            (wrong_arrival, "2", 409, "DEPENDENCY", "/lines/0/allocations/0/damageFrom/0"),
            (9223372036854775807, "2", 404, "NOT_FOUND", None),
        ):
            repair["allocations"][0]["damageFrom"] = [{"deltaId": str(source), "qty": qty}]
            self.denied(code, status, "/repairs", {"lines": [repair]}, field)
        repair["allocations"][0]["damageFrom"] = [{"deltaId": str(arrival), "qty": "2"}]
        repaired = self.allowed(201, "/repairs", {"lines": [repair]})
        self.denied("DEPENDENCY", 409, "/repairs", {"lines": [repair]}, "/lines/0/allocations/0/damageFrom/0")
        undo = {"reason": "Synthetic reversal", "mode": "reverse"}
        self.denied("DEPENDENCY", 409, f"/events/{damage['eventId']}/corrections", undo)
        reverse = self.allowed(201, f"/events/{repaired['eventId']}/corrections", undo)
        self.assertEqual(
            self.scalar(
                "SELECT sum(u.qty) FROM damage_use u JOIN stock_delta d ON d.id = u.effect_id "
                "WHERE d.event_id = %s",
                (reverse["eventId"],),
            ),
            -2,
        )
        self.allowed(201, f"/events/{damage['eventId']}/corrections", undo)
        self.assertEqual(self.balance(self.a)["fit"], "3")

    def test_count_stale_and_blank(self):
        self.allowed(201, "/receipts", self.receipt(self.b, "2"))
        identity = uid()
        count = {
            "id": identity,
            "placeIds": [self.a, self.b],
            "observations": [{"key": self.holding(self.a), "qty": "0"}],
        }
        preview = self.allowed(201, "/counts", count)
        self.assertEqual(preview["rows"][-1 if self.a < self.b else 0]["observed"], None)
        self.allowed(201, "/receipts", self.receipt(self.b))
        self.denied(
            "STALE_VERSION", 409, f"/counts/{identity}/confirm", {"reviewDigest": preview["reviewDigest"]}
        )

    def test_d030_preview_scope_membership_is_checked_before_visibility(self):
        current = {"key": self.holding(self.a), "qty": "0"}
        key = uid()
        count = {"id": uid(), "placeIds": [self.a], "observations": [current]}
        for elsewhere in (self.b, uid()):
            other = {"key": self.holding(elsewhere), "qty": "0"}
            self.denied(
                "INVALID_FIELD",
                422,
                "/counts",
                count | {"observations": [current, other]},
                field="/observations/1/key/placeId",
                key=key,
            )
        self.allowed(201, "/counts", count, key=key)

    def test_opening_replay_and_eligibility(self):
        room = self.room(phase="commissioning")
        self.denied("ROOM_PHASE", 409, "/receipts", self.receipt(room))
        self.denied("ROOM_PHASE", 409, f"/rooms/{room}/go-live", {"expectedRevision": 0})
        key = uid()
        body = {"roomId": room, "expectedRevision": 0, "targets": [{"key": self.holding(room), "qty": "2"}]}
        opened = self.allowed(201, "/openings/replace", body, key=key)
        closed = self.allowed(200, f"/rooms/{room}/go-live", {"expectedRevision": opened["revision"]})
        result = self.request("/openings/replace", body, key=key)
        self.assertEqual(
            (result[0], result[1], result[2]["Idempotency-Replayed"]), (201, {"data": opened}, "true")
        )
        self.denied("STALE_VERSION", 409, "/openings/replace", body)
        self.denied("ROOM_PHASE", 409, "/openings/replace", body | {"expectedRevision": closed["revision"]})
        self.denied(
            "REFERENCE_IN_USE", 409, f"/places/{room}/retire", {"expectedRevision": opened["revision"] + 1}
        )

    def test_d027_count_preview_denies_serial_relocation(self):
        self.item = self.seed_item(tracking="serial")
        unit = uid()
        self.allowed(201, "/units/tracked", {"id": unit, "itemId": self.item, "assetTag": unit})
        self.allowed(201, "/receipts", self.receipt(self.b, unitId=unit))
        current: dict[str, Any] = {"key": self.holding(self.b, unitId=unit), "qty": "0"}
        other: dict[str, Any] = {"key": self.holding(self.a, unitId=unit), "qty": "1"}
        rows = sorted([current, other], key=lambda row: row["key"]["placeId"], reverse=True)
        count = {"id": uid(), "placeIds": [self.a, self.b], "observations": rows}
        request_key = uid()
        self.denied(
            "DEPENDENCY", 409, "/counts", count, field=f"/observations/{rows.index(other)}", key=request_key
        )
        review = self.allowed(201, "/counts", count | {"observations": [current]}, key=request_key)
        self.allowed(201, f"/counts/{review['id']}/confirm", {"reviewDigest": review["reviewDigest"]})
        self.assertEqual(self.balance(self.b)["fit"], "0")

    def test_d028_scan_catalog_and_custody(self):
        _, local = self.principal((("read", self.a, "direct"),))
        _, catalog = self.principal((("read", self.a, "direct"), ("catalog_read", None, "direct")))
        self.allowed(201, "/receipts", self.receipt(self.b))
        code = "S3-" + self.item.upper()
        item_match = {"type": "item", "id": self.item, "itemId": self.item}

        def scan_path(value):
            return "/scan?" + urlencode({"code": value})

        self.assertEqual(self.allowed(200, scan_path(code), auth=catalog), item_match)
        self.denied("NOT_FOUND", 404, scan_path(code), auth=local)
        serial, foreign, unused = self.seed_item(tracking="serial"), uid(), uid()
        for unit, manufacturer in ((foreign, code), (unused, None)):
            self.allowed(
                201,
                "/units/tracked",
                {"id": unit, "itemId": serial, "assetTag": unit, "manufacturerSerial": manufacturer},
            )
        self.allowed(201, "/receipts", self.receipt(self.b, itemId=serial, unitId=foreign))
        self.denied("NOT_FOUND", 404, scan_path(foreign), auth=catalog)
        self.assertEqual(self.allowed(200, scan_path(code), auth=catalog), item_match)
        self.denied("IDENTITY_CONFLICT", 409, scan_path(code))
        self.denied("NOT_FOUND", 404, scan_path(unused), auth=local)
        self.assertEqual(self.allowed(200, scan_path(unused), auth=catalog)["id"], unused)
        member, loan = uid(), uid()
        self.db.execute("INSERT INTO member (id,display_name) VALUES (%s,'Synthetic member')", (member,))
        self.allowed(
            201,
            "/loans",
            {
                "memberId": member,
                "lines": [
                    self.line(itemId=serial, unitId=foreign, loanAllocationIds=[loan], **{"from": self.b})
                ],
            },
        )
        self.denied("NOT_FOUND", 404, scan_path(foreign), auth=catalog)

    def test_d029_inactive_borrower_and_donor(self):
        member, donor, loan = uid(), uid(), uid()
        self.db.execute("INSERT INTO member (id,display_name) VALUES (%s,'Synthetic member')", (member,))
        self.db.execute("INSERT INTO donor (id,display_name) VALUES (%s,'Synthetic donor')", (donor,))
        receipt = self.receipt(self.a) | {"donorId": donor}
        self.allowed(201, "/receipts", receipt)
        checkout = {"memberId": member, "lines": [self.line(loanAllocationIds=[loan], **{"from": self.a})]}
        self.denied("NOT_FOUND", 404, "/loans", checkout | {"memberId": uid()})
        self.allowed(201, "/loans", checkout)
        self.db.execute("UPDATE member SET active=false WHERE id=%s", (member,))
        self.denied(
            "DEPENDENCY",
            409,
            "/loans",
            checkout | {"lines": [self.line(loanAllocationIds=[uid()], **{"from": self.a})]},
            field="/memberId",
        )
        settlement = {
            "loanAllocationId": loan,
            "memberId": member,
            "qty": "1",
            "outcome": "returned",
            "to": self.a,
        }
        self.denied("NOT_FOUND", 404, "/settlements", {"lines": [settlement | {"memberId": uid()}]})
        self.allowed(201, "/settlements", {"lines": [settlement]})
        self.assertEqual(self.balance(self.a)["fit"], "1")
        self.denied("NOT_FOUND", 404, "/receipts", receipt | {"donorId": uid()})
        self.db.execute("UPDATE donor SET active=false WHERE id=%s", (donor,))
        self.denied("DEPENDENCY", 409, "/receipts", receipt, field="/donorId")

    def test_tagged_loss_recovery_and_loss_history(self):
        self.item = self.seed_item(tracking="serial")
        unit = uid()
        self.allowed(201, "/units/tracked", {"id": unit, "itemId": self.item, "assetTag": unit})
        self.allowed(201, "/receipts", self.receipt(self.a, unitId=unit))
        member, loan_id = uid(), uid()
        self.db.execute("INSERT INTO member (id,display_name) VALUES (%s,'Synthetic member')", (member,))
        checkout = self.allowed(
            201,
            "/loans",
            {
                "memberId": member,
                "dueOn": "2026-11-01",
                "lines": [self.line(unitId=unit, loanAllocationIds=[loan_id], **{"from": self.a})],
            },
        )
        self.assertEqual(self.allowed(200, f"/loans/{checkout['eventId']}")["dueOn"], "2026-11-01")
        count = {
            "id": uid(),
            "placeIds": [self.b],
            "observations": [{"key": self.holding(self.b, unitId=unit), "qty": "1"}],
        }
        self.denied("DEPENDENCY", 409, "/counts", count, field="/observations/0")
        lost = self.allowed(
            201,
            "/settlements",
            {
                "lines": [
                    {
                        "loanAllocationId": loan_id,
                        "memberId": member,
                        "qty": "1",
                        "unitId": unit,
                        "outcome": "lost",
                    },
                ]
            },
        )
        self.denied("DEPENDENCY", 409, "/counts", count, field="/observations/0")
        body = {
            "unitId": unit,
            "sourceEventId": lost["eventId"],
            "loanAllocationId": loan_id,
            "fromState": "lost",
            "to": self.b,
            "condition": "damaged",
            "reason": "Synthetic finding",
        }
        self.denied("NOT_FOUND", 404, "/custody-recoveries", body | {"sourceEventId": "9223372036854775807"})
        self.denied("DEPENDENCY", 409, "/custody-recoveries", body | {"sourceEventId": checkout["eventId"]})
        recovery = self.allowed(201, "/custody-recoveries", body)
        self.assertEqual(recovery["originalId"], lost["eventId"])
        self.denied("DEPENDENCY", 409, "/custody-recoveries", body)
        self.assertEqual(self.balance(self.b)["damaged"], "1")
        self.assertEqual(
            self.allowed(200, "/losses?" + urlencode({"placeId": self.a}))["rows"][0]["kind"], "loan"
        )
        self.assertEqual(
            self.allowed(200, f"/loans/{checkout['eventId']}")["allocations"][0]["remaining"], "0"
        )

    def test_aliases_retirement_and_nearest_denials(self):
        identity = uid()
        code = "FIXTURE-" + identity.upper()
        item = {
            "code": code,
            "aliases": [code + "-OLD"],
            "name": "Synthetic | Needle_%",
            "description": "",
            "baseUnit": "s3-ea",
            "tracking": "none",
            "isSet": False,
            "conversions": [],
        }
        self.allowed(201, "/items", item | {"id": identity})
        updated = self.allowed(
            200,
            f"/items/{identity}",
            item
            | {
                "code": code + "-NEW",
                "aliases": [],
                "expectedVersion": 1,
                "retired": False,
            },
            method="PUT",
        )
        self.assertEqual(updated["aliases"], [code, code + "-OLD"])
        self.assertEqual(self.allowed(200, "/scan?code=" + code)["itemId"], identity)
        self.allowed(201, "/receipts", self.receipt(self.a, itemId=identity))
        self.denied(
            "REFERENCE_IN_USE",
            409,
            f"/items/{identity}",
            item
            | {
                "expectedVersion": 2,
                "retired": True,
            },
            method="PUT",
        )
        results = self.allowed(200, "/holdings?" + urlencode({"placeId": self.a, "q": "Needle_%"}))
        self.assertEqual([row["itemId"] for row in results["rows"]], [identity])

        _, restricted = self.principal(
            (
                ("read", self.temple, "direct"),
                ("read", self.b, "deny"),
                ("catalog_read", None, "direct"),
                ("transfer", None, "direct"),
            )
        )
        self.denied(
            "NOT_FOUND",
            404,
            "/transfers",
            {
                "lines": [
                    self.line(itemId=identity, **{"from": self.a}, to=self.b, condition="fit"),
                ]
            },
            auth=restricted,
        )
        self.assertEqual(
            self.allowed(200, "/holdings?" + urlencode({"placeId": self.temple}), auth=restricted)["rows"],
            results["rows"],
        )

    def test_lot_expiry_conversion_and_fefo(self):
        self.item = self.seed_item(tracking="lot")
        lots = [uid() for _ in range(3)]
        for identity, end in zip(lots, ("2026-10-14", "2026-11-01", None), strict=True):
            self.allowed(
                201,
                "/lots",
                {
                    "id": identity,
                    "itemId": self.item,
                    "code": identity,
                    "precision": "day" if end else "unknown",
                    "first": end,
                    "last": end,
                },
            )
            recorded = self.allowed(201, "/receipts", self.receipt(self.a, lotId=identity))
            self.assertEqual(recorded["expiredLotIds"], [identity] if identity == lots[0] else [])
        issue = {
            "purpose": "distribution",
            "lines": [
                self.line("2", lotId=lots[0], **{"from": self.a}, condition="fit"),
            ],
        }
        self.denied("EXPIRED_CONFIRMATION_REQUIRED", 409, "/issues", issue, "/lines/0/confirmExpired")
        fefo = self.allowed(200, "/fefo?" + urlencode({"placeId": self.a, "itemId": self.item}))
        self.assertEqual([row["lotId"] for row in fefo["rows"]], lots[1:])
        page_args = {"placeId": self.a, "itemId": self.item, "limit": "1"}
        page = self.allowed(200, "/holdings?" + urlencode(page_args))
        page2 = self.allowed(200, "/holdings?" + urlencode(page_args | {"cursor": page["nextCursor"]}))
        self.assertNotEqual(page["rows"][0]["holdingId"], page2["rows"][0]["holdingId"])

        self.db.execute("INSERT INTO unit VALUES ('s3-box','Synthetic box',0) ON CONFLICT DO NOTHING")
        self.db.execute("INSERT INTO conversion VALUES (%s,'s3-box',1.25)", (self.item,))
        fractional = self.line(lotId=lots[1], to=self.a)
        fractional["entryUnit"] = "s3-box"
        self.denied("UNREPRESENTABLE_QTY", 422, "/receipts", {"lines": [fractional]}, "/lines/0/qty")
        exact = self.line("4", lotId=lots[1], to=self.a)
        exact["entryUnit"], exact["allocations"][0]["qty"] = "s3-box", "5"
        self.allowed(201, "/receipts", {"lines": [exact]})
        self.assertEqual(self.balance(self.a)["fit"], "8")

    def test_multi_borrower_settlement_is_atomic(self):
        self.allowed(201, "/receipts", self.receipt(self.a, "2"))
        order = [(uid(), uid()) for _ in range(2)]
        for member, allocation in order:
            self.db.execute("INSERT INTO member (id,display_name) VALUES (%s,'Synthetic member')", (member,))
            self.allowed(
                201,
                "/loans",
                {
                    "memberId": member,
                    "lines": [
                        self.line(**{"from": self.a}, loanAllocationIds=[allocation]),
                    ],
                },
            )
        entries = [
            {
                "memberId": member,
                "loanAllocationId": allocation,
                "qty": "1",
                "outcome": "returned",
                "to": self.b,
            }
            for member, allocation in order
        ]
        wrong = entries[1] | {"memberId": order[0][0]}
        self.denied("DEPENDENCY", 409, "/settlements", {"lines": [entries[0], wrong]}, "/lines/1")
        self.denied(
            "LOAN_CHRONOLOGY", 409, "/settlements", {"lines": entries, "effectiveAt": EARLIER}, "/lines/0"
        )
        self.assertEqual(self.balance(self.a)["outstanding"], "2")
        result = self.allowed(201, "/settlements", {"lines": entries})
        self.assertEqual(result["loanAllocationIds"], [allocation for _, allocation in order])
        self.denied("LOAN_REMAINDER", 409, "/settlements", {"lines": entries}, "/lines/0")
        self.assertEqual((self.balance(self.a)["outstanding"], self.balance(self.b)["fit"]), ("0", "2"))

    def test_two_writers_wait_then_see_committed_stock(self):
        self.allowed(201, "/receipts", self.receipt(self.a))
        gate = 314159 + (uuid.UUID(self.actor).int % 5000000)
        namespace = 1345536257
        self.db.execute("SELECT pg_advisory_lock(%s,%s)", (namespace, gate))

        def wait_for(sql: str, args: tuple):
            limit = time.monotonic() + 5
            while time.monotonic() < limit:
                result = self.scalar(sql, args)
                if result:
                    return result
                time.sleep(0.025)
            self.fail("Expected PostgreSQL lock wait did not arrive")

        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            first = pool.submit(
                self.request, "/issues", self.issue(self.a), hook={"X-P3A-Gate-Before-Commit": str(gate)}
            )
            try:
                writer = wait_for(
                    "SELECT max(pid) FROM pg_locks WHERE locktype = 'advisory' AND classid = %s AND objid = %s AND NOT granted",
                    (namespace, gate),
                )
                second = pool.submit(self.request, "/issues", self.issue(self.a))
                blocker = wait_for(
                    "SELECT max(pid) FROM pg_stat_activity WHERE %s = ANY(pg_blocking_pids(pid))",
                    (writer,),
                )
                self.assertNotEqual(writer, blocker)
                self.assertEqual(self.balance(self.a)["onHand"], "1")
            finally:
                self.db.execute("SELECT pg_advisory_unlock(%s,%s)", (namespace, gate))
            self.assertEqual(first.result()[0], 201)
            status, wire, _ = second.result()
            self.assertEqual((status, wire["error"]["code"]), (409, "INSUFFICIENT_STOCK"))
        self.assertEqual(self.balance(self.a)["onHand"], "0")


if __name__ == "__main__":
    unittest.main()
