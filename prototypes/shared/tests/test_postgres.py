"""Disposable PostgreSQL 18.7 tests using canonical SQL and separate connections."""

import os
import unittest
from concurrent.futures import ThreadPoolExecutor

import psycopg
from psycopg.types.json import Jsonb

from p3a.commands import time_at
from p3a.db import Reader, connect
from p3a.oracle import Key, Violation, minor
from p3a.p3b_delivery import seed_unsupported_thumbnail
from p3a.p3b_workflows import posting_receipt_key
from p3a.runner import Case, CaseReport, GATE_CLASS, Gates
from p3a.schedules import database_deadlocks, interlock_places
from p3a.setup import Fixture, prepare, principal, prior_receipt, token_digest

SEED = os.environ.get("P3A_TEST_SEED_DSN")
READ = os.environ.get("P3A_TEST_READ_DSN")


@unittest.skipUnless(SEED and READ, "disposable PostgreSQL fixture DSNs not supplied")
class PostgresTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.seed = connect(SEED)
        cls.read = Reader(READ)
        cls.addClassCleanup(cls.seed.close)
        cls.addClassCleanup(cls.read.conn.close)
        prepare(cls.seed)

    def test_dedicated_role_and_read_only_transactions(self):
        before = self.read.state_hash()
        with self.read.snapshot():
            self.assertEqual(self.read.one("SHOW transaction_read_only")["transaction_read_only"], "on")
            with self.assertRaises(psycopg.errors.ReadOnlySqlTransaction):
                self.read.conn.execute("DELETE FROM kufang.capability")
        self.assertEqual(before, self.read.state_hash())
        with self.assertRaisesRegex(Violation, "SELECT-only"):
            Reader(SEED)

    def test_case_owned_viewer_stays_scoped_when_shared_viewer_has_global_read(self):
        with self.seed.transaction(force_rollback=True):
            self.seed.execute("INSERT INTO kufang.capability VALUES (%s,'read',NULL,'direct')",
                              (principal("a-viewer").id,))
            for suffix in ("first", "second"):
                f = Fixture(self.seed, f"sql-scoped-viewer-{suffix}")
                name = f.actor("viewer", "read")
                grants = self.seed.execute("""
                    SELECT name, place_id::text, mode FROM kufang.capability
                    WHERE account_id=%s ORDER BY name
                """, (principal(name).id,)).fetchall()
                self.assertEqual(grants, [("catalog_read", None, "direct"), ("read", f.temple_a, "direct")])
                session = self.seed.execute("""
                    SELECT csrf_digest FROM kufang.auth_session WHERE account_id=%s AND token_digest=%s
                """, (principal(name).id, token_digest("session", name))).fetchone()
                self.assertEqual(session, (token_digest("csrf", name),))

    def test_fold_matches_canonical_projection_and_detects_forgery(self):
        f = Fixture(self.seed, "sql-fold")
        item = f.item()
        prior_receipt(self.seed, f.a, item, 5, time_at(-1))
        event, _, rebuilt = self.read.core()
        self.assertEqual(rebuilt.stock[Key(f.a, item)], minor(5))
        self.assertEqual(len([e for e in event if e.stock and e.stock[0].key.item == item]), 1)
        self.seed.execute("UPDATE kufang.holding SET qty=6 WHERE item_id=%s", (item,))
        try:
            with self.assertRaisesRegex(Violation, "physical projection differs"):
                self.read.core()
        finally:
            self.seed.execute("UPDATE kufang.holding SET qty=5 WHERE item_id=%s", (item,))

    def test_rejected_cross_table_application_write_keeps_snapshot(self):
        before = self.read.state_hash()
        with self.assertRaises(psycopg.errors.InsufficientPrivilege):
            with self.seed.transaction():
                self.seed.execute("SET LOCAL ROLE kufang_app")
                self.seed.execute("DELETE FROM kufang.event")
        self.assertEqual(self.read.state_hash(), before)

    def test_queued_receipt_reconciliation_uses_event_across_namespaces(self):
        f = Fixture(self.seed, "sql-queued-receipts")
        item = f.item()
        event = str(prior_receipt(self.seed, f.a, item, 2, time_at(-1)))
        case = Case(CaseReport("queued-receipts", ()), None, self.read, self.seed, SEED)

        def store(command, key, status):
            self.seed.execute("""INSERT INTO kufang.request_receipt
                VALUES (%s,%s,%s,%s,%s,%s,%s)""",
                              (principal("admin").id, command, key, "0" * 64, Jsonb({}),
                               Jsonb({"data": {"eventId": event}}), status))

        with self.assertRaisesRegex(AssertionError, "exactly one internal posting receipt"):
            posting_receipt_key(case, event)
        key = f.id("internal-receipt", 0)
        store("synthetic private request", key, 201)
        self.assertEqual(posting_receipt_key(case, event), key)
        store("synthetic other namespace", f.id("internal-receipt", 1), 200)
        with self.assertRaisesRegex(AssertionError, "exactly one internal posting receipt"):
            posting_receipt_key(case, event)
        self.assertEqual(case.result.reconciliation_failures, 2)

    def test_unsupported_thumbnail_fixture_reinserts_with_canonical_guards(self):
        jobs = []
        for label in ("parked", "compatible"):
            job = self.seed.execute("""
                INSERT INTO kufang.outbox (topic,schema_version,effect_key,actor_id,payload,state,run_after)
                VALUES ('thumbnail',1,%s,%s,%s,'ready',%s) RETURNING id
            """, ("a" * 64 + ":" + label, principal("admin").id, Jsonb({"purpose": label}), time_at())).fetchone()[0]
            jobs.append(job)
        parked, _ = jobs
        with self.assertRaises(psycopg.errors.CheckViolation):
            self.seed.execute("UPDATE kufang.outbox SET schema_version=32767 WHERE id=%s", (parked,))
        with self.read.snapshot():
            original = self.read.rows("SELECT * FROM outbox WHERE id=ANY(%s) ORDER BY id", (jobs,))
        seed_unsupported_thumbnail(self.seed, parked)
        with self.read.snapshot():
            actual = self.read.rows("SELECT * FROM outbox WHERE id=ANY(%s) ORDER BY id", (jobs,))
        self.assertEqual(actual, [original[0] | {"schema_version": 32767}, original[1]])

    def test_controller_observes_actual_gate_and_waiting_writer(self):
        with connect(SEED) as a, connect(SEED) as b, ThreadPoolExecutor(max_workers=2) as workers:
            relation_lock = 82276320898510231
            a_pid = a.info.backend_pid
            gate_case = Case(CaseReport("gate-test", ()), None, self.read, self.seed, SEED)
            with Gates(SEED, gate_case) as gates:
                held = gates.hold("Before-Commit")

                def leader():
                    with a.transaction():
                        a.execute("SELECT pg_advisory_xact_lock(%s::bigint)", (relation_lock,))
                        a.execute("SELECT pg_advisory_xact_lock(%s,%s)", (GATE_CLASS, gates.number(held)))
                    return a_pid

                def follower():
                    with b.transaction():
                        b.execute("SELECT pg_advisory_xact_lock(%s::bigint)", (relation_lock,))
                    return b.info.backend_pid

                one = workers.submit(leader)
                self.assertEqual(gates.arrived(held), a_pid)
                two = workers.submit(follower)
                self.assertEqual(gates.blocked_by(a_pid), b.info.backend_pid)
                gates.release(held)
                self.assertNotEqual(one.result(timeout=5), two.result(timeout=5))

    def test_postgres_selects_the_writer_as_the_place_deadlock_victim(self):
        f = Fixture(self.seed, "sql-deadlock")
        row_lock = "SELECT id FROM kufang.place WHERE id=%s FOR UPDATE"
        gate_case = Case(CaseReport("sql-deadlock", ()), None, self.read, self.seed, SEED)
        with Gates(SEED, gate_case) as gates, connect(SEED) as holder, connect(SEED) as writer:
            before = database_deadlocks(gates.conn)

            def attempt():
                with writer.transaction():
                    writer.execute("SET LOCAL deadlock_timeout TO '1s'")
                    writer.execute("SET LOCAL ROLE kufang_app")
                    for place in sorted((f.a, f.b)):
                        writer.execute(row_lock, (place,)).fetchone()

            with holder.transaction():
                pending, _ = interlock_places(gates, holder, (f.a, f.b), lambda: gates.executor.submit(attempt))
                with self.assertRaises(psycopg.errors.DeadlockDetected) as error:
                    pending.result(timeout=5)
                self.assertEqual(error.exception.sqlstate, "40P01")
            attempt()
            final, = gates.wait_for(
                lambda: (count,) if (count := database_deadlocks(gates.conn)) > before else None,
                "PostgreSQL recorded the writer deadlock",
            )
            self.assertEqual(final, before + 1)

    def test_count_snapshot_replays_only_recorded_effects(self):
        from p3a.setup import principal

        f = Fixture(self.seed, "sql-count")
        item = f.item()
        count_id = f.id("count", 0)
        before = time_at(-30)
        at = time_at()
        prior_receipt(self.seed, f.b, item, 2, before)
        actor = principal("admin").id
        with self.seed.transaction():
            self.seed.execute("SET LOCAL search_path TO kufang,public")
            self.seed.execute("""
                INSERT INTO count_session (id,actor_id,observed_at,reviewed_at,review_snapshot,
                  explicit_backdate,review_digest)
                VALUES (%s,%s,%s,%s,pg_current_snapshot(),false,%s)
            """, (count_id, actor, at, at, "a" * 64))
            for place, baseline in ((f.a, 0), (f.b, 2)):
                self.seed.execute("INSERT INTO count_scope VALUES (%s,%s,0)", (count_id, place))
                self.seed.execute("""
                    INSERT INTO count_row (count_id,place_id,row_no,item_id,condition,baseline,observed)
                      VALUES (%s,%s,1,%s,'fit',%s,%s)
                """, (count_id, place, item, baseline, baseline))
            event = self.seed.execute("""
                INSERT INTO event (kind,effective_at,recorded_at,actor_id)
                    VALUES ('count',%s,%s,%s) RETURNING id
            """, (at, at, actor)).fetchone()[0]
            self.seed.execute("UPDATE count_session SET event_id=%s WHERE id=%s", (event, count_id))
            self.seed.execute("""
                INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
                    VALUES (%s,%s,'event',%s,'post',%s,'{}')
            """, (actor, at, str(event), event))
            for place in (f.a, f.b):
                self.seed.execute("INSERT INTO event_place VALUES (%s,%s,'[]')", (event, place))
                self.seed.execute("UPDATE place SET revision=revision+1 WHERE id=%s", (place,))
        prior_receipt(self.seed, f.a, item, 1, at)
        events, _, projection = self.read.core()
        self.assertEqual(projection.stock[Key(f.b, item)], minor(2))
        self.assertEqual(projection.stock[Key(f.a, item)], minor(1))
        self.assertEqual(next(e for e in events if e.id == event).stock, ())

    def test_serial_interval_bounds_from_exact_postgres_values(self):
        from p3a.oracle import ordinal
        from p3a.setup import principal
        from p3a.wire import instant

        f = Fixture(self.seed, "sql-serial")
        item = f.item(tracking="serial")
        unit = f.unit(item, 0)
        now = time_at()
        actor = principal("admin").id
        with self.seed.transaction():
            self.seed.execute("SET LOCAL search_path TO kufang,public")
            event = self.seed.execute("""
                INSERT INTO event (kind,effective_at,recorded_at,actor_id)
                  VALUES ('receipt',%s,%s,%s) RETURNING id
            """, (now, now, actor)).fetchone()[0]
            self.seed.execute("INSERT INTO event_place VALUES (%s,%s,'[]')", (event, f.a))
            self.seed.execute("INSERT INTO event_line VALUES (%s,1,%s,'ea',1,1,1,'receipt',false)",
                              (event, item))
            self.seed.execute("INSERT INTO allocation VALUES (%s,1,1,%s,NULL,NULL,%s,1)",
                              (event, item, unit))
            holding = self.seed.execute("""
                INSERT INTO holding (item_id,place_id,tracked_unit_id,condition,qty)
                  VALUES (%s,%s,%s,'fit',1) RETURNING id
            """, (item, f.a, unit)).fetchone()[0]
            self.seed.execute("""
                INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
                  VALUES (%s,1,1,%s,%s,1)
            """, (event, now, holding))
            self.seed.execute("""
                INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
                  VALUES (%s,%s,'event',%s,'post',%s,'{}')
            """, (actor, now, str(event), event))
            lower = ordinal(instant(now), event)
            self.seed.execute("""
                INSERT INTO serial_presence (tracked_unit_id,from_event_id,ord_span,holding_id)
                  VALUES (%s,%s,numrange(%s,NULL,'[)'),%s)
            """, (unit, event, lower, holding))
        _, _, projection = self.read.core()
        interval, = [i for i in projection.intervals if i.unit == unit]
        self.assertEqual((interval.lower, interval.upper, interval.position),
                         (lower, None, Key(f.a, item, unit=unit)))
        statement = "UPDATE kufang.serial_presence SET ord_span=numrange(%s,NULL,'[)') WHERE tracked_unit_id=%s"
        self.seed.execute(statement, (lower + 1, unit))
        try:
            with self.assertRaisesRegex(Violation, "serial intervals differ"):
                self.read.core()
        finally:
            self.seed.execute(statement, (lower, unit))
