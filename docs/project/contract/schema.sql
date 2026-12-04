-- Kufang v2 P3 contract 1.0-rc. Load into a fresh UTF-8 database as its
-- migration owner with extension installation and role administration rights.
BEGIN;

CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kufang_app') THEN
    CREATE ROLE kufang_app NOLOGIN;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kufang_worker') THEN
    CREATE ROLE kufang_worker NOLOGIN;
  END IF;
END;
$$;

CREATE SCHEMA kufang;
SET LOCAL search_path TO kufang, public;
REVOKE ALL ON SCHEMA kufang FROM PUBLIC;
GRANT USAGE ON SCHEMA kufang TO kufang_app, kufang_worker;

CREATE DOMAIN quantity AS numeric
  CHECK (VALUE > -1000000000000000 AND VALUE < 1000000000000000
         AND VALUE = trunc(VALUE, 6));
CREATE DOMAIN multiplier AS numeric
  CHECK (VALUE > 0 AND VALUE < 1000000000 AND VALUE = trunc(VALUE, 12));
CREATE DOMAIN sha256 AS text CHECK (VALUE COLLATE "C" ~ '^[a-f0-9]{64}$');

CREATE TABLE account (
  id uuid PRIMARY KEY, login text UNIQUE NOT NULL,
  password_hash text NOT NULL,
  enabled boolean NOT NULL DEFAULT true,
  auth_rev bigint NOT NULL DEFAULT 1 CHECK (auth_rev > 0)
);
CREATE TABLE auth_session (
  token_digest sha256 PRIMARY KEY, account_id uuid NOT NULL REFERENCES account,
  auth_rev bigint NOT NULL CHECK (auth_rev > 0),
  csrf_digest sha256 NOT NULL, expires_at timestamptz NOT NULL CHECK (isfinite(expires_at))
);
CREATE TABLE auth_limit (
  bucket text PRIMARY KEY, attempts integer NOT NULL CHECK (attempts > 0),
  window_started timestamptz NOT NULL CHECK (isfinite(window_started))
);
CREATE TABLE place (
  id uuid PRIMARY KEY, parent_id uuid REFERENCES place, room_id uuid REFERENCES place,
  code text NOT NULL, label text NOT NULL,
  kind text NOT NULL CHECK (kind IN ('temple','area','room','shelf')),
  storable boolean NOT NULL, retired boolean NOT NULL DEFAULT false,
  phase text CHECK (phase IN ('commissioning','live')),
  live_at timestamptz CHECK (isfinite(live_at)),
  revision bigint NOT NULL DEFAULT 0 CHECK (revision >= 0),
  UNIQUE NULLS NOT DISTINCT (parent_id, code),
  CHECK ((parent_id IS NULL) = (kind = 'temple')),
  CHECK (parent_id IS DISTINCT FROM id),
  CHECK ((phase IS NOT NULL) = (kind = 'room')),
  CHECK (room_id IS NOT NULL OR NOT storable),
  CHECK ((kind = 'room') = (room_id IS NOT DISTINCT FROM id)),
  CHECK ((phase IS NOT DISTINCT FROM 'live') = (live_at IS NOT NULL))
);
CREATE INDEX place_by_room ON place (room_id, id);
CREATE TABLE capability (
  account_id uuid NOT NULL REFERENCES account, name text NOT NULL,
  place_id uuid REFERENCES place,
  mode text NOT NULL CHECK (mode IN ('deny','direct','approval')),
  UNIQUE NULLS NOT DISTINCT (account_id, name, place_id)
);
CREATE TABLE unit (
  code text PRIMARY KEY, label text NOT NULL,
  quantity_scale smallint NOT NULL CHECK (quantity_scale BETWEEN 0 AND 6)
);
CREATE TABLE item (
  id uuid PRIMARY KEY, name text NOT NULL, description text NOT NULL DEFAULT '',
  category text, variant text, base_unit text NOT NULL REFERENCES unit,
  tracking text NOT NULL CHECK (tracking IN ('none','lot','serial')),
  is_set boolean NOT NULL DEFAULT false, composition_note text,
  retired boolean NOT NULL DEFAULT false,
  revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0)
);
CREATE TABLE item_code (
  code text COLLATE "C" PRIMARY KEY, item_id uuid NOT NULL REFERENCES item,
  canonical boolean NOT NULL, CHECK (code ~ '^[A-Z0-9][A-Z0-9._:/-]{0,95}$')
);
CREATE UNIQUE INDEX one_canonical_item_code ON item_code (item_id) WHERE canonical;
CREATE INDEX item_by_name ON item (lower(name) COLLATE "C", id);
CREATE INDEX item_name_trgm ON item USING gin (lower(name COLLATE "C") gin_trgm_ops);
CREATE INDEX item_code_trgm ON item_code USING gin (lower(code) gin_trgm_ops);
CREATE TABLE conversion (
  item_id uuid REFERENCES item, entry_unit text REFERENCES unit,
  factor multiplier NOT NULL, PRIMARY KEY (item_id, entry_unit)
);
CREATE TABLE lot (
  id uuid PRIMARY KEY, item_id uuid NOT NULL REFERENCES item, code text NOT NULL,
  UNIQUE (item_id, code), UNIQUE (id, item_id)
);
CREATE TABLE lot_revision (
  lot_id uuid REFERENCES lot, revision bigint CHECK (revision > 0),
  manufactured_on date, expiry_first date, expiry_last date, source_note text,
  precision text NOT NULL CHECK (precision IN ('day','month','range','unknown')),
  PRIMARY KEY (lot_id, revision),
  CHECK (
    (precision = 'unknown' AND expiry_first IS NULL AND expiry_last IS NULL) OR
    (precision <> 'unknown' AND expiry_first IS NOT NULL AND expiry_last IS NOT NULL
      AND expiry_first <= expiry_last)
  ),
  CHECK (manufactured_on IS NULL OR isfinite(manufactured_on)),
  CHECK (expiry_first IS NULL OR isfinite(expiry_first)),
  CHECK (expiry_last IS NULL OR isfinite(expiry_last)),
  CHECK (precision <> 'day' OR expiry_first = expiry_last),
  CHECK (precision <> 'month' OR (
    extract(day FROM expiry_first) = 1
    AND expiry_last = (expiry_first + interval '1 month - 1 day')::date
  )),
  CHECK (manufactured_on IS NULL OR expiry_last IS NULL OR manufactured_on <= expiry_last)
);
CREATE TABLE tracked_unit (
  id uuid PRIMARY KEY, item_id uuid NOT NULL REFERENCES item,
  asset_tag text NOT NULL UNIQUE, manufacturer_serial text,
  UNIQUE (id, item_id)
);
CREATE INDEX tracked_unit_manufacturer ON tracked_unit (manufacturer_serial);
CREATE TABLE member (
  id uuid PRIMARY KEY, display_name text NOT NULL, active boolean NOT NULL DEFAULT true
);
CREATE TABLE donor (
  id uuid PRIMARY KEY, display_name text NOT NULL, active boolean NOT NULL DEFAULT true
);

