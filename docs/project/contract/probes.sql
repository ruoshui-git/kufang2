-- psql -X -v ON_ERROR_STOP=1 -f probes.sql, as the schema loader in a disposable DB.
-- Exercises local constraints and explicit SQL privileges. HTTP, concurrent
-- authorization, custody transitions and independent replay are P3 gate tests.
\set ON_ERROR_STOP on
BEGIN;
SET LOCAL search_path TO kufang, public;
SET LOCAL timezone TO 'UTC';
\o /dev/null

CREATE TEMP TABLE probe_result (
  name text PRIMARY KEY,
  kind text NOT NULL,
  passed boolean NOT NULL,
  detail text
);
GRANT INSERT ON probe_result TO kufang_app, kufang_worker;

CREATE FUNCTION pg_temp.try_sql(label text, statement text, denied_with text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql AS $probe$
DECLARE
  actual text;
BEGIN
  BEGIN
    EXECUTE statement;
  EXCEPTION WHEN OTHERS THEN
    GET STACKED DIAGNOSTICS actual = RETURNED_SQLSTATE;
  END;
  INSERT INTO pg_temp.probe_result VALUES (
    label, CASE WHEN denied_with IS NULL THEN 'allowed' ELSE 'denied' END,
    actual IS NOT DISTINCT FROM denied_with,
    format('expected %s, got %s', coalesce(denied_with, 'success'), coalesce(actual, 'success'))
  );
END
$probe$;

CREATE FUNCTION pg_temp.expect_true(label text, condition boolean)
RETURNS void LANGUAGE sql AS $probe$
  INSERT INTO pg_temp.probe_result VALUES (label, 'assertion', condition IS TRUE, NULL);
$probe$;

-- Reserve low event IDs for fixture rows, independently of prior probe runs.
ALTER TABLE event ALTER COLUMN id RESTART WITH 1000;

-- Synthetic identities only.
INSERT INTO account (id, login, password_hash) VALUES
  ('10000000-0000-4000-8000-000000000001', 'invented-operator', 'fixture-no-login'),
  ('10000000-0000-4000-8000-000000000002', 'invented-reviewer', 'fixture-no-login');
INSERT INTO unit VALUES ('ea', 'Each', 0), ('lb', 'Pound', 2);
INSERT INTO place (id, parent_id, room_id, code, label, kind, storable, phase, live_at) VALUES
  ('20000000-0000-4000-8000-000000000001', NULL, NULL, 'T', 'Synthetic temple', 'temple', false, NULL, NULL),
  ('20000000-0000-4000-8000-000000000002', '20000000-0000-4000-8000-000000000001',
   '20000000-0000-4000-8000-000000000002', 'A', 'Synthetic room A', 'room', true, 'live', '2026-09-01Z'),
  ('20000000-0000-4000-8000-000000000003', '20000000-0000-4000-8000-000000000001',
   '20000000-0000-4000-8000-000000000003', 'B', 'Synthetic room B', 'room', true, 'live', '2026-09-01Z'),
  ('20000000-0000-4000-8000-000000000004', '20000000-0000-4000-8000-000000000001',
   '20000000-0000-4000-8000-000000000004', 'C', 'Synthetic room C', 'room', true, 'commissioning', NULL);
INSERT INTO item (id, name, base_unit, tracking) VALUES
  ('30000000-0000-4000-8000-000000000001', 'Synthetic lot goods', 'lb', 'lot'),
  ('30000000-0000-4000-8000-000000000002', 'Synthetic tagged set', 'ea', 'serial');
INSERT INTO lot VALUES ('40000000-0000-4000-8000-000000000001',
  '30000000-0000-4000-8000-000000000001', 'LOT-1');
INSERT INTO tracked_unit (id, item_id, asset_tag) VALUES (
  '50000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000002', 'SET-1');
INSERT INTO member (id, display_name) VALUES ('60000000-0000-4000-8000-000000000001', 'Synthetic member');
INSERT INTO event (id, kind, effective_at, recorded_at, actor_id) OVERRIDING SYSTEM VALUE VALUES
  (10, 'checkout', '2026-10-15 00:00+00', '2026-10-15 00:00+00', '10000000-0000-4000-8000-000000000001'),
  (11, 'count', '2026-10-15 00:01+00', '2026-10-15 00:01+00', '10000000-0000-4000-8000-000000000001'),
  (12, 'settle', '2026-10-15 00:02+00', '2026-10-15 00:02+00', '10000000-0000-4000-8000-000000000001');
INSERT INTO event (id, kind, effective_at, recorded_at, actor_id, original_id, reason)
OVERRIDING SYSTEM VALUE VALUES
  (13, 'custody_recovery', '2026-10-15 00:03+00', '2026-10-15 00:03+00',
   '10000000-0000-4000-8000-000000000001', 12, 'Fixture discovery'),
  (14, 'correction', '2026-10-15 00:04+00', '2026-10-15 00:04+00',
   '10000000-0000-4000-8000-000000000001', 10, 'Fixture correction'),
  (15, 'damage', '2026-10-15 00:05+00', '2026-10-15 00:05+00',
   '10000000-0000-4000-8000-000000000001', NULL, NULL),
  (16, 'repair', '2026-10-15 00:06+00', '2026-10-15 00:06+00',
   '10000000-0000-4000-8000-000000000001', NULL, NULL),
  (17, 'reverse', '2026-10-15 00:07+00', '2026-10-15 00:07+00',
   '10000000-0000-4000-8000-000000000001', 16, 'Fixture reversal');
INSERT INTO event_line (event_id, line_no, item_id, entry_unit, entered_qty, factor, base_qty, purpose)
SELECT id, 1, '30000000-0000-4000-8000-000000000002', 'ea', 1, 1, 1, kind
FROM event WHERE id IN (10, 12, 13, 15, 16, 17);
INSERT INTO allocation (event_id, line_no, allocation_no, item_id, tracked_unit_id, qty)
SELECT event_id, 1, 1, item_id, '50000000-0000-4000-8000-000000000001', 1 FROM event_line;
INSERT INTO loan VALUES (10, '60000000-0000-4000-8000-000000000001', NULL);
INSERT INTO loan_allocation VALUES ('70000000-0000-4000-8000-000000000001', 10, 1, 1,
  '20000000-0000-4000-8000-000000000002', 1, 0);
INSERT INTO holding (id, item_id, place_id, tracked_unit_id, condition, qty)
OVERRIDING SYSTEM VALUE VALUES (10, '30000000-0000-4000-8000-000000000002',
  '20000000-0000-4000-8000-000000000003', '50000000-0000-4000-8000-000000000001', 'damaged', 1);
INSERT INTO stock_delta (id, event_id, line_no, allocation_no, effective_at, holding_id, qty)
OVERRIDING SYSTEM VALUE
SELECT id, id, 1, 1, effective_at, 10, CASE WHEN id = 16 THEN -1 ELSE 1 END
FROM event WHERE id IN (15, 16, 17);

SELECT pg_temp.expect_true('all schema foreign keys use NO ACTION',
  (SELECT count(*) > 0 AND bool_and(confdeltype = 'a')
   FROM pg_constraint WHERE connamespace = 'kufang'::regnamespace AND contype = 'f'));
SELECT pg_temp.expect_true('New York generated date differs from UTC at midnight',
  (SELECT business_date = '2026-10-14' FROM event WHERE id = 10));
SELECT pg_temp.expect_true('fall overlaps are distinct instants',
  '2026-11-01 01:30-05'::timestamptz - '2026-11-01 01:30-04'::timestamptz = interval '1 hour');
SELECT pg_temp.expect_true('spring and fall civil days are 23 and 25 hours',
  (timestamp '2026-03-09' AT TIME ZONE 'America/New_York') -
  (timestamp '2026-03-08' AT TIME ZONE 'America/New_York') = interval '23 hours'
  AND (timestamp '2026-11-02' AT TIME ZONE 'America/New_York') -
  (timestamp '2026-11-01' AT TIME ZONE 'America/New_York') = interval '25 hours');
SELECT pg_temp.expect_true('both text and leading-lot indexes installed',
  (SELECT count(*) = 3 FROM pg_indexes WHERE schemaname = 'kufang'
   AND indexname IN ('holding_by_lot', 'item_name_trgm', 'item_code_trgm')));
SELECT pg_temp.expect_true('quantity and factor bind exactly',
  2::quantity * 1.005::multiplier = 2.010
  AND 999999999999999.999999::quantity = 999999999999999.999999);
SELECT pg_temp.try_sql('reject quantity overprecision', $$SELECT '0.0000001'::quantity$$, '23514');
SELECT pg_temp.try_sql('reject out of range quantity', $$SELECT 1000000000000000::quantity$$, '23514');
SELECT pg_temp.try_sql('reject NaN quantity', $$SELECT 'NaN'::quantity$$, '23514');
SELECT pg_temp.try_sql('reject infinite quantity', $$SELECT 'Infinity'::quantity$$, '23514');
SELECT pg_temp.try_sql('reject nonpositive factor', $$SELECT 0::multiplier$$, '23514');
SELECT pg_temp.try_sql('reject factor overprecision', $$SELECT 0.0000000000001::multiplier$$, '23514');
SELECT pg_temp.try_sql('accept lower positive factor', $$SELECT 0.000000000001::multiplier$$);
SELECT pg_temp.try_sql('reject malformed digest', $$SELECT 'bad'::sha256$$, '23514');

SET LOCAL ROLE kufang_app;

SELECT pg_temp.try_sql('allow account and session guard', $$
  SELECT id FROM account WHERE login = 'invented-operator' FOR SHARE
$$);
SELECT pg_temp.try_sql('allow new password session', $$
  INSERT INTO auth_session VALUES (repeat('1', 64), '10000000-0000-4000-8000-000000000001',
    1, repeat('2', 64), '2026-10-16Z')
$$);
SELECT pg_temp.try_sql('allow session share lock', $$SELECT token_digest FROM auth_session FOR SHARE$$);
SELECT pg_temp.try_sql('deny changing session identity', $$UPDATE auth_session SET token_digest = repeat('3',64)$$, '23514');
SELECT pg_temp.try_sql('deny extending session lifetime by UPDATE', $$UPDATE auth_session SET expires_at = '2026-10-17Z'$$, '42501');
SELECT pg_temp.try_sql('deny application password replacement', $$UPDATE account SET password_hash = 'replacement'$$, '42501');
SELECT pg_temp.try_sql('allow session revocation', $$DELETE FROM auth_session$$);
SELECT pg_temp.try_sql('allow failed-login accrual', $$
  INSERT INTO auth_limit VALUES ('login:invented-operator', 1, '2026-10-15Z');
  UPDATE auth_limit SET attempts = 2
$$);
SELECT pg_temp.try_sql('deny zero failures row', $$UPDATE auth_limit SET attempts = 0$$, '23514');
SELECT pg_temp.try_sql('allow runtime event creation', $$
  INSERT INTO event (kind, effective_at, recorded_at, actor_id, note)
  VALUES ('receipt', '2026-10-15Z', '2026-10-15Z', '10000000-0000-4000-8000-000000000001', 'runtime event')
$$);
SELECT pg_temp.expect_true('record transaction filled by database',
  (SELECT record_tx = pg_current_xact_id() FROM event WHERE note = 'runtime event'));
SELECT pg_temp.try_sql('deny forged record transaction value', $$
  INSERT INTO event (kind, effective_at, recorded_at, actor_id, record_tx)
  VALUES ('receipt', '2026-10-15Z', '2026-10-15Z', '10000000-0000-4000-8000-000000000001', '1')
$$, '42501');
SELECT pg_temp.try_sql('deny published event update', $$UPDATE event SET note = 'changed' WHERE id = 10$$, '42501');
SELECT pg_temp.try_sql('deny ledger deletion', $$DELETE FROM stock_delta WHERE id = 15$$, '42501');
SELECT pg_temp.try_sql('deny effective future instant', $$
  INSERT INTO event (kind, effective_at, recorded_at, actor_id)
  VALUES ('receipt', '2026-10-16Z', '2026-10-15Z', '10000000-0000-4000-8000-000000000001')
$$, '23514');
SELECT pg_temp.try_sql('deny nonfinite event instant', $$
  INSERT INTO event (kind, effective_at, recorded_at, actor_id)
  VALUES ('receipt', '-infinity', '2026-10-15Z', '10000000-0000-4000-8000-000000000001')
$$, '23514');
SELECT pg_temp.try_sql('deny recovery event lacking original link', $$
  INSERT INTO event (kind, effective_at, recorded_at, actor_id)
  VALUES ('custody_recovery', '2026-10-15Z', '2026-10-15Z', '10000000-0000-4000-8000-000000000001')
$$, '23514');
SELECT pg_temp.try_sql('allow linked custody evidence', $$
  INSERT INTO custody_recovery VALUES (13, '50000000-0000-4000-8000-000000000001', 12,
    '70000000-0000-4000-8000-000000000001', '20000000-0000-4000-8000-000000000002',
    '20000000-0000-4000-8000-000000000003', 'lost')
$$);
SELECT pg_temp.try_sql('deny duplicate recovery for source and unit', $$
  INSERT INTO custody_recovery SELECT 14, tracked_unit_id, source_event_id, loan_allocation_id,
    origin_id, destination_id, from_state FROM custody_recovery WHERE event_id = 13
$$, '23505');
SELECT pg_temp.try_sql('deny on-loan recovery without a loan allocation', $$
  INSERT INTO custody_recovery SELECT 14, tracked_unit_id, 10, NULL, origin_id, destination_id, 'on_loan'
  FROM custody_recovery WHERE event_id = 13
$$, '23514');
SELECT pg_temp.try_sql('deny modifying custody evidence', $$UPDATE custody_recovery SET from_state = 'on_loan'$$, '42501');
SELECT pg_temp.try_sql('deny invalid loan remainder', $$UPDATE loan_allocation SET remaining = 2$$, '23514');
SELECT pg_temp.try_sql('allow recovered-by-staff obligation debit', $$
  INSERT INTO loan_delta VALUES (13, 1, 1, '70000000-0000-4000-8000-000000000001', 'recovered_by_staff', -1)
$$);
SELECT pg_temp.try_sql('deny positive loss settlement', $$
  INSERT INTO loan_delta VALUES (12, 1, 1, '70000000-0000-4000-8000-000000000001', 'lost', 1)
$$, '23514');
SELECT pg_temp.try_sql('deny a second current positive serial holding', $$
  INSERT INTO holding (item_id, place_id, tracked_unit_id, condition, qty)
  SELECT item_id, place_id, tracked_unit_id, 'fit', 1 FROM holding WHERE id = 10
$$, '23505');
SELECT pg_temp.try_sql('deny serial holding quantity above one', $$UPDATE holding SET qty = 2 WHERE id = 10$$, '23514');
SELECT pg_temp.try_sql('allow adjacent half-open serial intervals', $$
  INSERT INTO serial_presence VALUES
    ('50000000-0000-4000-8000-000000000001', 10, 12, '[10,12)', NULL,
     '70000000-0000-4000-8000-000000000001'),
    ('50000000-0000-4000-8000-000000000001', 12, NULL, '[12,)', 10, NULL)
$$);
SELECT pg_temp.try_sql('deny overlapping serial intervals', $$
  INSERT INTO serial_presence VALUES
    ('50000000-0000-4000-8000-000000000001', 11, 13, '[11,13)', 10, NULL)
$$, '23P01');
SELECT pg_temp.try_sql('deny unbounded interval with closing event', $$
  INSERT INTO serial_presence VALUES
    ('50000000-0000-4000-8000-000000000001', 11, 13, '[11,)', 10, NULL)
$$, '23514');
SELECT pg_temp.try_sql('allow positive source use and linked exact undo', $$
  INSERT INTO damage_use VALUES (16, 15, NULL, 1), (17, 15, 16, -1)
$$);
SELECT pg_temp.try_sql('deny a damaged delta as its own source', $$
  INSERT INTO damage_use VALUES (15, 15, NULL, 1)
$$, '23514');
SELECT pg_temp.try_sql('deny negative damage use without original debit', $$
  INSERT INTO damage_use VALUES (15, 16, NULL, -1)
$$, '23514');
SELECT pg_temp.try_sql('deny undo linkage to absent source pair', $$
  INSERT INTO damage_use VALUES (15, 16, 17, -1)
$$, '23503');
SELECT pg_temp.try_sql('allow full leap-month expiry and explicit unknown', $$
  INSERT INTO lot_revision (lot_id, revision, expiry_first, expiry_last, precision) VALUES
    ('40000000-0000-4000-8000-000000000001', 1, '2028-02-01', '2028-02-29', 'month'),
    ('40000000-0000-4000-8000-000000000001', 2, NULL, NULL, 'unknown')
$$);
SELECT pg_temp.try_sql('deny expiry month with malformed bounds', $$
  INSERT INTO lot_revision (lot_id, revision, expiry_first, expiry_last, precision) VALUES
    ('40000000-0000-4000-8000-000000000001', 3, '2028-02-02', '2028-02-29', 'month')
$$, '23514');
SELECT pg_temp.try_sql('deny infinite lot expiry date', $$
  INSERT INTO lot_revision (lot_id, revision, expiry_first, expiry_last, precision) VALUES
    ('40000000-0000-4000-8000-000000000001', 3, 'infinity', 'infinity', 'day')
$$, '23514');
SELECT pg_temp.try_sql('deny posting-time lot evidence overwrite', $$
  UPDATE lot_revision SET expiry_last = '2028-02-28' WHERE revision = 1
$$, '42501');
SELECT pg_temp.try_sql('allow complete commissioning replacement evidence', $$
  INSERT INTO event (kind, effective_at, recorded_at, actor_id)
  VALUES ('opening', '2026-10-15Z', '2026-10-15Z', '10000000-0000-4000-8000-000000000001');
  INSERT INTO opening_revision
  SELECT id, '20000000-0000-4000-8000-000000000004', 0, '[]', '[]' FROM event WHERE kind = 'opening'
$$);
SELECT pg_temp.try_sql('allow room go-live', $$
  UPDATE place SET phase = 'live', live_at = '2026-10-15Z', revision = revision + 1
  WHERE code = 'C'
$$);
SELECT pg_temp.try_sql('deny reopening a live room', $$
  UPDATE place SET phase = 'commissioning', live_at = NULL, revision = revision + 1 WHERE code = 'C'
$$, '23514');
SELECT pg_temp.try_sql('deny new replacement evidence for a live room', $$
  INSERT INTO opening_revision VALUES (11, '20000000-0000-4000-8000-000000000004', 1, '[]', '[]')
$$, '23514');
SELECT pg_temp.try_sql('allow pending draft creation and single version edit', $$
  INSERT INTO draft (id, owner_id, kind, version, input) VALUES
    ('80000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001', 'receipt', 1, '{}');
  UPDATE draft SET input = '{"edited":true}', version = 2
$$);
SELECT pg_temp.try_sql('deny skipped draft revision', $$UPDATE draft SET version = 4$$, '23514');
SELECT pg_temp.try_sql('allow draft publication without content change', $$UPDATE draft SET event_id = 10$$);
SELECT pg_temp.try_sql('deny published draft modification', $$UPDATE draft SET version = 3$$, '23514');
SELECT pg_temp.try_sql('allow pending count evidence and confirmation', $$
  INSERT INTO count_session (id, actor_id, observed_at, reviewed_at, review_snapshot, explicit_backdate, review_digest)
  VALUES ('80000000-0000-4000-8000-000000000002', '10000000-0000-4000-8000-000000000001',
    '2026-10-15Z', '2026-10-15Z', pg_current_snapshot(), false, repeat('a',64));
  INSERT INTO count_scope VALUES ('80000000-0000-4000-8000-000000000002',
    '20000000-0000-4000-8000-000000000002', 0);
  UPDATE count_session SET event_id = 11
$$);
SELECT pg_temp.try_sql('deny additional scope after confirmation', $$
  INSERT INTO count_scope VALUES ('80000000-0000-4000-8000-000000000002',
    '20000000-0000-4000-8000-000000000003', 0)
$$, '23514');
SELECT pg_temp.try_sql('deny count unlink after confirmation', $$UPDATE count_session SET event_id = NULL$$, '23514');
SELECT pg_temp.try_sql('allow pending adjustment approval', $$
  INSERT INTO approval (id, proposer_id, command, input, input_digest, basis, basis_digest)
  VALUES ('80000000-0000-4000-8000-000000000003', '10000000-0000-4000-8000-000000000001',
    'count_confirm', '{}', repeat('c',64), '{}', repeat('d',64))
$$);
SELECT pg_temp.try_sql('deny self-approval', $$UPDATE approval SET reviewer_id = proposer_id, event_id = 11$$, '23514');
SELECT pg_temp.try_sql('allow distinct reviewer publication', $$
  UPDATE approval SET reviewer_id = '10000000-0000-4000-8000-000000000002', event_id = 11
$$);
SELECT pg_temp.try_sql('deny reviewer reassignment after publication', $$UPDATE approval SET reviewer_id = proposer_id$$, '23514');
SELECT pg_temp.try_sql('deny editing approval input', $$UPDATE approval SET input = '[]'$$, '42501');
SELECT pg_temp.try_sql('allow complete keyed receipt', $$
  INSERT INTO request_receipt VALUES ('10000000-0000-4000-8000-000000000001',
    'POST /receipts', '90000000-0000-4000-8000-000000000001', repeat('e',64), '{}', '{"data":{}}', 201)
$$);
SELECT pg_temp.try_sql('deny overwriting a completed receipt', $$UPDATE request_receipt SET response = '{}'$$, '42501');
SELECT pg_temp.try_sql('deny duplicate receipt identity', $$
  INSERT INTO request_receipt SELECT * FROM request_receipt
$$, '23505');
SELECT pg_temp.try_sql('deny incomplete receipt', $$
  INSERT INTO request_receipt VALUES ('10000000-0000-4000-8000-000000000001',
    'POST /receipts', '90000000-0000-4000-8000-000000000002', repeat('e',64), '{}', NULL, NULL)
$$, '23502');
SELECT pg_temp.try_sql('deny scalar result masquerading as a receipt', $$
  INSERT INTO request_receipt VALUES ('10000000-0000-4000-8000-000000000001',
    'POST /receipts', '90000000-0000-4000-8000-000000000002', repeat('e',64), '{}', 'null'::jsonb, 201)
$$, '23514');
SELECT pg_temp.try_sql('allow queued report and outbox intent', $$
  INSERT INTO report (id, actor_id, query, scope, state)
  VALUES ('80000000-0000-4000-8000-000000000004', '10000000-0000-4000-8000-000000000001', '{}', '{}', 'queued');
  INSERT INTO outbox (topic, schema_version, effect_key, report_id, actor_id, payload, state, run_after)
  VALUES ('holdings_csv', 1, 'fixture-report', '80000000-0000-4000-8000-000000000004',
    '10000000-0000-4000-8000-000000000001', '{}', 'ready', '2026-10-15Z')
$$);
SELECT pg_temp.try_sql('deny runtime app changing worker state', $$UPDATE outbox SET state = 'failed'$$, '42501');

RESET ROLE;
SET LOCAL ROLE kufang_worker;

SELECT pg_temp.try_sql('allow worker account share lock', $$SELECT id FROM account FOR SHARE$$);
SELECT pg_temp.try_sql('deny worker account identity update', $$UPDATE account SET id = id$$, '23514');
SELECT pg_temp.try_sql('deny worker reading password hashes', $$SELECT password_hash FROM account$$, '42501');
SELECT pg_temp.try_sql('deny worker event insertion', $$
  INSERT INTO event (kind, effective_at, recorded_at, actor_id)
  VALUES ('receipt', '2026-10-15Z', '2026-10-15Z', '10000000-0000-4000-8000-000000000001')
$$, '42501');
SELECT pg_temp.try_sql('deny partial lease on ready job', $$
  UPDATE outbox SET lease_token = '90000000-0000-4000-8000-000000000001'
$$, '23514');
SELECT pg_temp.try_sql('deny leased job without expiry', $$
  UPDATE outbox SET state = 'leased', lease_token = '90000000-0000-4000-8000-000000000001'
$$, '23514');
SELECT pg_temp.try_sql('allow worker leasing and locking', $$
  SELECT id FROM outbox FOR UPDATE SKIP LOCKED;
  UPDATE outbox SET state = 'leased', lease_token = '90000000-0000-4000-8000-000000000001',
    lease_until = '2026-10-15 00:04+00', tries = 1
$$);
SELECT pg_temp.try_sql('deny unleased job with leftover expiry', $$
  UPDATE outbox SET state = 'ready', lease_token = NULL
$$, '23514');
SELECT pg_temp.try_sql('deny ready report with incomplete manifest', $$
  UPDATE report SET state = 'ready', snapshot = pg_current_snapshot(), row_count = 0
$$, '23514');
SELECT pg_temp.try_sql('allow complete report and effect publication', $$
  UPDATE report SET state = 'ready', snapshot = pg_current_snapshot(), as_of = '2026-10-15Z',
    row_count = 0, result_digest = repeat('f',64);
  INSERT INTO outbox_effect SELECT id, '2026-10-15Z', '{"outcome":"ready"}' FROM outbox;
  UPDATE outbox SET state = 'done', lease_token = NULL, lease_until = NULL
$$);
SELECT pg_temp.try_sql('deny editing published manifest', $$UPDATE report SET row_count = 1$$, '23514');
SELECT pg_temp.try_sql('deny terminal outbox change', $$UPDATE outbox SET state = 'ready'$$, '23514');
SELECT pg_temp.try_sql('deny duplicate logical effect', $$
  INSERT INTO outbox_effect SELECT * FROM outbox_effect
$$, '23505');

RESET ROLE;

\o
SELECT name, kind, detail FROM probe_result WHERE NOT passed ORDER BY name;
SELECT count(*) AS total, count(*) FILTER (WHERE passed) AS passed,
  count(*) FILTER (WHERE NOT passed) AS failed,
  count(*) FILTER (WHERE kind = 'allowed') AS allowed,
  count(*) FILTER (WHERE kind = 'denied') AS denied,
  count(*) FILTER (WHERE kind = 'assertion') AS assertions
FROM probe_result;

DO $probe$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_temp.probe_result WHERE NOT passed) THEN
    RAISE EXCEPTION 'Kufang constraint probes failed';
  END IF;
END
$probe$;

ROLLBACK;
