"""Stack tests. Require disposable schema owner access and a hook-enabled HTTP server."""

import concurrent.futures
import hashlib
import http.client
import json
import os
import time
import unittest
import uuid
from contextlib import nullcontext
from typing import Any
from unittest.mock import patch
from urllib.parse import urlencode

import psycopg
import rfc8785
from django.db import OperationalError
from django.test import RequestFactory

from p3a_django import http as api_module
from p3a_django.access import b64
from p3a_django.wire import GLOBAL, SCOPED
from tests.test_wire import COUNT_GOLDEN, FIXED, golden_id

EARLIER = "2026-10-10T16:00:00.000000Z"
EARLIEST = "2026-10-08T16:00:00.000000Z"
MIDPOINT = "2026-10-09T16:00:00.000000Z"


def uid() -> str:
    return str(uuid.uuid4())


class HttpRetryTests(unittest.TestCase):
    @patch.dict(os.environ, {"DJANGO_SETTINGS_MODULE": "p3a_django.settings"})
    def test_sqlstate_retry_classification(self):
        request = RequestFactory().post("/api/v1/receipts", {}, content_type="application/json")
        for driver_error, failures, attempts, status in (
            (psycopg.errors.DeadlockDetected(), 1, 2, 201),
            (psycopg.errors.SerializationFailure(), 3, 3, 503),
            (psycopg.errors.LockNotAvailable(), 1, 1, 503),
            (psycopg.errors.AdminShutdown(), 1, 1, 503),
            (psycopg.errors.IdleSessionTimeout(), 1, 1, 503),
            (psycopg.errors.ProtocolViolation(), 1, 1, 503),
            (psycopg.InterfaceError("connection closed"), 1, 1, 503),
            (psycopg.OperationalError("connection socket closed"), 1, 1, 503),
        ):
            with (
                self.subTest(sqlstate=driver_error.sqlstate),
                patch.object(api_module.transaction, "atomic", side_effect=nullcontext) as atomic,
                patch.object(api_module, "_write") as write,
            ):
                error = OperationalError()
                error.__cause__ = driver_error
                success = (201, {"data": {"eventId": "1"}}, False)
                write.side_effect = [error] * failures + [success]
                reply = api_module.api(request, "/receipts")
                self.assertEqual(reply.status_code, status)
                self.assertEqual(atomic.call_count, attempts)
                self.assertEqual([call.args[-1] for call in write.call_args_list], list(range(attempts)))
                expected = success[1] if status == 201 else {"error": {"code": "RETRYABLE", "field": None}}
                self.assertEqual(json.loads(reply.content), expected)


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

    def wait_for(self, sql: str, args: tuple):
        limit = time.monotonic() + 5
        while time.monotonic() < limit:
            result = self.scalar(sql, args)
            if result:
                return result
            time.sleep(0.025)
        self.fail("Expected PostgreSQL lock wait did not arrive")

    def gate_waiter(self, namespace: int, gate: int):
        return self.wait_for(
            "SELECT max(pid) FROM pg_locks WHERE locktype = 'advisory' AND classid = %s AND objid = %s AND NOT granted",
            (namespace, gate),
        )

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

    def room(self, identity: str | None = None, phase: str = "live", *, storable: bool = True) -> str:
        identity = identity or uid()
        self.db.execute(
            "INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at) "
            "VALUES (%s,%s,%s,%s,'Synthetic room','room',%s,%s,%s)",
            (
                identity,
                self.temple,
                identity,
                identity,
                storable,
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

    def test_current_stock_fefo_loans_and_losses_use_server_cutoff(self):
        self.item = self.seed_item(tracking="lot")
        lot, member, loan = uid(), uid(), uid()
        self.allowed(201, "/lots", {"id": lot, "itemId": self.item, "code": lot, "precision": "unknown"})
        self.db.execute("INSERT INTO member (id,display_name) VALUES (%s,'Synthetic member')", (member,))
        self.allowed(201, "/receipts", self.receipt(self.a, "3", lotId=lot))
        checkout = self.allowed(
            201,
            "/loans",
            {
                "memberId": member,
                "lines": [self.line(lotId=lot, loanAllocationIds=[loan], **{"from": self.a})],
            },
        )
        loan_path = f"/loans/{checkout['eventId']}"
        self.denied("NOT_FOUND", 404, loan_path, hook={"X-P3A-Clock": "2026-10-15T15:59:00.000000Z"})

        later = {"X-P3A-Clock": "2026-10-15T16:02:00.000000Z"}
        self.allowed(201, "/receipts", self.receipt(self.a, lotId=lot), hook=later)
        loss = self.allowed(
            201,
            "/settlements",
            {
                "lines": [
                    {
                        "loanAllocationId": loan,
                        "memberId": member,
                        "lotId": lot,
                        "qty": "1",
                        "outcome": "lost",
                    }
                ]
            },
            hook=later,
        )
        filters = {"placeId": self.a, "itemId": self.item}
        for route in ("/holdings", "/fefo"):
            path = route + "?" + urlencode(filters)
            self.assertEqual(self.allowed(200, path)["rows"][0]["qty"], "2")
            self.assertEqual(self.allowed(200, path, hook=later)["rows"][0]["qty"], "3")
        current = self.balance(self.a)
        self.assertEqual((current["fit"], current["outstanding"]), ("2", "1"))
        self.assertEqual(current, self.balance(self.a, asOf=FIXED))
        self.assertEqual(self.allowed(200, loan_path)["allocations"][0]["remaining"], "1")
        self.assertEqual(self.allowed(200, loan_path, hook=later)["allocations"][0]["remaining"], "0")
        loss_path = "/losses?" + urlencode({"placeId": self.a})
        self.assertEqual(self.allowed(200, loss_path)["rows"], [])
        self.assertEqual(
            [row["eventId"] for row in self.allowed(200, loss_path, hook=later)["rows"]], [loss["eventId"]]
        )

    def test_loan_only_inverse_needs_settle_and_correct_without_adjust(self):
        member, loan = uid(), uid()
        self.db.execute("INSERT INTO member (id,display_name) VALUES (%s,'Synthetic member')", (member,))
        self.allowed(201, "/receipts", self.receipt(self.a, "2"))
        checkout = self.allowed(
            201,
            "/loans",
            {"memberId": member, "lines": [self.line("2", loanAllocationIds=[loan], **{"from": self.a})]},
        )
        entry = {"loanAllocationId": loan, "memberId": member, "qty": "1"}
        lost = self.allowed(201, "/settlements", {"lines": [entry | {"outcome": "lost"}]})
        returned = self.allowed(
            201, "/settlements", {"lines": [entry | {"outcome": "returned", "to": self.a}]}
        )
        grants = (("catalog_read", None, "direct"), ("read", self.a, "direct"), ("correct", self.a, "direct"))
        _, correct_only = self.principal(grants)
        _, settler = self.principal(grants + (("settle", self.a, "direct"), ("adjust", self.a, "deny")))
        body = {"mode": "reverse", "reason": "Synthetic reversal"}
        loss_path = f"/events/{lost['eventId']}/corrections"
        self.denied("FORBIDDEN", 403, loss_path, body, auth=correct_only)
        self.denied("FORBIDDEN", 403, f"/events/{returned['eventId']}/corrections", body, auth=settler)
        reversal = self.allowed(201, loss_path, body, auth=settler)
        self.assertEqual(reversal["loanAllocationIds"], [loan])
        self.assertEqual(
            self.scalar("SELECT count(*) FROM stock_delta WHERE event_id = %s", (reversal["eventId"],)), 0
        )
        self.assertEqual(
            self.allowed(200, f"/loans/{checkout['eventId']}")["allocations"][0]["remaining"], "1"
        )
        self.assertEqual(self.balance(self.a)["fit"], "1")

    def test_all_corrections_of_a_count_check_policy_before_dependency(self):
        count = uid()
        key = self.holding(self.a)
        review = self.allowed(
            201, "/counts", {"id": count, "placeIds": [self.a], "observations": [{"key": key, "qty": "0"}]}
        )
        posted = self.allowed(201, f"/counts/{count}/confirm", {"reviewDigest": review["reviewDigest"]})
        self.assertEqual(posted["lineCount"], 0)
        path = f"/events/{posted['eventId']}/corrections"
        grants = (
            ("catalog_read", None, "direct"),
            ("read", self.a, "direct"),
            ("correct", self.a, "direct"),
            ("count", self.a, "direct"),
        )
        for mode in ("reverse", "adjust", "provenance"):
            body: dict = {"mode": mode, "reason": "Synthetic count correction"}
            if mode == "adjust":
                body["adjustments"] = [{"key": key, "delta": "1"}]
            for denied, status, error in (
                ("read", 404, "NOT_FOUND"),
                ("correct", 403, "FORBIDDEN"),
                ("count", 403, "FORBIDDEN"),
                ("adjust", 409, "DEPENDENCY"),
            ):
                _, auth = self.principal(tuple(grant for grant in grants if grant[0] != denied))
                self.denied(error, status, path, body, auth=auth)
            self.denied("INVALID_TIME", 422, path, body | {"effectiveAt": "2026-10-15T16:06:00.000000Z"})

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

    def test_deadlock_retry_and_serialization_exhaustion(self):
        key = uid()
        body = self.receipt(self.a, "2")
        self.denied(
            "RETRYABLE",
            503,
            "/receipts",
            body,
            key=key,
            hook={"X-P3A-Fault": "serialization-always-before-commit"},
        )
        self.assertEqual(self.balance(self.a)["onHand"], "0")
        events, audits, receipts, counts, revisions = self.effects()
        posted = self.allowed(
            201, "/receipts", body, key=key, hook={"X-P3A-Fault": "deadlock-once-before-commit"}
        )
        self.assertEqual(self.effects(), (events + 1, audits + 1, receipts + 1, counts, revisions + 1))
        self.assertEqual(self.balance(self.a)["onHand"], "2")
        status, replay, headers = self.request("/receipts", body, key=key)
        self.assertEqual((status, replay, headers["Idempotency-Replayed"]), (201, {"data": posted}, "true"))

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
        outside = {"key": self.holding(self.b), "qty": "0"}
        self.denied(
            "INVALID_FIELD",
            422,
            "/counts",
            count | {"placeIds": [self.a, {"bad": "member"}], "observations": [current, outside]},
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

    def test_opening_target_and_prior_row_digests(self):
        room = self.room(phase="commissioning")
        items = sorted([self.item, self.seed_item(), self.seed_item()])
        targets: list[dict] = [
            {"key": self.holding(room, itemId=item), "qty": qty}
            for item, qty in zip(items, ("2.00", "-0.0", "1.0"), strict=True)
        ]
        expected = [
            {"key": target["key"] | {"lotId": None, "unitId": None}, "qty": qty}
            for target, qty in ((targets[0], "2"), (targets[2], "1"))
        ]
        opening = {"roomId": room, "expectedRevision": 0, "targets": targets[::-1]}
        nonempty = self.allowed(201, "/openings/replace", opening)
        cleared = self.allowed(
            201, "/openings/replace", opening | {"expectedRevision": nonempty["revision"], "targets": []}
        )
        for event, column in ((nonempty, "target_rows"), (cleared, "before_rows")):
            stored = self.scalar(
                f"SELECT {column} FROM opening_revision WHERE event_id = %s", (event["eventId"],)
            )
            self.assertEqual(stored, expected)
            self.assertEqual(
                hashlib.sha256(rfc8785.dumps(stored)).digest(),
                hashlib.sha256(rfc8785.dumps(expected)).digest(),
            )

    def test_empty_group_room_correction_retains_room_scope(self):
        room = self.room(phase="commissioning", storable=False)
        opened = self.allowed(
            201, "/openings/replace", {"roomId": room, "expectedRevision": 0, "targets": []}
        )
        self.allowed(200, f"/rooms/{room}/go-live", {"expectedRevision": opened["revision"]})
        event = f"/events/{opened['eventId']}"
        correction = event + "/corrections"
        body = {"reason": "Synthetic provenance", "mode": "provenance"}
        _, hidden = self.principal(
            (("read", None, "direct"), ("read", room, "deny"), ("correct", None, "direct"))
        )
        _, denied = self.principal(
            (("read", room, "direct"), ("correct", None, "direct"), ("correct", room, "deny"))
        )
        _, scoped = self.principal((("read", room, "direct"), ("correct", room, "direct")))
        self.denied("NOT_FOUND", 404, event, auth=hidden)
        self.denied("NOT_FOUND", 404, correction, body, auth=hidden)
        self.denied("FORBIDDEN", 403, correction, body, auth=denied)
        posted = self.allowed(201, correction, body, auth=scoped)
        self.assertEqual((posted["placeIds"], posted["originalId"]), ([room], opened["eventId"]))
        self.assertEqual(
            self.scalar("SELECT count(*) FROM stock_delta WHERE event_id = %s", (posted["eventId"],)), 0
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
        damaged = {"key": self.holding(self.b, unitId=unit, condition="damaged"), "qty": "1"}
        self.denied("DEPENDENCY", 409, "/counts", count | {"observations": [damaged]}, "/observations/0")
        review = self.allowed(201, "/counts", count | {"observations": [current]}, key=request_key)
        self.allowed(201, f"/counts/{review['id']}/confirm", {"reviewDigest": review["reviewDigest"]})
        self.assertEqual(self.balance(self.b)["fit"], "0")

    def test_d027_count_confirm_checks_custody_after_unchanged_scope_revision(self):
        self.item = self.seed_item(tracking="serial")
        unit = uid()
        self.allowed(201, "/units/tracked", {"id": unit, "itemId": self.item, "assetTag": unit})
        review = self.allowed(
            201,
            "/counts",
            {
                "id": uid(),
                "placeIds": [self.a],
                "observations": [{"key": self.holding(self.a, unitId=unit), "qty": "1"}],
            },
        )
        self.allowed(201, "/receipts", self.receipt(self.b, unitId=unit))
        path = f"/counts/{review['id']}/confirm"
        self.denied("DEPENDENCY", 409, path, {"reviewDigest": review["reviewDigest"]})
        self.assertIsNone(self.scalar("SELECT event_id FROM count_session WHERE id = %s", (review["id"],)))
        self.assertEqual((self.balance(self.a)["onHand"], self.balance(self.b)["onHand"]), ("0", "1"))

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

    def test_physical_loss_recovery_and_terminal_scan(self):
        self.item = self.seed_item(tracking="serial")
        unit, other_item, other_place = uid(), self.seed_item(), self.room()
        self.allowed(201, "/units/tracked", {"id": unit, "itemId": self.item, "assetTag": unit})
        self.allowed(201, "/receipts", self.receipt(self.a, unitId=unit))
        self.allowed(201, "/receipts", self.receipt(other_place, itemId=other_item))
        lost = self.allowed(
            201,
            "/issues",
            {
                "purpose": "loss",
                "lines": [
                    self.line(unitId=unit, **{"from": self.a}, condition="fit"),
                    self.line(itemId=other_item, **{"from": other_place}, condition="fit"),
                ],
            },
        )
        _, origin = self.principal((("read", self.a, "direct"),))
        _, hidden = self.principal(
            (
                ("read", self.b, "direct"),
                ("recover_custody", None, "direct"),
                ("catalog_read", None, "direct"),
            )
        )
        scan_path = "/scan?" + urlencode({"code": unit})
        self.assertEqual(
            self.allowed(200, scan_path, auth=origin), {"type": "unit", "id": unit, "itemId": self.item}
        )
        self.denied("NOT_FOUND", 404, scan_path, auth=hidden)
        body = {
            "unitId": unit,
            "sourceEventId": lost["eventId"],
            "fromState": "lost",
            "to": self.b,
            "condition": "fit",
            "reason": "Synthetic finding",
        }
        key = uid()
        self.denied("NOT_FOUND", 404, "/custody-recoveries", body, auth=hidden)
        recovered = self.allowed(201, "/custody-recoveries", body, key=key)
        event = recovered["eventId"]
        self.assertEqual(
            (recovered["originalId"], recovered["placeIds"], recovered["loanAllocationIds"]),
            (lost["eventId"], sorted([self.a, self.b]), []),
        )
        self.assertEqual(
            self.scalar(
                "SELECT origin_id::text FROM custody_recovery WHERE event_id = %s AND loan_allocation_id IS NULL",
                (event,),
            ),
            self.a,
        )
        self.assertEqual(self.scalar("SELECT count(*) FROM loan_delta WHERE event_id = %s", (event,)), 0)
        self.assertEqual(self.balance(self.b)["fit"], "1")
        self.assertEqual(
            self.allowed(200, "/losses?" + urlencode({"placeId": self.a}))["rows"][0]["kind"], "physical"
        )
        self.assertEqual(
            self.scalar(
                "SELECT targets->'placeIds' FROM request_receipt WHERE actor_id = %s AND request_key = %s",
                (self.actor, key),
            ),
            sorted([self.a, self.b, other_place]),
        )
        self.db.execute("INSERT INTO capability VALUES (%s,'read',%s,'deny')", (self.actor, other_place))
        changed = body | {"sourceEventId": event}
        self.denied("NOT_FOUND", 404, "/custody-recoveries", changed, key=key)
        self.db.execute(
            "UPDATE request_receipt SET targets = jsonb_set(targets, '{placeIds}', (targets->'placeIds') - %s::text) "
            "WHERE actor_id = %s AND request_key = %s",
            (other_place, self.actor, key),
        )
        self.denied("NOT_FOUND", 404, "/custody-recoveries", changed, key=key)

    def test_rediscovery_uses_physical_loss_origin_after_reversal(self):
        self.item = self.seed_item(tracking="serial")
        unit, c = uid(), self.room()
        self.allowed(201, "/units/tracked", {"id": unit, "itemId": self.item, "assetTag": unit})
        self.allowed(201, "/receipts", self.receipt(self.a, unitId=unit))
        lost = self.allowed(
            201,
            "/issues",
            {"purpose": "loss", "lines": [self.line(unitId=unit, condition="fit", **{"from": self.a})]},
        )
        recovery = {
            "unitId": unit,
            "sourceEventId": lost["eventId"],
            "fromState": "lost",
            "to": self.b,
            "condition": "fit",
            "reason": "Synthetic finding",
        }
        found = self.allowed(201, "/custody-recoveries", recovery)
        reverse = self.allowed(
            201,
            f"/events/{found['eventId']}/corrections",
            {"mode": "reverse", "reason": "Synthetic reversal"},
        )
        _, origin_reader = self.principal((("read", self.a, "direct"),))
        self.assertEqual(
            self.allowed(200, "/scan?" + urlencode({"code": unit}), auth=origin_reader)["id"], unit
        )

        # Use real count closures on both prior places and hold the old destination's row lock.
        for place, clock in ((self.a, "16:01"), (self.b, "16:03")):
            count_id = uid()
            hook = {"X-P3A-Clock": f"2026-10-15T{clock}:00.000000Z"}
            count = self.allowed(
                201,
                "/counts",
                {
                    "id": count_id,
                    "placeIds": [place],
                    "observations": [{"key": self.holding(place, unitId=unit), "qty": "0"}],
                },
                hook=hook,
            )
            self.allowed(
                201, f"/counts/{count_id}/confirm", {"reviewDigest": count["reviewDigest"]}, hook=hook
            )
        recovery |= {"sourceEventId": reverse["eventId"], "to": c}
        request_key = uid()
        self.denied("COUNT_BOUNDARY", 409, "/custody-recoveries", recovery, key=request_key)
        self.db.execute(
            "INSERT INTO capability VALUES (%s,'recover_custody',%s,'deny')", (self.actor, self.b)
        )
        self.db.execute("UPDATE item SET retired = true WHERE id = %s", (self.item,))
        with self.db.transaction():
            self.db.execute("SELECT id FROM place WHERE id = %s FOR UPDATE", (self.b,))
            result = self.allowed(
                201,
                "/custody-recoveries",
                recovery,
                key=request_key,
                hook={"X-P3A-Clock": "2026-10-15T16:02:00.000000Z"},
            )
        self.assertEqual(result["placeIds"], sorted([self.a, c]))
        self.assertEqual(
            self.scalar(
                "SELECT array_agg(place_id::text ORDER BY place_id) FROM event_place WHERE event_id = %s",
                (result["eventId"],),
            ),
            sorted([self.a, c]),
        )
        bad_entry = self.receipt(c, unitId=unit, entryUnit="UNKNOWN")
        self.denied("UNREPRESENTABLE_QTY", 422, "/receipts", bad_entry, "/lines/0/entryUnit")
        self.denied("DEPENDENCY", 409, "/receipts", self.receipt(c, unitId=unit), "/lines/0/itemId")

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
        expired_arrival = self.scalar(
            "SELECT d.id FROM stock_delta d JOIN holding h ON h.id = d.holding_id WHERE h.lot_id = %s",
            (lots[0],),
        )
        issue["lines"][0]["allocations"][0]["damageFrom"] = [{"deltaId": str(expired_arrival), "qty": "2"}]
        self.denied("ALLOCATION_MISMATCH", 422, "/issues", issue, "/lines/0/allocations/0/damageFrom")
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

    def test_entry_unit_scale_applies_even_when_base_quantity_is_exact(self):
        self.db.execute("INSERT INTO unit VALUES ('s3-box','Synthetic box',0) ON CONFLICT DO NOTHING")
        self.db.execute("INSERT INTO conversion VALUES (%s,'s3-box',2)", (self.item,))
        line = self.line("3", to=self.a) | {"entryUnit": "s3-box", "qty": "1.5"}
        key = uid()
        self.denied("UNREPRESENTABLE_QTY", 422, "/receipts", {"lines": [line]}, "/lines/0/qty", key=key)
        self.assertEqual(self.balance(self.a)["onHand"], "0")
        line["qty"], line["allocations"][0]["qty"] = "2.000", "4"
        posted = self.allowed(201, "/receipts", {"lines": [line]}, key=key)
        self.assertEqual(
            self.scalar("SELECT entered_qty FROM event_line WHERE event_id = %s", (posted["eventId"],)), 2
        )
        self.assertEqual(self.balance(self.a)["fit"], "4")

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
        self.denied("LOAN_REMAINDER", 409, "/settlements", {"lines": [entries[0], entries[0]]}, "/lines/1")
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

        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            first = pool.submit(
                self.request, "/issues", self.issue(self.a), hook={"X-P3A-Gate-Before-Commit": str(gate)}
            )
            try:
                writer = self.gate_waiter(namespace, gate)
                second = pool.submit(self.request, "/issues", self.issue(self.a))
                blocker = self.wait_for(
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

    def test_terminated_backend_and_database_deadlock_exhaustion(self):
        gate, namespace = 341038, 1345536257
        receipt, key = self.receipt(self.a), uid()
        headers = {"X-P3A-Gate-Before-Commit": str(gate)}
        before = self.effects()
        self.db.execute("SET deadlock_timeout = '4s'; SET statement_timeout = '6s'")
        self.db.execute("SELECT pg_advisory_lock(%s, %s)", (namespace, gate))
        with concurrent.futures.ThreadPoolExecutor(max_workers=1) as writers:
            try:
                killed = writers.submit(self.request, "/receipts", receipt, key=key, hook=headers)
                pid = self.gate_waiter(namespace, gate)
                self.assertTrue(self.scalar("SELECT pg_terminate_backend(%s, 3000)", (pid,)))
                retryable = (503, {"error": {"code": "RETRYABLE", "field": None}})
                self.assertEqual(killed.result()[:2], retryable)
                self.assertEqual(self.effects(), before)
                sequence = self.scalar("SELECT last_value FROM event_id_seq")
                writer = writers.submit(self.request, "/receipts", receipt, key=key, hook=headers)
                for attempt in range(1, 4):
                    self.wait_for(
                        "SELECT max(pid) FROM pg_locks WHERE locktype = 'advisory' AND classid = %s "
                        "AND objid = %s AND NOT granted AND (SELECT last_value FROM event_id_seq) >= %s",
                        (namespace, gate, sequence + attempt),
                    )
                    # The writer holds this row while waiting for our advisory lock.
                    self.db.execute("SELECT id FROM place WHERE id = %s FOR UPDATE", (self.a,))
                self.assertEqual(writer.result()[:2], retryable)
                self.assertEqual(self.scalar("SELECT last_value FROM event_id_seq"), sequence + 3)
                self.assertEqual(self.effects(), before)
            finally:
                self.db.execute("SELECT pg_advisory_unlock(%s, %s)", (namespace, gate))
        posted = self.allowed(201, "/receipts", receipt, key=key)
        self.assertEqual(self.allowed(201, "/receipts", receipt, key=key), posted)
        self.assertEqual(self.balance(self.a)["fit"], "1")

    def test_holdings_read_gate_preserves_the_authenticated_snapshot(self):
        self.allowed(201, "/receipts", self.receipt(self.a, "5"))
        path = "/holdings?" + urlencode({"itemId": self.item, "placeId": self.temple})
        prior = self.allowed(200, path)
        gate = 611213 + (uuid.UUID(self.actor).int % 5000000)
        namespace = 1345536257
        self.db.execute("SELECT pg_advisory_lock(%s,%s)", (namespace, gate))
        with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
            reader = pool.submit(self.request, path, hook={"X-P3A-Gate-Read-Snapshot": str(gate)})
            try:
                self.gate_waiter(namespace, gate)
                self.allowed(
                    201,
                    "/transfers",
                    {"lines": [self.line("2", **{"from": self.a}, to=self.b, condition="fit")]},
                )
                self.assertFalse(reader.done())
            finally:
                self.db.execute("SELECT pg_advisory_unlock(%s,%s)", (namespace, gate))
            self.assertEqual(reader.result()[:2], (200, {"data": prior}))
        after = self.allowed(200, path)
        self.assertEqual({row["placeId"]: row["qty"] for row in after["rows"]}, {self.a: "3", self.b: "2"})


if __name__ == "__main__":
    unittest.main()