CREATE TABLE event (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  kind text NOT NULL CHECK (kind IN ('receipt','issue','transfer','checkout','settle',
    'damage','repair','count','opening','reverse','correction','provenance','custody_recovery')),
  effective_at timestamptz NOT NULL, recorded_at timestamptz NOT NULL,
  business_date date GENERATED ALWAYS AS
    ((effective_at AT TIME ZONE 'America/New_York')::date) STORED,
  record_tx xid8 NOT NULL DEFAULT pg_current_xact_id(),
  actor_id uuid NOT NULL REFERENCES account, approver_id uuid REFERENCES account,
  original_id bigint REFERENCES event, reason text, note text, context jsonb NOT NULL DEFAULT '{}',
  donor_id uuid REFERENCES donor, declared_value quantity, currency text,
  CHECK (isfinite(effective_at) AND isfinite(recorded_at) AND effective_at <= recorded_at),
  CHECK (approver_id IS DISTINCT FROM actor_id),
  CHECK ((kind IN ('reverse','correction','provenance','custody_recovery')) = (original_id IS NOT NULL)),
  CHECK (original_id IS NULL OR (original_id < id AND nullif(btrim(reason), '') IS NOT NULL)),
  CHECK ((declared_value IS NULL) = (currency IS NULL)),
  CHECK (declared_value IS NULL OR (declared_value >= 0 AND currency ~ '^[A-Z]{3}$')),
  UNIQUE (id, effective_at)
);
CREATE UNIQUE INDEX one_compensating_event ON event (original_id)
  WHERE kind IN ('reverse','correction');
