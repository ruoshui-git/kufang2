# Kufang v2 · Draft P3 prototype contract

**Recommendation.** Root review draft. Freeze a single revision for Laravel PHP 13 and Laravel Rust 0.2.0. Both use PostgreSQL 18.7 and the shared schema below on separate databases and private file volumes. Both invoke the same observable commands through HTTP and the shared Inertia client. D-013 governs production framework eligibility. Source evidence and rationale are in [G design](../investigation/G-domain-model.md), [G invariants](../investigation/G-invariants.md), [G verification](../investigation/G-testing-strategy.md) the [requirements baseline](REQUIREMENTS.md) and [D-010–D-014, lines 44–87](DECISIONS.md).

## 1. Shared schema

**Recommendation.** Apply this SQL under a migration owner, then grant app roles only the required DML. Keep schema changes, seeds and replays reproducible. Event, line, allocation, ledger, audit, published review/receipt and historical evidence tables have SELECT/INSERT application privileges. Allow only the specified mutable transitions on master data, drafts, guards, projections, session and job state. No application DELETE on history, no cascade deletes. RLS is optional defense in depth and may not change API outcomes. Ordinary application sessions set database display timezone to UTC. Shared DDL owns the local constraints; the transactional service owns aggregate and cross-table validation listed below. [D-010, lines 44–49](DECISIONS.md), [PostgreSQL 18 constraints](https://www.postgresql.org/docs/18/ddl-constraints.html), [PostgreSQL 18 numeric types](https://www.postgresql.org/docs/18/datatype-numeric.html).

```sql
CREATE EXTENSION IF NOT EXISTS btree_gist;

CREATE DOMAIN quantity AS numeric
  CHECK (VALUE > -1000000000000000 AND VALUE < 1000000000000000
         AND VALUE = trunc(VALUE, 6));
CREATE DOMAIN multiplier AS numeric
  CHECK (VALUE > 0 AND VALUE < 1000000000 AND VALUE = trunc(VALUE, 12));
CREATE DOMAIN sha256 AS text CHECK (VALUE COLLATE "C" ~ '^[a-f0-9]{64}$');

CREATE TABLE account (
  id uuid PRIMARY KEY, login text UNIQUE NOT NULL,
  password_hash text, agent_token_digest sha256 UNIQUE,
  enabled boolean NOT NULL DEFAULT true,
  totp_secret_ciphertext bytea,
  auth_rev bigint NOT NULL DEFAULT 1 CHECK (auth_rev > 0),
  CHECK ((password_hash IS NULL) <> (agent_token_digest IS NULL)),
  CHECK (password_hash IS NOT NULL OR totp_secret_ciphertext IS NULL)
);
CREATE TABLE auth_session (
  token_digest sha256 PRIMARY KEY, account_id uuid NOT NULL REFERENCES account,
  auth_rev bigint NOT NULL, stage text NOT NULL CHECK (stage IN ('second_factor','full')),
  csrf_digest sha256 NOT NULL, expires_at timestamptz NOT NULL
);
CREATE TABLE auth_challenge (
  token_digest sha256 PRIMARY KEY, account_id uuid NOT NULL REFERENCES account,
  kind text NOT NULL CHECK (kind IN ('password_reset','recovery_code')),
  expires_at timestamptz NOT NULL, used_at timestamptz
);
CREATE TABLE auth_limit (
  bucket text PRIMARY KEY, attempts integer NOT NULL CHECK (attempts > 0),
  window_started timestamptz NOT NULL
);
CREATE TABLE totp_used_step (
  account_id uuid REFERENCES account, step bigint, PRIMARY KEY (account_id, step)
);

CREATE TABLE place (
  id uuid PRIMARY KEY, parent_id uuid REFERENCES place, room_id uuid REFERENCES place,
  code text NOT NULL, label text NOT NULL,
  kind text NOT NULL CHECK (kind IN ('temple','area','room','shelf')),
  storable boolean NOT NULL, retired boolean NOT NULL DEFAULT false,
  phase text CHECK (phase IN ('commissioning','live')),
  opened_at timestamptz, live_at timestamptz,
  revision bigint NOT NULL DEFAULT 0 CHECK (revision >= 0),
  UNIQUE NULLS NOT DISTINCT (parent_id, code),
  CHECK ((parent_id IS NULL) = (kind = 'temple')),
  CHECK (parent_id IS DISTINCT FROM id),
  CHECK ((phase IS NOT NULL) = (kind = 'room')),
  CHECK (room_id IS NOT NULL OR NOT storable),
  CHECK ((kind = 'room') = (room_id IS NOT DISTINCT FROM id)),
  CHECK (storable OR opened_at IS NULL),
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
  CHECK (precision <> 'day' OR expiry_first = expiry_last),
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
    'damage','repair','count','opening','reverse','correction','provenance')),
  effective_at timestamptz NOT NULL, recorded_at timestamptz NOT NULL,
  business_date date GENERATED ALWAYS AS
    ((effective_at AT TIME ZONE 'America/New_York')::date) STORED,
  record_tx xid8 NOT NULL DEFAULT pg_current_xact_id(),
  actor_id uuid NOT NULL REFERENCES account, approver_id uuid REFERENCES account,
  original_id bigint REFERENCES event, reason text, note text, context jsonb NOT NULL DEFAULT '{}',
  donor_id uuid REFERENCES donor, declared_value quantity, currency text,
  CHECK (isfinite(effective_at) AND isfinite(recorded_at) AND effective_at <= recorded_at),
  CHECK (approver_id IS DISTINCT FROM actor_id),
  CHECK ((kind IN ('reverse','correction','provenance')) = (original_id IS NOT NULL)),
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
  debit_id bigint REFERENCES stock_delta, arrival_id bigint REFERENCES stock_delta,
  qty quantity NOT NULL CHECK (qty <> 0),
  PRIMARY KEY (debit_id, arrival_id)
);

CREATE TABLE loan (
  checkout_id bigint PRIMARY KEY REFERENCES event,
  member_id uuid NOT NULL REFERENCES member, due_on date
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
  outcome text NOT NULL CHECK (outcome IN ('checkout','returned','damaged','lost','reverse')),
  qty quantity NOT NULL CHECK (qty <> 0),
  PRIMARY KEY (event_id, line_no, allocation_no),
  FOREIGN KEY (event_id, line_no, allocation_no) REFERENCES allocation
);
CREATE INDEX loan_delta_replay ON loan_delta (loan_allocation_id, event_id);
CREATE INDEX open_loan_by_place ON loan_allocation (source_place_id) WHERE remaining > 0;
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
  observed_at timestamptz NOT NULL, reviewed_at timestamptz NOT NULL,
  review_snapshot pg_snapshot NOT NULL,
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
  group_id uuid NOT NULL, basis_revision bigint NOT NULL, before_rows jsonb NOT NULL, target_rows jsonb NOT NULL
);
CREATE INDEX opening_history ON opening_revision (room_id, event_id);
CREATE INDEX opening_by_group ON opening_revision (group_id, event_id);

CREATE TABLE approval (
  id uuid PRIMARY KEY, proposer_id uuid NOT NULL REFERENCES account,
  reviewer_id uuid REFERENCES account, command text NOT NULL, input jsonb NOT NULL,
  input_digest sha256 NOT NULL, basis jsonb NOT NULL,
  basis_digest sha256 NOT NULL, event_id bigint UNIQUE REFERENCES event,
  CHECK (reviewer_id IS DISTINCT FROM proposer_id),
  CHECK ((reviewer_id IS NULL) = (event_id IS NULL))
);
CREATE TABLE import_plan (
  id uuid PRIMARY KEY, source text NOT NULL, package text NOT NULL, version text NOT NULL,
  agent_id uuid NOT NULL REFERENCES account, source_revision text NOT NULL,
  payload jsonb NOT NULL, payload_digest sha256 NOT NULL, basis jsonb NOT NULL,
  basis_digest sha256 NOT NULL, UNIQUE (source, package, version)
);
CREATE TABLE import_review (
  plan_id uuid PRIMARY KEY REFERENCES import_plan, reviewer_id uuid NOT NULL REFERENCES account,
  reviewed_at timestamptz NOT NULL
);
CREATE TABLE import_result (
  plan_id uuid PRIMARY KEY REFERENCES import_review, agent_id uuid NOT NULL REFERENCES account,
  result jsonb NOT NULL, committed_at timestamptz NOT NULL
);
CREATE TABLE import_event (
  plan_id uuid REFERENCES import_result, event_id bigint UNIQUE REFERENCES event,
  PRIMARY KEY (plan_id, event_id)
);

CREATE TABLE report (
  id uuid PRIMARY KEY, actor_id uuid NOT NULL REFERENCES account, query jsonb NOT NULL,
  scope uuid[] NOT NULL, snapshot pg_snapshot,
  state text NOT NULL CHECK (state IN ('queued','ready','failed')),
  CHECK (state <> 'ready' OR snapshot IS NOT NULL)
);
CREATE TABLE blob (
  digest sha256 PRIMARY KEY, byte_length bigint NOT NULL CHECK (byte_length > 0),
  media_type text NOT NULL, created_at timestamptz NOT NULL
);
CREATE TABLE staged_upload (
  id uuid PRIMARY KEY, actor_id uuid NOT NULL REFERENCES account,
  digest sha256 NOT NULL REFERENCES blob, expires_at timestamptz NOT NULL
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
  actor_id uuid REFERENCES account, at timestamptz NOT NULL,
  object_type text NOT NULL, object_key text NOT NULL, action text NOT NULL,
  event_id bigint REFERENCES event, evidence jsonb NOT NULL
);
CREATE UNIQUE INDEX audit_post_once ON audit (event_id) WHERE action = 'post';
CREATE TABLE request_receipt (
  actor_id uuid REFERENCES account, command text, request_key uuid,
  digest sha256 NOT NULL, targets jsonb NOT NULL, response jsonb, http_status smallint,
  PRIMARY KEY (actor_id, command, request_key),
  CHECK ((response IS NULL) = (http_status IS NULL)),
  CHECK (http_status IS NULL OR http_status IN (200,201,202))
);
CREATE TABLE outbox (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  topic text NOT NULL, schema_version smallint NOT NULL CHECK (schema_version > 0),
  effect_key text NOT NULL, event_id bigint REFERENCES event, report_id uuid REFERENCES report,
  actor_id uuid NOT NULL REFERENCES account, payload jsonb NOT NULL,
  state text NOT NULL CHECK (state IN ('ready','leased','done','failed')),
  tries integer NOT NULL DEFAULT 0 CHECK (tries >= 0), run_after timestamptz NOT NULL,
  lease_token uuid, lease_until timestamptz,
  UNIQUE (topic, effect_key),
  CHECK ((state = 'leased') = (lease_token IS NOT NULL AND lease_until IS NOT NULL))
);
CREATE INDEX outbox_claim ON outbox (run_after, id) WHERE state IN ('ready','leased');
CREATE TABLE outbox_effect (
  outbox_id bigint PRIMARY KEY REFERENCES outbox,
  completed_at timestamptz NOT NULL, outcome jsonb NOT NULL
);
```

**Recommendation.** The exclusion range represents the half-open interval of effective serial custody, physical or on loan. Service derives its bounds from `extract(epoch FROM effective_at) * 1000000 * 10000000000000000000 + event_id` in exact numeric. A release/terminal event closes the range. Replace the affected serial's derived interval rows from the effective event fold under the serial lock, then insert non-overlapping intervals. Zero outgoing/current physical positions before inserting positive projections on the other side of a serial transfer. Holding identity columns stay immutable. `event.record_tx` supports snapshot-based forensic comparison within an instance using top-level transaction IDs. It is neither a backup watermark nor a portable ID. [G INV-03/10](../investigation/G-invariants.md), [PostgreSQL 18 snapshot functions](https://www.postgresql.org/docs/18/functions-info.html).

## 2. Transaction and policy rules

**Recommendation.** Inventory writes run at READ COMMITTED with explicit guards. Resolve IDs tentatively, then acquire resources in the global order in [G invariants](../investigation/G-invariants.md). Re-resolve authorized scope and inputs after locks. Where discovery finds additional resources, abort and restart with the entire ordered set. Reserve request receipt in the transaction, serialize competing claims on its PK and persist response before commit. Rollback cleans reservations. Validate and aggregate event changes per holding and loan allocation before writes, check current and all affected effective prefixes, then update the projections, history, audit and required outbox/apply receipts in that transaction. Validate gross outbound quantity from pre-event state as well as resulting net. For a multi-event import validate each constituent command against the prior commands in the same transaction. Whole commands retry on SQLSTATE 40001 or 40P01 up to two times while time remains, using the same canonical request and key. Map exhaustion or lock timeout to `RETRYABLE`. Never infer failure from loss of commit acknowledgement. [G-ADV ADV-01–06/26/28/30](../investigation/G-adversarial-catalogue.md), [PostgreSQL 18 explicit locking](https://www.postgresql.org/docs/18/explicit-locking.html).

**Recommendation.** Every affected storage place supplies its active, storable ancestry, and live room for ordinary operations. Physical scopes also include loan origins and receiving places. Recheck stock, serials and open obligations under guards before retirement. Capabilities resolve by closest ancestor, with global default and missing grant denied. Check every endpoint. Any denied endpoint denies the command. Any approval-mode endpoint requires a proposal with all endpoints, an authorized distinct approver with direct approval grant, and unchanged reviewed basis. Record the original actor and the approving actor. Lock principal rows in share mode on execution; disabling or changing grants acquires update locks on those rows. Repeatable-read reports scope before aggregation, capture their exact authorized leaf set, and recheck that full set at delivery. Record visibility uses all endpoints. Return 404 for missing/hidden references and 403 for an action denied on visible references. [D-009/011, lines 40–42, 51–64](DECISIONS.md), [G-ADV ADV-18–21/27](../investigation/G-adversarial-catalogue.md).

**Recommendation.** For an ordinary event with `effectiveAt=null`, set the effective instant to server record time under the guards. Explicit earlier instants require direct `backdate` across all affected scopes. A stock event may never precede the latest confirmed count in effective order of any affected storable place, including a matching count. A tied instant with a later event ID sorts after the count. A count preview with server-assigned observation time can confirm without a second backdate grant if its bound scope/revisions are unchanged. An explicit historical observation requires the backdate grant. For a standard reversal, reject if the original event order precedes any later confirmed affected count. Link a separately authorized adjustment strictly after the count in effect order for an actual difference. Provenance-only correction links to the count/opening that already reflected a previously unrecorded receipt, with no quantity event for that receipt. Store full signed changes for physical and obligation effects. Exactly reverse frozen amounts, including settlement outcomes and damaged-source uses; check live dependents and prefixes. If a corrected posting is replaced, link the new command to the correction in event context and require normal validation. [D-011, lines 58–62](DECISIONS.md), [G-ADV ADV-07/08/23/28](../investigation/G-adversarial-catalogue.md).

**Recommendation.** Physical fit stock supplies ordinary issues and loans. Disposal can use damaged or fit stock with `dispose`. A damage or repair event is a paired condition move. When consuming damaged stock name its original positive damaged delta IDs and exact portions. Retain consumption lineage and reverse it with opposite `damage_use.qty`. For a settlement verify member, loan allocation, optional explicit lot/unit supplied by the caller and chronological order, then decrement the original outstanding. A compensated checkout has no live allocation to settle. A replacement uses new allocation IDs. `returned` credits fit stock, `damaged` credits damaged stock and `lost` has no stock credit. A serial that returns to active stock after a terminal event does so via an authorized reversal or linked correction with a verified identity. A new stock position from a count is allowed for a previously unused serial; finding an already-active serial elsewhere calls for an authorized move and fresh count. [G-ADV ADV-08–12/26](../investigation/G-adversarial-catalogue.md), [P1R1-03/17](REVIEW_FINDINGS.md).

**Recommendation.** Keep complete observations and review data. For a count preview include all chosen storable places even when empty, per-place revisions, all nonzero baseline rows, and any explicit new rows. Observations identify exact holdings and serials; missing from input is blank. Resolve scope on confirm, reject changed coverage or revision and reject any historical prefix violation. Confirm with a zero-delta event if all observed rows match. Require at least one observed row, including explicit zero for an empty observed position. For openings, commission per room and lock the whole room. Retain per-leaf opening instants, assigning the supplied batch instant at the first nonempty opening. After the first opening, an empty target preserves that instant as evidence. Record one opening group and before/after rows per changed or explicitly reviewed room. Group deltas into one event per effective instant in the same transaction under one `opening_revision.group_id` with the same before/after review. An explicitly reviewed wholly empty room with no anchors can record zero effects at the supplied batch instant and gains no leaf anchor. Count events cover every selected leaf. Opening events include all leaves whose opening is being reviewed or posted at that event's instant. Refuse new replacements after go-live, even if the target equals current quantities. [D-011, lines 58–64](DECISIONS.md), Uploads `docs/package-format.md:91–98`, [P1R1-06/14](REVIEW_FINDINGS.md).

**Recommendation.** Before publishing an attachment, stream to a private staging file, enforce type/size/digest, sync bytes, rename to the content-addressed path on the same filesystem and sync its directory. Store `blob` and actor-owned staging receipt after bytes are durable. Check staged ownership or named reviewed evidence and byte integrity before committing visible required associations and stock. Hash durable originals again in restore verification. Retries can leave an unassociated file after a crash. Collect only unreferenced files outside the approved backup/media retention horizon, using the same per-digest guard as association and publication. Default authorizers reject detached or inaccessible associations with no blob existence details. [D-014, lines 80–83](DECISIONS.md), [G-ADV ADV-15–20](../investigation/G-adversarial-catalogue.md), [H, lines 35–56](../investigation/H-infrastructure.md).

**Recommendation.** Outbox topics `thumbnail` and `holdings_csv` have versioned payloads and stable logical effect keys (`originalDigest:profile` and report ID). Claim eligible work by `FOR UPDATE SKIP LOCKED`, lease and commit before processing. Use a 60 s renewable lease and fence publication with the current lease token. Produce bytes before publishing metadata, then publish effect, artifact reference and terminal state atomically. A redelivery of a recorded effect republishes no effect. Transient errors retry with bounded backoff (1, 2, 4, 8 seconds, then failed with reason). Incompatible payloads remain durably failed or parked until a compatible worker or forward repair can handle them. Only an authorized report requester can see its status and download. Recheck the captured report scope at generation, in a fresh guarded transaction at publication, and at download. Discard an artifact before publication if the captured scope was revoked. Report CSV quotes cells and neutralizes formula-triggering staff text. [D-010, line 46](DECISIONS.md), [P1R1-13 and P1R2-04/08/09](REVIEW_FINDINGS.md).

## 3. HTTP interface

**Recommendation.** Base path `/api/v1`. JSON envelopes are `{"data":T}` on success and `{"error":{"code":string,"field":string|null}}` on failure, with a JSON Pointer for a known invalid field. Content type is JSON except media bytes and generated CSV. Below, object properties are exactly the listed fields. `?` means optional, `|` a union and `[]` an array. Unknown properties and repeated JSON object keys fail validation. IDs are lowercase UUID strings, `E` is a positive bigint event ID encoded as a decimal string. Versions are positive int32 JSON integers on the wire. Quantity and factor are decimal strings, plain notation with at most six and twelve fractional digits respectively after dropping insignificant trailing zeros. Return minimal decimal text, including `"0"`. Limit transmitted instant precision to microseconds, normalize explicit RFC 3339 timestamps to UTC, and accept date-only fields as ISO calendar dates. An omitted or null effective instant means server time. UI site-time fields submit an RFC 3339 instant after the site zone/offset validation in G. Non-null times in the future fail. Return exact event ordering and business date. [D-010, line 47](DECISIONS.md), [P1R1-05/07/15 and P1R2-03](REVIEW_FINDINGS.md).

**Recommendation.** Except authentication and import endpoints, mutations require UUID `Idempotency-Key`. Hash RFC 8785 canonical JSON over `{contractVersion:1,command,target,input}` after validation and normalization, including path IDs, expected versions, note, approvals and every other semantic field. Normalize documented default/nullable fields as equivalent, lowercase UUIDs, canonicalize decimal text and timestamps, and sort only declared unordered sets (place IDs, aliases, explicit scope maps) by byte order. Preserve ordered business rows. Omitted server time remains null in the digest. Retain successful receipts with their data. Replay exact original authorized status/body and set `Idempotency-Replayed: true`. Recheck read scope first so access to a prior result or its existence cannot be inferred from an error. A receipt with a different payload gives `KEY_CONFLICT`. Failed validations roll back and do not claim the key. No attempt telemetry or request audit on a successful import replay; HTTP access logging is external to business state. [P1R1-15](REVIEW_FINDINGS.md), [G-ADV ADV-01/02/15/21](../investigation/G-adversarial-catalogue.md), [RFC 8785](https://www.rfc-editor.org/info/rfc8785/).

**Recommendation.** Error precedence after parse and auth is current visibility, key/version identity, permissions/approval, scope or phase and time, then business validation in listed line order. Where independent defects coexist, test one at a time unless precedence is the case under test. Errors and statuses are fixed below. Uncaught failures expose no private diagnostics. [G-ADV ADV-06/18/29](../investigation/G-adversarial-catalogue.md).

| HTTP | Machine code |
| --- | --- |
| 400 / 413 / 415 | `BAD_JSON` / `LIMIT` / `UNSUPPORTED_MEDIA` |
| 401 / 403 / 404 | `UNAUTHENTICATED` (also invalid login and factor) / `FORBIDDEN` or `CSRF` / `NOT_FOUND` |
| 409 | `KEY_CONFLICT`, `STALE_VERSION`, `REVIEW_REQUIRED`, `APPROVAL_REQUIRED`, `COUNT_BOUNDARY`, `ROOM_PHASE`, `PLACE_INELIGIBLE`, `REFERENCE_IN_USE`, `IDENTITY_CONFLICT`, `INSUFFICIENT_STOCK`, `NEGATIVE_PREFIX`, `LOAN_CHRONOLOGY`, `LOAN_REMAINDER`, `DEPENDENCY`, `ALREADY_COMPENSATED`, `EXPIRED_CONFIRMATION_REQUIRED`, `FILE_REQUIRED`, `FILE_PENDING` |
| 422 / 429 / 503 | `INVALID_FIELD`, `UNREPRESENTABLE_QTY`, `ALLOCATION_MISMATCH`, `INVALID_TIME` / `THROTTLED` / `RETRYABLE` |

### Authentication and authorizers

**Recommendation.** Authenticated browser requests use a server-side session and a Secure, HttpOnly, SameSite=Lax cookie. Login rotates the token; TOTP promotes a short-lived restricted session and rotates it again. Require current CSRF token on browser mutations except session creation, which requires same-origin Origin and JSON. Logout, reset or account disable invalidates the relevant sessions. Check current actor/account, grants and session revision on every request. Agent scoped bearer token has a stored digest and can only use upload, import and authorized verify reads. Rate limit login by login name and source network bucket, factor attempts by account, and password reset by both. Prototype limit is ten failures in a rolling minute, 429 with Retry-After when exhausted. TOTP uses 30-second steps with ±1 window and atomic step reuse rejection. Recovery codes are single-use and reset tokens are expiring with indistinguishable request results. Use an isolated mail capture and synthetic two-factor accounts. WebAuthn can use virtual authenticator evidence as an optional spike subject to the root decision in §7. [D-007 and D-013, lines 32–34, 75–78](DECISIONS.md), [P1R1-11 and P1R2-01/05](REVIEW_FINDINGS.md).

| Endpoint | Request → response |
| --- | --- |
| POST /session | `{login,password}` → 200 `{stage:"full"\|"second_factor",csrfToken}` |
| GET /session | → 200 `{stage,csrfToken}` for valid cookie |
| POST /session/factor | `{totp}` or `{recoveryCode}` → 200 `{stage:"full",csrfToken}` |
| DELETE /session | → 200 `{signedOut:true}` |
| POST /password/reset-request | `{login}` → 202 `{received:true}` |
| POST /password/reset | `{token,password}` → 200 `{reset:true}`; require login and existing TOTP again |

**Recommendation.** Test user/admin permissions by seed and a focused `PUT /admin/grants` endpoint using `{accountId,grants:[{name,placeId:ID|null,mode:"deny"|"direct"|"approval"}]}` → 200 `{accountId,grants}`. Replace the complete set under that account's authorization lock. `placeId=null` is global. Define `read,receipt,issue,dispose,transfer,lend,settle,damage,repair,count,correct,backdate,commission,retire_place,approve,report,attach,import_apply,import_review` as scoped grants. Authenticated actors also require `catalog_read` for catalog access and `catalog_write` for catalog changes. Use global-only `manage_grants` for the admin endpoint. Authorize referenced donor/member data only with its relevant read or operation grant. Return generic denied results for all other routes. [D-011, lines 55, 61–63 and D-012, line 72](DECISIONS.md), [P1R1-09](REVIEW_FINDINGS.md).

### Inventory resources and commands

**Recommendation.** Shared wire types follow. A route returning 201 `Posted` also exposes `GET /events/{E}` as 200 `Posted` subject to whole-document read scope. The test probes compare SQL independently for full ledger effects. Unless noted, nullable wire values may be omitted on input and are returned explicitly when part of a response schema. [G INV-01–17](../investigation/G-invariants.md).

```text
Allocation = {lotId:ID|null, unitId:ID|null, qty:Decimal}
Line = {itemId:ID, entryUnit:string, qty:Decimal, allocations:Allocation[]}
At = {effectiveAt:Instant|null, note?:string|null}
Evidence = {uploadId:ID, filename:string, required:boolean}
Receipt = At + {donorId?:ID|null, declared?:{amount:Decimal,currency:string}|null,
                lines:(Line+{to:ID})[], evidence?:Evidence[]}
Issue = At + {purpose:"distribution"|"dispose"|"loss",
              lines:(Line+{from:ID,condition:"fit"|"damaged",
                          confirmExpired?:boolean,damageFrom?:{deltaId:E,qty:Decimal}[]})[]}
Transfer = At + {lines:(Line+{from:ID,to:ID,condition:"fit"|"damaged",
                          damageFrom?:{deltaId:E,qty:Decimal}[]})[]}
Checkout = At + {memberId:ID,dueOn?:Date|null,
                 lines:(Line+{from:ID,confirmExpired?:boolean,loanAllocationIds:ID[]})[]}
Settlement = At + {lines:{loanAllocationId:ID,memberId:ID,qty:Decimal,
                         lotId:ID|null,unitId:ID|null,
                         outcome:"returned"|"damaged"|"lost",to:ID|null}[]}
ConditionMove = At + {lines:(Line+{from:ID,to:ID,damageFrom?:{deltaId:E,qty:Decimal}[]})[]}
Correction = At + {reason:string, mode:"reverse"|"adjust"|"provenance",
                   adjustments?:{key:HoldingKey,delta:Decimal}[]}
HoldingKey = {placeId:ID,itemId:ID,lotId:ID|null,unitId:ID|null,
              condition:"fit"|"damaged"}
Posted = {eventId:E, kind:string, effectiveAt:Instant, recordedAt:Instant,
          businessDate:Date, lineCount:integer, placeIds:ID[], originalId:E|null,
          loanAllocationIds:ID[], attachmentIds:ID[]}
Item = {id:ID, code:string, aliases:string[], name:string, description:string,
        category:string|null, variant:string|null, baseUnit:string,
        tracking:"none"|"lot"|"serial", isSet:boolean, compositionNote:string|null,
        conversions:{entryUnit:string,factor:Decimal}[], retired:boolean}
Lot = {id:ID,itemId:ID,code:string,manufacturedOn:Date|null,
       precision:"day"|"month"|"range"|"unknown",first:Date|null,last:Date|null,
       sourceNote:string|null}
Unit = {id:ID,itemId:ID,assetTag:string,manufacturerSerial:string|null}
CountInput = {placeIds:ID[], observedAt:Instant|null,
              observations:{key:HoldingKey,qty:Decimal,reason?:string|null}[]}
CountReview = {id:ID,reviewDigest:string,observedAt:Instant,
               rows:{key:HoldingKey,baseline:Decimal,observed:Decimal|null}[]}
Opening = {roomId:ID,expectedRevision:integer,firstEffectiveAt:Instant,
           observedAt?:Instant|null, targets:{key:HoldingKey,qty:Decimal}[]}
OpeningResult = {roomId:ID, revision:integer,eventIds:E[]}
PageRow = HoldingKey + {holdingId:E,qty:Decimal,baseUnit:string,itemCode:string,
                        itemName:string,expiry:"none"|"valid"|"expired"|"uncertain"|"unknown"}
```

| Endpoint | Input → response |
| --- | --- |
| POST /items | `Item` excluding `retired` (default false) → 201 `Item+{version}` |
| PUT /items/{id} | `Item` excluding `id` plus `expectedVersion` → 200 `Item+{version}` |
| GET /items/{id} | → 200 `Item+{version}` |
| GET /scan?code= | → 200 `{type:"item"\|"unit",id:ID,itemId:ID}` after scope check, 409 `IDENTITY_CONFLICT` on ambiguity |
| POST /lots | `Lot` → 201 `Lot+{version}` |
| PUT /lots/{id} | `Lot` excluding `id,itemId,code` plus `expectedVersion` → 200 `Lot+{version}` |
| POST /units/tracked | `Unit` → 201 `Unit` |
| GET /places/{id} | → 200 `{id,parentId:ID\|null,roomId:ID\|null,code,label,kind,storable,retired,phase:"commissioning"\|"live"\|null,revision,openedAt:Instant\|null,liveAt:Instant\|null}` |
| POST /places/{id}/retire | `{expectedRevision:integer}` → 200 `{id,revision,retired:true}` |
| POST /receipts, /issues, /transfers | `Receipt`, `Issue`, `Transfer` respectively → 201 `Posted` |
| POST /loans, /settlements | `Checkout`, `Settlement` respectively → 201 `Posted` |
| GET /loans/{E} | → 200 `{checkoutId:E,memberId:ID,dueOn:Date\|null,allocations:{id:ID,origin:ID,itemId:ID,lotId:ID\|null,unitId:ID\|null,lent:Decimal,remaining:Decimal}[]}` |
| POST /damage, /repairs | `ConditionMove` → 201 `Posted` |
| POST /events/{E}/corrections | `Correction` → 201 `Posted`. `adjust` requires nonzero signed reviewed physical deltas; use `reverse` for exact inverse and `provenance` for no effect. |
| POST /counts | `CountInput+{id:ID}` → 201 `CountReview` |
| POST /counts/{id}/confirm | `{reviewDigest}` → 201 `Posted` |
| POST /openings/replace | `Opening` → 201 `OpeningResult` |
| POST /rooms/{id}/go-live | `{expectedRevision:integer}` → 200 `{id,revision,phase:"live",liveAt:Instant}` |
| GET /balances?itemId=&placeId=&asOf= | `itemId,placeId` required, latter includes descendants; optional effective instant inclusive → 200 `{itemId,baseUnit,fit:Decimal,damaged:Decimal,onHand:Decimal,outstanding:Decimal,accounted:Decimal}` |
| GET /holdings?... | Optional `placeId,itemId,lotId,unitId,condition,expiry,q,asOf,cursor,limit` → 200 `{rows:PageRow[],nextCursor:string\|null}` |

**Recommendation.** Checkout allocation IDs are generated by the caller, one per quantity allocation in the same order. No duplicate allocation identity within a line. Untracked lines have one null/null allocation, lot lines use lot only, serial lines use unit only. Movement lines use ordinary entry unit conversions. Settlement, count, correction adjustments and opening quantities are in base units. Scope `adjust` to the reference's affected places; use a normal authorized event and recorded investigation link for movements outside them. Use the contemporary lot revision at validation and persist it. On item edit add new aliases and demote a former canonical code to alias without reassignment; omitted existing aliases remain reserved. Return aliases byte-sorted. Retire a referenced Item only at zero physical and borrower quantity, and freeze its base unit and tracking upon first posting. On a lot edit add a new revision, with month precision requiring the first and last days of that month. Canonical scan lookup uses a stable item code or asset tag after scope filtering. The latest bound applies to expiry, inclusive, using effective site date. Reject distribution/checkout of known expired stock without confirmation, allow disposal and flag expired arrivals. Track lot and unit IDs through paired movements. Damage-origin lineage follows damaged-stock transfers across places by consuming the original arrival quantities and treating the destination credits as new arrivals. [D-011, lines 56–63](DECISIONS.md), [RN-02](../investigation/ROOT-NOTES.md), [G-ADV ADV-09–13/26–28](../investigation/G-adversarial-catalogue.md).

**Recommendation.** Maximum 1,000 command lines and 5,000 allocations per event, 16 MiB JSON body and 16 MiB per image and 50 megapixels after decoding. Canonical upload input is the declared digest and validated media type, with the digest verified against the streamed bytes before publishing any new mapping. Target/observation sets must have distinct holding keys. Query names are case-sensitive; text search `q` matches item name or code case-insensitively as a literal substring. Browse yields positive physical rows scoped before filtering. Order by place UUID, item UUID, condition (byte order), nulls-first lot then unit UUID, and holding ID. Cursor stores the last full tuple and the normalized filter digest. Validate against current filters and actor. Default limit 50, range 1–200. Each page is a fresh coherent snapshot. `asOf` uses the effective fold, including loan effects in balance queries. Use one repeatable-read snapshot for reports, their row totals and artifacts. Capture the count preview baseline and its PostgreSQL snapshot in the same repeatable-read transaction and record that snapshot with the reviewed rows. Keep filters, scope and snapshot in report metadata. [B requirements, lines 87–97](../investigation/B-requirements.md), [D-009](DECISIONS.md), [G-ADV ADV-14/20/23/30](../investigation/G-adversarial-catalogue.md).

### Drafts, approval and release of background work

| Endpoint | Request → response |
| --- | --- |
| POST /drafts | `{id:ID,kind:"receipt"\|"issue"\|"transfer",input:Receipt\|Issue\|Transfer}` → 201 `{id,kind,input,version,status:"draft"}` |
| GET /drafts/{id} | → 200 `{id,kind,input,version,status:"draft"\|"posted",eventId:E\|null}` |
| PUT /drafts/{id} | `{expectedVersion,input}` → 200 `{id,kind,input,version,status:"draft"}` |
| DELETE /drafts/{id} | `{expectedVersion}` → 200 `{id,removed:true}` |
| POST /drafts/{id}/confirm | `{expectedVersion}` → 201 `Posted` |
| POST /drafts/{id}/queue | `{expectedVersion}` → 202 `{jobId:E,status:"queued"}` |
| POST /approvals | `{id:ID,command:"dispose",input:Issue}` → 201 `{id,basisDigest,status:"pending"}` |
| GET /approvals/{id} | → 200 `{id,command:"dispose",input:Issue,basisDigest,status:"pending"\|"approved",eventId:E\|null}` |
| POST /approvals/{id}/approve | `{basisDigest}` → 201 `Posted` |
| POST /uploads | Raw JPEG or PNG with `X-Content-Sha256` → 201 `{uploadId:ID,digest:string,bytes:integer}` |
| GET /attachments/{id}/original | → 200 bytes by parent authorization |
| GET /attachments/{id}/thumbnail | → 200 bytes, or 409 `FILE_PENDING` for a visible original with pending derivative |
| POST /reports | `{filters:HoldingsFilter}` → 202 `{id:ID,status:"queued"}` |
| GET /reports/{id} | → 200 `{id,status:"queued"\|"ready"\|"failed",attachmentId:ID\|null}` |
| GET /jobs/{E} | → 200 `{id,status:"ready"\|"leased"\|"done"\|"failed",eventId:E\|null,errorCode:string\|null}` for own job and its authorized scope |

**Recommendation.** `HoldingsFilter` is the /holdings query fields excluding pagination. Filter and authorize report rows using the captured authorized leaf set and current policy. Emit UTF-8 CSV columns `placeId,itemId,lotId,unitId,condition,qty,baseUnit,itemCode,itemName,expiry` in browse ordering. Use the same file authorization for report output. The thumbnail profile fits into 256×256 pixels without upscaling, preserves aspect and uses JPEG for JPEG, PNG for PNG. Compare decoded dimensions and original digests across stacks. Byte parity for derivatives is optional. A queued draft uses the outbox topic `draft_post`, payload `{draftId,expectedVersion,requestKey}`, stable key `draftId:expectedVersion` and an internal replay receipt. It reacquires the current authorization and draft version and finishes through the same posting service; a permanent denial sets terminal failed and leaves business state unchanged. `Idempotency-Key` of the queue request is the posting key under the separate internal command namespace. Approval requests never skip ordinary validation. For the prototype, configure exactly the `dispose` capability in approval mode for one account; approval scope resolves through `approve` and requires visibility of the entire proposal. [P1R1-12/13/16 and P1R2-04/05](REVIEW_FINDINGS.md), [G-ADV ADV-19–21/29](../investigation/G-adversarial-catalogue.md).

### Reviewed agent intake

**Verified.** The private Uploads workflow pins a source snapshot, builds a reviewed package, reviews unchanged and changed parts explicitly, plans against current state, applies, replays for zero writes and verifies. In initial-count stock mode it targets complete rooms and uses their existing opening timestamps. D-012/D-014 adopt the agent API workflow and authoritative current Uploads data. Uploads `docs/workflow.md:20–36,70–126,128–155`, `docs/package-format.md:91–103`, [D-012 line 71 and D-014 line 84](DECISIONS.md).

**Recommendation.** One protocol translates the reviewed package. Each version is immutable. Allow at most 1,000 total movement/target rows per plan and one opening action per room. Apply all actions in listed order in one transaction. Package identity is `(source,package,version)`. The actor binds plan ownership. `Idempotency-Key` on import routes is optional transport correlation; package identity and endpoint phase are the durable retry identity. This permits a fresh transport key on an authorized replay without a new receipt. For imported client UUIDs bind namespaced provenances to the source mapping in the stored manifest. Do not accept new references that collide. Treat each reviewed item attachment and required event evidence reference in the plan as required bytes for first apply. Basis is collected by the server from all affected item/lot revisions, matching identities or expected absence, room/leaf revisions, phase, referenced stock and staged evidence. Inputs may explicitly bind reviewed before quantities and revisions; an inconsistency fails review. The API reviewer approves exactly the preserved source mapping and server-derived basis after package review. The agent cannot self-approve. [P1R1-14/15](REVIEW_FINDINGS.md), [G-ADV ADV-15/25/30](../investigation/G-adversarial-catalogue.md).

```text
Package = {id:ID, source:string, package:string, version:string, sourceRevision:string,
           mappings:{collectionRef:string,entryRef:string,itemId:ID|null,placeId:ID|null,
                     disposition:"imported"|"photo_supplement"|"excluded"|"pending"|"deferred",
                     observedAt?:Instant|null, evidenceDigests:string[]}[],
           actions:ImportAction[]}
ImportAction = {kind:"item_create",input:Item without retired}
             | {kind:"item_edit",input:Item+{expectedVersion:integer}}
             | {kind:"lot_create",input:Lot} | {kind:"tracked_unit_create",input:Unit}
             | {kind:"opening",input:Opening}
             | {kind:"receipt",input:Receipt} | {kind:"issue",input:Issue}
             | {kind:"transfer",input:Transfer} | {kind:"count",input:CountInput+{id:ID}}
             | {kind:"item_attachment",input:{id:ID,itemId:ID,placeId:ID|null,
                                             digest:string,uploadId:ID,filename:string,
                                             role:"gallery"|"cover"}}
RoomBasis = {id:ID,revision:integer,phase:"commissioning"|"live"}
ReviewBasis = {rooms:RoomBasis[], leaves:{id:ID,revision:integer}[],
               items:{id:ID,version:integer|null}[], lots:{id:ID,version:integer|null}[],
               holdings:{key:HoldingKey,qty:Decimal}[],
               uploads:{id:ID,digest:string}[]}
PlanResult = {id:ID,payloadDigest:string,basisDigest:string,status:"planned"|"reviewed",
              roomBasis:RoomBasis[]}
ImportResult = {id:ID,status:"applied",eventIds:E[],itemIds:ID[],attachmentIds:ID[],
                roomResults:OpeningResult[]}
```

| Endpoint | Request → response |
| --- | --- |
| POST /import/preview | `Package` → 200 `{payloadDigest,basisDigest,basis:ReviewBasis}`. Read-only computation, no package reservation or inventory effect. |
| POST /import/plans | `{package:Package,basisDigest}` → 201 `PlanResult` after rechecking the preview digest. Authorized exact replay returns the original plan outcome and writes zero. |
| GET /import/plans/{id} | → 200 `PlanResult+{package:Package,basis:ReviewBasis}` for the owning agent or authorized reviewer |
| POST /import/plans/{id}/review | `{payloadDigest,basisDigest}` → 200 `{id,status:"reviewed"}` |
| POST /import/plans/{id}/apply | Original `Package` → 201 `ImportResult` |
| GET /import/plans/{id}/result | → 200 `ImportResult` on completed plan |

**Recommendation.** On apply, match payload digest and plan ownership/authorized scope before looking up existing committed result. For an applied plan, return the same result and replay header before checking room phase, upload expiry or live revisions. Before first apply validate identical approved basis under locks and all underlying writes with active permissions; refuse stale review. Files named as required in the review must be durable and become visible atomically in the import transaction. Report derived thumbnail state independently. An `opening` plan uses the commissioning path. A live `count` action applies and confirms its reviewed observation against the plan basis through the shared count service. Apply rolls back on the first error. Verify holdings and source mappings as a consumer using scoped reads and the durable outcome listing. [D-011, lines 58–64 and D-012, line 71](DECISIONS.md), [G-ADV ADV-15/16/25/30](../investigation/G-adversarial-catalogue.md).

**Recommendation.** One shared Vue/Inertia client covers login/TOTP, holdings browse, receipt/transfer review, loan checkout/settlement and count review/stale recovery. Pages use the same scoped command/read services as JSON. Test first visit, partial reload, validation return, version mismatch and access revoked in-flight or during browser-back navigation. Use private no-store responses for sensitive props and avoid showing stale privileged props after revocation. Mobile browser fixtures cover the same core paths; physical iPhone photo picker testing is a release gate under D-012. [D-012, lines 67–73](DECISIONS.md), [P1R2-05](REVIEW_FINDINGS.md).

## 4. Deterministic seeds

**Recommendation.** Freeze generator version 1 and UTC test clock at 2026-10-15T16:00:00Z. Create IDs with UUIDv5 under namespace `c30b4773-620c-5485-95a8-65e7fefdbc04` from UTF-8 paths `cohort/{zeroBasedCohort}/{entity}/{zeroBasedIndex}`. Use independent paths for workload-only data. Use synthetic labels, people, media and provenance, and persist the generator hash, seed and resulting table counts. Seed dates are test data. The scale models aggregate production dimensions. [RN-03, lines 15–18](../investigation/ROOT-NOTES.md), [D-004 and D-009, lines 17–20, 40–42](DECISIONS.md).

| Per cohort | 1× | 10× | 100× |
| --- | ---: | ---: | ---: |
| Item catalog (whole-number item first, pounds last) | 559 (551 + 8) | 5,590 | 55,900 |
| Places (grouping + storable) | 112 (61 + 51) | 1,120 | 11,200 |
| Holding keys (positive + retained zeros) | 733 (655 + 78) | 7,330 | 73,300 |
| Opening movement lines | 655 | 6,550 | 65,500 |
| Lot-tracked items / lots | 4 / 6 | 40 / 60 | 400 / 600 |
| Private associations | 2,992 | 29,920 | 299,200 |
| Whole-number quantities versus fractional positive holdings | 649 / 6 | 6,490 / 60 | 64,900 / 600 |

**Recommendation.** Per cohort create two temples, eight areas (four per temple), 51 rooms (round-robin across areas), and one storable shelf per room. Group-only rooms own the commissioning phase. Assign lot tracking to item indices 0–3 with two lots for each of the first two items and one for each of the last two. Enumerate one key per item in shelf `itemIndex % 51` with lot 0 where applicable, two extra keys for the second lots and, in item/shelf index order, add the first 172 unused pairs among untracked items. For positive keys set quantity `1 + index % 17`, with +0.25 on the first shelf key of the first six pound items. Keep all 559 primary keys and two extra lot keys positive, then the first 94 appended keys positive. Record opening lines at `2026-09-01T16:00:00Z + shelfIndex minutes` and close each populated room over the same seed. Add 2,992 distinct scoped item gallery associations per cohort, use synthetic image bytes generated at fixed dimensions or fixtures, and publish a digest/byte histogram and dedup ratio. Four core accounts span all cohorts (admin, A-only operator, A+B operator, A-only viewer); add two agents, one second approver, and the required test accounts independently of scale. [RN-03, lines 15–18](../investigation/ROOT-NOTES.md), [G-ADV ADV-12/18–20/27](../investigation/G-adversarial-catalogue.md).

**Recommendation.** Publish exact generator manifests. For deterministic timed workloads add a distinct arena with six live rooms across two temples, two commissioning rooms, four active borrowers, two individually tagged sets, expiry boundary lots, at least three reusable fungible benchmark items and two disjoint 1,000-row import pools. Seed fit holdings large enough for the scheduled consumption, plus one explicitly expired lot and damaged stock. Keep adversarial case fixtures independent and minimal. Use fixed RNG seed 101 for workload scheduling and the same clear-volume reset for every repeated measurement. Add a separate history-growth condition with 20,000 effective movements per scale cohort generated by paired transfers over 20 consecutive days, after the opening baseline and before the test clock. Publish counts for the core, arena and history separately. [D-009, lines 40–42](DECISIONS.md), [RN-03 and RN-06](../investigation/ROOT-NOTES.md), [G-ADV ADV-24/30](../investigation/G-adversarial-catalogue.md).

## 5. Acceptance and benchmark

**Recommendation.** Correctness gate requires INV-01–26 at the coverage levels in [G invariants](../investigation/G-invariants.md) and all ADV-01–30 with D-011 variants. INV-21's ERPNext portion is a reference comparator test using synthetic anchors and aggregate comparisons as authorized. INV-25 and 26 include additional probes. Publish per-stack valid/denied case and assertion counts, hashes, toolchain locks, warnings, all skips with reasons, and independent reconciliation counts for each invariant. PHP pins must come from a clean Composer solve (review baseline Pest 5.3.7/PHPUnit 13.4.7 and PHP ≥8.4). Rust must test prepared parameter typing, exact NUMERIC, timestamps and recovery under the actual locked toolchain. [P1R2-01–06](REVIEW_FINDINGS.md), [D-010 and D-013](DECISIONS.md).

| Scenario | Shared reproducible workload |
| --- | --- |
| **Recommendation.** Steady mix | Four sessions, 4 requests/s aggregate open-loop. Fixed 100-request pattern with 35 holdings pages, 20 balances, 10 historical reads, 10 receipts, 8 transfers, 7 issues, 4 checkouts, 4 settlements and 2 count preview/confirm pairs (each pair is one logical interaction). Balance checkout/settlement pairs and allocate disjoint subjects for operations where stock depletion would invalidate the planned load. Time both HTTP steps of paired actions. |
| **Recommendation.** Mixed peak | Four interactive sessions at 12 requests/s aggregate using the same mix. At measured second 5 start two independent reviewed 1,000-row imports and two all-authorized holdings CSV reports together. At second 6 submit 20 synthetic 512 KiB image uploads across four sessions over ten seconds, then post their attachment associations. At second 5 also run one consistent local backup (WAL-aware DB backup plus media capture) over the workload, recording its interval and overlap. Keep all writes valid by using separate arenas except intentionally shared transfer/read data. |
| **Recommendation.** Matrix | For each scale run both workloads with the whole candidate stack capped at 2 vCPU and 1,536 MiB RAM (runtime, worker, scheduler if used, and PostgreSQL collectively); repeat unconstrained and state the available host resources. Repeat 1× and 10× with extra historical depth, and compare high-scale tail behavior on the history condition when resources permit. Run one benchmark at a time and report swap/OOM. Use equal DB settings and connection ceiling (proposed 32 application connections across entry points plus four admin/control connections); publish actual connection counts. |
| **Recommendation.** Measurement | Warm 60 s, run 180 s, repeat three times in interleaved stack order, resetting to the same fixtures. Report one cold-start sample separately. Time offer-to-response and offer-to-durable completion for async requests, including client queueing. Report p50/p95/p99 by operation class, completed throughput, planned and unplanned failures, retry counts, PG lock wait and connection samples, query counts per operation, DB/file bytes, RSS and container memory for each process group, combined peak CPU/RAM, and cold/warm build and test wall time. Include raw synthetic timings, configuration and commands. |
| **Recommendation.** Comparators | Use the same synthetic read/movement tasks on an existing authorized development ERPNext reference where feasible. Read-only reference access under AGENTS.md limits this delegate to existing evidence. Root must arrange any isolated disposable writable ERPNext benchmark. Show unsupported/unmeasured scenarios explicitly. Keep Django 5.2 LTS as a fallback only. For comparative agent work use the same model/budget in swapped order and record time to green, reviewer time and escaped defects. |

**Recommendation.** Run the staged peak locally only in P3. Passing correctness, zero lost successful work/unexplained failures, and operation within the cap are required pieces of evidence. Owner latency budgets and final coexistence require a root decision after measurement. An unconstrained run cannot substitute for the capped measurement. [D-009 and D-014, lines 40–42, 80–87](DECISIONS.md), [RN-06, lines 27–29](../investigation/ROOT-NOTES.md), [P1R2-06/07/10](REVIEW_FINDINGS.md).

## 6. Decisive release and recovery experiment

**Recommendation.** On each candidate use V1 and V2 builds with a real additive schema migration and a changed but documented outbox payload version. Old worker claims only payload versions it understands. New worker can process old jobs or perform a recorded compatible migration. Keep both release artifacts and the reverse/downgrade or forward-repair procedure runnable. [P1R2-04/08/09](REVIEW_FINDINGS.md), [H, lines 19–23, 44–61](../investigation/H-infrastructure.md).

1. **Recommendation.** Stage a synthetic reviewed package including a private original, inventory changes and a thumbnail intent. Kill the sender after durable file write and before DB commit in one run, after DB commit and before HTTP response in another. Prove original availability, and retry with both original and fresh transport keys. In a second operation leave old worker work leased across the release, crash it after derivative bytes are durable and before effect/ACK, and separately after effect commit but before ACK. Start V2 with old pending work and exercise lease fencing against the resumed old worker.
2. **Recommendation.** Capture a valid restore point between two accepted business operations. In a separate run invert sequence allocation and commit order for two different imports/media objects using harness barriers. Build a recoverable watermark from a physically restorable WAL cutoff and an independently verified media set, with writes briefly gated for manifest capture or use an equivalent consistent capture proven by the two-transaction control. Restore to the point with deliveries paused. Validate complete bytes, private access, both business and retry outcomes, and effect keys. Identify gap actions from an independent replay manifest and replay those plus surviving commands twice. Repeat with a required original missing, reinstate it from backup and show the point verified only after reconciliation.
3. **Recommendation.** Require one business mutation per accepted identity, one audit posting per event, zero effects from denied work, one logical derivative per profile, no leaked file bytes, and a terminal or explicitly repairable disposition for every intent. Measure RPO against the simulated incident (≤15 minutes of recoverable loss) and end-to-end RTO including media, authorization and service checks (≤2 hours). Record release versions, job schema, chosen WAL/media watermark, retries, operator interventions, timings and checksums. Demonstrate downgrade or forward repair against the persisted job format. The release decision weighs recovery evidence even when runtime throughput favors a candidate. [D-014, lines 80–83](DECISIONS.md), [G-ADV ADV-02/15–17](../investigation/G-adversarial-catalogue.md), [P1R2-08/09](REVIEW_FINDINGS.md).

## 7. Boundaries and decisions before freeze

**Recommendation.** P3 excludes production deploy or migration, contacting live services, ERPNext DB history import, legacy costume loans, ZIP/browser bulk import, generic admin/Report Builder, notification delivery, label-template editing, broad print/export format parity, custom cover tooling, live device intake and full offline workflows. Preserve the production requirements for mobile, record printing, private files, named views and near-term barcode labels. Kits breakup, reservation, in-transit staging, multi-owner, off-site repair, financial valuation and item merge are outside the v2 slice decided today. [D-002, D-011–D-014](DECISIONS.md), [P1R1-12/13/17](REVIEW_FINDINGS.md).

**Recommendation.** Root decisions before freeze. Approve or revise the conservative count invalidation, partial tally scope and location-level boundary, strict future-time handling, inclusive expiry and uncertainty treatment, and dated adjustment semantics for an outstanding loan affected by a later count. Confirm that one atomic 1,000-row import plan is the right prototype boundary and that the package identity, rather than a transport key, is its replay identity. Confirm P3 latency/error targets and whether WebAuthn joins the gate given the optional-passkey brief and broader P1R2-01 resolution. [D-007, D-009, D-011, D-012](DECISIONS.md), [P1R2-01](REVIEW_FINDINGS.md), [P2 design brief](../investigation/briefs/P2-design.md).