CREATE INDEX event_effective ON event (effective_at, id);
CREATE TABLE event_place (
  event_id bigint REFERENCES event, place_id uuid REFERENCES place,
  path_at_post jsonb NOT NULL, PRIMARY KEY (event_id, place_id)
);
CREATE INDEX event_place_history ON event_place (place_id, event_id);
CREATE TABLE event_line (
  event_id bigint REFERENCES event, line_no integer CHECK (line_no > 0),
  item_id uuid NOT NULL REFERENCES item, entry_unit text NOT NULL REFERENCES unit,
  entered_qty quantity NOT NULL CHECK (entered_qty > 0),
  factor multiplier NOT NULL, base_qty quantity NOT NULL CHECK (base_qty > 0),
  purpose text NOT NULL, expiry_confirmed boolean NOT NULL DEFAULT false,
  PRIMARY KEY (event_id, line_no),
  UNIQUE (event_id, line_no, item_id),
  CHECK (base_qty = entered_qty * factor)
);
CREATE TABLE allocation (
  event_id bigint, line_no integer, allocation_no integer CHECK (allocation_no > 0),
  item_id uuid NOT NULL, lot_id uuid, lot_revision bigint, tracked_unit_id uuid,
  qty quantity NOT NULL CHECK (qty > 0),
  PRIMARY KEY (event_id, line_no, allocation_no),
  FOREIGN KEY (event_id, line_no, item_id) REFERENCES event_line (event_id, line_no, item_id),
  FOREIGN KEY (lot_id, item_id) REFERENCES lot (id, item_id),
  FOREIGN KEY (lot_id, lot_revision) REFERENCES lot_revision,
  FOREIGN KEY (tracked_unit_id, item_id) REFERENCES tracked_unit (id, item_id),
  CHECK (num_nonnulls(lot_id, tracked_unit_id) <= 1),
  CHECK ((lot_id IS NULL) = (lot_revision IS NULL)),
  CHECK (tracked_unit_id IS NULL OR qty = 1)
);

CREATE TABLE holding (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  item_id uuid NOT NULL REFERENCES item, place_id uuid NOT NULL REFERENCES place,
  lot_id uuid, tracked_unit_id uuid,
  condition text NOT NULL CHECK (condition IN ('fit','damaged')),
  qty quantity NOT NULL DEFAULT 0 CHECK (qty >= 0),
  UNIQUE NULLS NOT DISTINCT (item_id, place_id, lot_id, tracked_unit_id, condition),
  FOREIGN KEY (lot_id, item_id) REFERENCES lot (id, item_id),
  FOREIGN KEY (tracked_unit_id, item_id) REFERENCES tracked_unit (id, item_id),
  CHECK (num_nonnulls(lot_id, tracked_unit_id) <= 1),
  CHECK (tracked_unit_id IS NULL OR qty IN (0, 1))
);
CREATE INDEX holding_browse ON holding (place_id, item_id, id) WHERE qty > 0;
CREATE INDEX holding_by_lot ON holding (lot_id, place_id) WHERE lot_id IS NOT NULL;
CREATE UNIQUE INDEX one_current_physical_serial ON holding (tracked_unit_id)
  WHERE tracked_unit_id IS NOT NULL AND qty > 0;

CREATE TABLE stock_delta (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  event_id bigint NOT NULL, line_no integer NOT NULL, allocation_no integer NOT NULL,
  effective_at timestamptz NOT NULL, holding_id bigint NOT NULL REFERENCES holding,
  qty quantity NOT NULL CHECK (qty <> 0),
  FOREIGN KEY (event_id, line_no, allocation_no) REFERENCES allocation,
  FOREIGN KEY (event_id, effective_at) REFERENCES event (id, effective_at),
  UNIQUE (event_id, line_no, allocation_no, holding_id)
);
CREATE INDEX stock_delta_replay ON stock_delta (holding_id, effective_at, event_id);
CREATE TABLE damage_use (
  effect_id bigint REFERENCES stock_delta, arrival_id bigint REFERENCES stock_delta,
  reverses_debit_id bigint,
  qty quantity NOT NULL CHECK (qty <> 0),
  PRIMARY KEY (effect_id, arrival_id),
  FOREIGN KEY (reverses_debit_id, arrival_id) REFERENCES damage_use (effect_id, arrival_id),
  CHECK ((qty < 0) = (reverses_debit_id IS NOT NULL)),
  CHECK (effect_id <> arrival_id AND effect_id IS DISTINCT FROM reverses_debit_id)
);
CREATE UNIQUE INDEX one_damage_use_undo ON damage_use (reverses_debit_id, arrival_id)
  WHERE reverses_debit_id IS NOT NULL;

CREATE TABLE loan (
  checkout_id bigint PRIMARY KEY REFERENCES event,
  member_id uuid NOT NULL REFERENCES member, due_on date CHECK (isfinite(due_on))
);
CREATE TABLE loan_allocation (
  id uuid PRIMARY KEY, checkout_id bigint NOT NULL REFERENCES loan,
  line_no integer NOT NULL, allocation_no integer NOT NULL,
  source_place_id uuid NOT NULL REFERENCES place,
  lent quantity NOT NULL CHECK (lent > 0),
  remaining quantity NOT NULL CHECK (remaining >= 0 AND remaining <= lent),
  FOREIGN KEY (checkout_id, line_no, allocation_no) REFERENCES allocation,
  UNIQUE (checkout_id, line_no, allocation_no)
);
CREATE TABLE loan_delta (
  event_id bigint, line_no integer, allocation_no integer,
  loan_allocation_id uuid NOT NULL REFERENCES loan_allocation,
  outcome text NOT NULL CHECK (outcome IN ('checkout','returned','damaged','lost','recovered_by_staff','reverse')),
  qty quantity NOT NULL CHECK (qty <> 0),
  PRIMARY KEY (event_id, line_no, allocation_no),
  CHECK (outcome = 'reverse' OR (qty > 0) = (outcome = 'checkout')),
  FOREIGN KEY (event_id, line_no, allocation_no) REFERENCES allocation
);
CREATE INDEX loan_delta_replay ON loan_delta (loan_allocation_id, event_id);
CREATE INDEX open_loan_by_place ON loan_allocation (source_place_id) WHERE remaining > 0;
CREATE TABLE custody_recovery (
  event_id bigint PRIMARY KEY REFERENCES event,
  tracked_unit_id uuid NOT NULL REFERENCES tracked_unit,
  source_event_id bigint NOT NULL REFERENCES event,
  loan_allocation_id uuid REFERENCES loan_allocation,
  origin_id uuid NOT NULL REFERENCES place, destination_id uuid NOT NULL REFERENCES place,
  from_state text NOT NULL CHECK (from_state IN ('on_loan','lost')),
  CHECK (source_event_id < event_id),
  CHECK (from_state <> 'on_loan' OR loan_allocation_id IS NOT NULL),
  UNIQUE (tracked_unit_id, source_event_id)
);
CREATE TABLE serial_presence (
  tracked_unit_id uuid NOT NULL REFERENCES tracked_unit,
  from_event_id bigint NOT NULL REFERENCES event, to_event_id bigint REFERENCES event,
  ord_span numrange NOT NULL,
  holding_id bigint REFERENCES holding, loan_allocation_id uuid REFERENCES loan_allocation,
  PRIMARY KEY (tracked_unit_id, from_event_id),
  CHECK (num_nonnulls(holding_id, loan_allocation_id) = 1),
  CHECK (NOT isempty(ord_span) AND NOT lower_inf(ord_span) AND lower_inc(ord_span)
    AND NOT upper_inc(ord_span) AND (upper_inf(ord_span) = (to_event_id IS NULL))),
  EXCLUDE USING gist (tracked_unit_id WITH =, ord_span WITH &&)
);

CREATE TABLE draft (
  id uuid PRIMARY KEY, owner_id uuid NOT NULL REFERENCES account,
  kind text NOT NULL, version bigint NOT NULL CHECK (version > 0),
  input jsonb NOT NULL, removed boolean NOT NULL DEFAULT false,
  event_id bigint REFERENCES event,
  CHECK (event_id IS NULL OR NOT removed)
);
CREATE TABLE count_session (
  id uuid PRIMARY KEY, actor_id uuid NOT NULL REFERENCES account,
  observed_at timestamptz NOT NULL CHECK (isfinite(observed_at)), reviewed_at timestamptz NOT NULL CHECK (isfinite(reviewed_at)),
  review_snapshot pg_snapshot NOT NULL, explicit_backdate boolean NOT NULL,
  event_id bigint UNIQUE REFERENCES event, review_digest sha256 NOT NULL,
  CHECK (observed_at <= reviewed_at)
);
CREATE TABLE count_scope (
  count_id uuid REFERENCES count_session, place_id uuid REFERENCES place,
  place_revision bigint NOT NULL, PRIMARY KEY (count_id, place_id)
);
CREATE TABLE count_row (
  count_id uuid, place_id uuid, row_no integer CHECK (row_no > 0),
  item_id uuid NOT NULL REFERENCES item, lot_id uuid, tracked_unit_id uuid,
  condition text NOT NULL CHECK (condition IN ('fit','damaged')),
  baseline quantity NOT NULL CHECK (baseline >= 0),
  observed quantity CHECK (observed >= 0), reason text,
  damage_from jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(damage_from) = 'array'),
  PRIMARY KEY (count_id, place_id, row_no),
  FOREIGN KEY (count_id, place_id) REFERENCES count_scope,
  FOREIGN KEY (lot_id, item_id) REFERENCES lot (id, item_id),
  FOREIGN KEY (tracked_unit_id, item_id) REFERENCES tracked_unit (id, item_id),
  UNIQUE NULLS NOT DISTINCT (count_id, place_id, item_id, lot_id, tracked_unit_id, condition),
  CHECK (num_nonnulls(lot_id, tracked_unit_id) <= 1),
  CHECK (tracked_unit_id IS NULL OR (baseline IN (0, 1) AND observed IN (0, 1)))
);
CREATE INDEX count_scope_boundary ON count_scope (place_id, count_id);
CREATE TABLE opening_revision (
  event_id bigint PRIMARY KEY REFERENCES event, room_id uuid NOT NULL REFERENCES place,
  basis_revision bigint NOT NULL CHECK (basis_revision >= 0),
  before_rows jsonb NOT NULL, target_rows jsonb NOT NULL
);
CREATE INDEX opening_history ON opening_revision (room_id, event_id);

CREATE TABLE approval (
  id uuid PRIMARY KEY, proposer_id uuid NOT NULL REFERENCES account,
  reviewer_id uuid REFERENCES account, command text NOT NULL
    CHECK (command IN ('dispose','stock_loss','count_confirm','correction')), input jsonb NOT NULL,
  input_digest sha256 NOT NULL, basis jsonb NOT NULL,
  basis_digest sha256 NOT NULL, event_id bigint UNIQUE REFERENCES event,
  CHECK (reviewer_id IS DISTINCT FROM proposer_id),
  CHECK ((reviewer_id IS NULL) = (event_id IS NULL))
);
CREATE TABLE report (
  id uuid PRIMARY KEY, actor_id uuid NOT NULL REFERENCES account, query jsonb NOT NULL,
  scope uuid[] NOT NULL, snapshot pg_snapshot,
  as_of timestamptz CHECK (isfinite(as_of)), row_count bigint CHECK (row_count >= 0), result_digest sha256,
  state text NOT NULL CHECK (state IN ('queued','ready','failed')),
  CHECK ((state = 'ready' AND num_nonnulls(snapshot, as_of, row_count, result_digest) = 4)
      OR (state <> 'ready' AND num_nonnulls(snapshot, as_of, row_count, result_digest) = 0))
);
CREATE TABLE blob (
  digest sha256 PRIMARY KEY, byte_length bigint NOT NULL CHECK (byte_length > 0),
  media_type text NOT NULL, created_at timestamptz NOT NULL CHECK (isfinite(created_at))
);
CREATE TABLE staged_upload (
  id uuid PRIMARY KEY, actor_id uuid NOT NULL REFERENCES account,
  digest sha256 NOT NULL REFERENCES blob, expires_at timestamptz NOT NULL CHECK (isfinite(expires_at))
);
CREATE TABLE attachment (
  id uuid PRIMARY KEY, digest sha256 NOT NULL REFERENCES blob,
  item_id uuid REFERENCES item, event_id bigint REFERENCES event,
  report_id uuid REFERENCES report, place_id uuid REFERENCES place,
  role text NOT NULL CHECK (role IN ('evidence','gallery','cover','report')),
  required boolean NOT NULL, filename text NOT NULL, detached boolean NOT NULL DEFAULT false,
  CHECK (num_nonnulls(item_id, event_id, report_id) = 1),
  CHECK ((role = 'report') = (report_id IS NOT NULL)),
  CHECK (NOT required OR NOT detached)
);
CREATE UNIQUE INDEX attachment_role_bytes ON attachment
  (item_id, event_id, report_id, place_id, role, digest) NULLS NOT DISTINCT
  WHERE NOT detached;
CREATE UNIQUE INDEX one_item_cover ON attachment (item_id, place_id) NULLS NOT DISTINCT
  WHERE role = 'cover' AND NOT detached;
CREATE TABLE derivative (
  original_digest sha256 REFERENCES blob, profile text, digest sha256 NOT NULL REFERENCES blob,
  PRIMARY KEY (original_digest, profile)
);
CREATE TABLE audit (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  actor_id uuid REFERENCES account, at timestamptz NOT NULL CHECK (isfinite(at)),
  object_type text NOT NULL, object_key text NOT NULL, action text NOT NULL,
  event_id bigint REFERENCES event, evidence jsonb NOT NULL
);
CREATE UNIQUE INDEX audit_post_once ON audit (event_id) WHERE action = 'post';
CREATE TABLE request_receipt (
  actor_id uuid REFERENCES account, command text, request_key uuid,
  digest sha256 NOT NULL, targets jsonb NOT NULL,
  response jsonb NOT NULL, http_status smallint NOT NULL CHECK (http_status IN (200,201,202)),
  PRIMARY KEY (actor_id, command, request_key),
  CHECK (jsonb_typeof(targets) = 'object'),
  CHECK (jsonb_typeof(response) = 'object' AND response ? 'data')
);
CREATE TABLE outbox (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  topic text NOT NULL, schema_version smallint NOT NULL CHECK (schema_version > 0),
  effect_key text NOT NULL, event_id bigint REFERENCES event, report_id uuid REFERENCES report,
  actor_id uuid NOT NULL REFERENCES account, payload jsonb NOT NULL,
  state text NOT NULL CHECK (state IN ('ready','leased','done','failed')),
  tries integer NOT NULL DEFAULT 0 CHECK (tries >= 0), run_after timestamptz NOT NULL CHECK (isfinite(run_after)),
  error_code text, lease_token uuid, lease_until timestamptz CHECK (isfinite(lease_until)),
  UNIQUE (topic, effect_key),
  CHECK ((state = 'failed') = (error_code IS NOT NULL)),
  CHECK ((state = 'leased' AND num_nonnulls(lease_token, lease_until) = 2)
      OR (state <> 'leased' AND num_nonnulls(lease_token, lease_until) = 0))
);
CREATE INDEX outbox_claim ON outbox (run_after, id) WHERE state IN ('ready','leased');
CREATE TABLE outbox_effect (
  outbox_id bigint PRIMARY KEY REFERENCES outbox,
  completed_at timestamptz NOT NULL CHECK (isfinite(completed_at)), outcome jsonb NOT NULL
);

-- These guards complement column privileges. The service still validates
-- linked event kind, authorization, reviewed basis and whole-transaction effects.
CREATE FUNCTION pending_workflow_only() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  RAISE EXCEPTION 'workflow transition denied on %', TG_TABLE_NAME
    USING ERRCODE = '23514';
END;
$$;

CREATE TRIGGER room_lifecycle BEFORE UPDATE ON place
FOR EACH ROW WHEN ((OLD.phase = 'live' AND NEW.phase IS DISTINCT FROM OLD.phase)
  OR (OLD.live_at IS NOT NULL AND NEW.live_at IS DISTINCT FROM OLD.live_at)
  OR (OLD.retired AND NOT NEW.retired) OR NEW.revision <> OLD.revision + 1)
EXECUTE FUNCTION pending_workflow_only();

CREATE FUNCTION opening_commissioning_only() RETURNS trigger LANGUAGE plpgsql
SET search_path = kufang, pg_catalog AS $$
BEGIN
  PERFORM 1 FROM place WHERE id = NEW.room_id AND phase = 'commissioning' AND NOT retired
    FOR SHARE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'room must be commissioning' USING ERRCODE = '23514';
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER opening_room_guard BEFORE INSERT ON opening_revision
FOR EACH ROW EXECUTE FUNCTION opening_commissioning_only();

CREATE TRIGGER draft_pending BEFORE UPDATE ON draft
FOR EACH ROW WHEN (OLD.removed OR OLD.event_id IS NOT NULL OR
  (NEW.event_id IS NULL AND NEW.version <> OLD.version + 1) OR
  (NEW.event_id IS NOT NULL AND
    (NEW.version <> OLD.version OR NEW.input IS DISTINCT FROM OLD.input)))
EXECUTE FUNCTION pending_workflow_only();

CREATE TRIGGER count_pending BEFORE UPDATE ON count_session
FOR EACH ROW WHEN (OLD.event_id IS NOT NULL OR NEW.event_id IS NULL)
EXECUTE FUNCTION pending_workflow_only();

CREATE FUNCTION count_evidence_pending() RETURNS trigger LANGUAGE plpgsql
SET search_path = kufang, pg_catalog AS $$
BEGIN
  PERFORM 1 FROM count_session
    WHERE id = NEW.count_id AND event_id IS NULL FOR SHARE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'count evidence requires a pending count'
      USING ERRCODE = '23514';
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER count_scope_pending BEFORE INSERT ON count_scope
FOR EACH ROW EXECUTE FUNCTION count_evidence_pending();
CREATE TRIGGER count_row_pending BEFORE INSERT ON count_row
FOR EACH ROW EXECUTE FUNCTION count_evidence_pending();

CREATE TRIGGER approval_pending BEFORE UPDATE ON approval
FOR EACH ROW WHEN (OLD.event_id IS NOT NULL OR NEW.event_id IS NULL)
EXECUTE FUNCTION pending_workflow_only();

CREATE TRIGGER report_pending BEFORE UPDATE ON report
FOR EACH ROW WHEN (OLD.state <> 'queued' OR NEW.state = 'queued')
EXECUTE FUNCTION pending_workflow_only();

CREATE TRIGGER outbox_pending BEFORE UPDATE ON outbox
FOR EACH ROW WHEN (OLD.state IN ('done','failed') OR NEW.tries < OLD.tries OR
  (OLD.state = 'ready' AND NEW.state <> 'leased'))
EXECUTE FUNCTION pending_workflow_only();

CREATE TRIGGER attachment_detach_once BEFORE UPDATE ON attachment
FOR EACH ROW WHEN (OLD.detached OR NOT NEW.detached)
EXECUTE FUNCTION pending_workflow_only();

CREATE FUNCTION pending_on_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  RAISE EXCEPTION 'initial workflow state denied on %', TG_TABLE_NAME
    USING ERRCODE = '23514';
END;
$$;

CREATE TRIGGER draft_initial BEFORE INSERT ON draft
FOR EACH ROW WHEN (NEW.removed OR NEW.event_id IS NOT NULL OR NEW.version <> 1)
EXECUTE FUNCTION pending_on_insert();

CREATE TRIGGER count_initial BEFORE INSERT ON count_session
FOR EACH ROW WHEN (NEW.event_id IS NOT NULL)
EXECUTE FUNCTION pending_on_insert();

CREATE TRIGGER approval_initial BEFORE INSERT ON approval
FOR EACH ROW WHEN (NEW.event_id IS NOT NULL)
EXECUTE FUNCTION pending_on_insert();

CREATE TRIGGER report_initial BEFORE INSERT ON report
FOR EACH ROW WHEN (NEW.state <> 'queued')
EXECUTE FUNCTION pending_on_insert();

CREATE TRIGGER outbox_initial BEFORE INSERT ON outbox
FOR EACH ROW WHEN (NEW.state <> 'ready' OR NEW.tries <> 0)
EXECUTE FUNCTION pending_on_insert();

-- P2R-05: allowlist app privileges. Runtime logins do not own any objects.
ALTER ROLE kufang_app SET search_path TO kufang, public;
ALTER ROLE kufang_worker SET search_path TO kufang, public;
ALTER ROLE kufang_app SET timezone TO 'UTC';
ALTER ROLE kufang_worker SET timezone TO 'UTC';

GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO kufang_app;
GRANT USAGE ON ALL SEQUENCES IN SCHEMA kufang TO kufang_app;
GRANT INSERT ON item, item_code, conversion, lot, lot_revision, tracked_unit,
  event_place, event_line, allocation, holding, stock_delta, damage_use,
  loan, loan_allocation, loan_delta, custody_recovery, serial_presence,
  draft, count_session, count_scope, count_row, opening_revision, approval,
  report, blob, staged_upload, attachment, audit, request_receipt, outbox,
  auth_session, auth_limit, capability TO kufang_app;
GRANT INSERT (kind, effective_at, recorded_at, actor_id, approver_id, original_id,
  reason, note, context, donor_id, declared_value, currency) ON event TO kufang_app;
GRANT UPDATE (auth_rev, enabled) ON account TO kufang_app;
GRANT UPDATE (token_digest) ON auth_session TO kufang_app;  -- required for FOR SHARE
GRANT UPDATE (window_started, attempts) ON auth_limit TO kufang_app;
GRANT UPDATE (phase, live_at, retired, revision) ON place TO kufang_app;
GRANT UPDATE (name, description, category, variant, base_unit, tracking,
  is_set, composition_note, retired, revision) ON item TO kufang_app;
GRANT UPDATE (canonical) ON item_code TO kufang_app;
GRANT UPDATE (factor) ON conversion TO kufang_app;
GRANT UPDATE (qty) ON holding TO kufang_app;
GRANT UPDATE (remaining) ON loan_allocation TO kufang_app;
GRANT UPDATE (input, version, removed, event_id) ON draft TO kufang_app;
GRANT UPDATE (event_id) ON count_session TO kufang_app;
GRANT UPDATE (reviewer_id, event_id) ON approval TO kufang_app;
GRANT UPDATE (detached) ON attachment TO kufang_app;
GRANT DELETE ON auth_session, capability, conversion, serial_presence TO kufang_app;

GRANT SELECT ON place, capability, unit, item, item_code, lot, lot_revision, tracked_unit,
  holding, event, stock_delta, report, blob, attachment, derivative, outbox, outbox_effect
  TO kufang_worker;
GRANT SELECT (id, enabled, auth_rev) ON account TO kufang_worker;
GRANT UPDATE (id) ON account TO kufang_worker;  -- required for FOR SHARE, guarded below
GRANT INSERT ON blob, attachment, derivative, outbox_effect TO kufang_worker;
GRANT UPDATE (snapshot, as_of, row_count, result_digest, state) ON report TO kufang_worker;
GRANT UPDATE (state, tries, run_after, lease_token, lease_until, error_code) ON outbox TO kufang_worker;

CREATE TRIGGER auth_session_identity_immutable BEFORE UPDATE OF token_digest ON auth_session
FOR EACH ROW EXECUTE FUNCTION pending_workflow_only();

CREATE TRIGGER account_identity_immutable BEFORE UPDATE OF id ON account
FOR EACH ROW EXECUTE FUNCTION pending_workflow_only();

-- Row locks on read-only reference tables use advisory guards with an agreed
-- namespace, so no additional UPDATE grants on immutable reference columns.
COMMIT;
