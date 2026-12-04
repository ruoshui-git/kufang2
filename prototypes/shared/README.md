# Shared P3a contract verifier

**Verified.** The shared Python package implements the [P3a harness](../P3A-HARNESS.md) using the public HTTP interface, the frozen PostgreSQL schema and an independent in-memory fold. Python provides exact integers and rational arithmetic, UTC and civil-time handling, and a small locked dependency set for PostgreSQL and RFC 8785. The verifier imports no engine modules.

## Run against a disposable engine

**Recommendation.** Start the engine against a fresh PostgreSQL 18.7 database with the canonical schema. Enable the hooks and use the zero-filled cursor fixture key described in [P3A-HARNESS.md](../P3A-HARNESS.md). Provision a separate read-only login with schema `USAGE` and `SELECT` on the canonical tables. The migration-owner login provisions synthetic fixtures and a separate connection holds advisory barriers. The application uses its own `kufang_app` role. Export the two local DSNs through your shell or the engine's contract entry point.

```sh
uv run --locked --project prototypes/shared python -m p3a contract \
  --base-url "$P3A_BASE_URL" \
  --read-dsn "$P3A_READ_DSN" \
  --seed-dsn "$P3A_SEED_DSN" \
  --report-dir prototypes/shared/reports
```

**Verified.** The command accepts loopback-only origins and PostgreSQL DSNs. The seed step checks for an empty canonical database and matches the reader and seed database identities before provisioning. Reconciliation uses fresh repeatable-read, read-only transactions. Every sequential mutation denial and successful replay checks for zero changes to committed business tables. Concurrent schedules wait for PostgreSQL evidence of gate arrival or blocking, then check receipts, exact signed effects and coherent reader snapshots. JSON and Markdown reports include case failures, traced gates, request outcomes, assertions, retries, coverage and skips. [Runner](src/p3a/runner.py), [database reads](src/p3a/db.py), [case registry](src/p3a/__main__.py).

**Verified.** D-021 has an HTTP fixture with two revision-zero places. The matching count must produce the frozen digest and create zero-delta boundaries in both places. D-022 tests decoded NUL, member-name pointers, first-pointer precedence, a query NUL, other C0 controls, and same-place transfer rejection. Same-place damage and zero-net transfers between distinct places are positive controls. D-023 adds literal site-date range checks for posting, observations and read cutoffs. [HTTP goldens](src/p3a/goldens.py), [wire cases](src/p3a/wire_cases.py), [decision log](../../docs/project/DECISIONS.md).

## Generate deterministic volume fixtures

```sh
mkdir -p prototypes/shared/reports
uv run --locked --project prototypes/shared python -m p3a generate --scale 10 \
  --data prototypes/shared/reports/10x.ndjson \
  --manifest prototypes/shared/reports/10x.json
```

**Verified.** The generator emits canonical newline-delimited JSON for the core cohorts, standalone arena and synthetic identities. Each core opening supplies a room, upload clock and complete positive targets for a revision-zero replacement followed by go-live. Retained zeros appear separately in the holding list. The manifests record exact counts, the generator and schema hashes, fixture-stream hash and image digest/byte histogram. Image indices resolve to deterministic PNG bytes via `p3a.seeds.png`. Add `--history` for 20,000 paired movements per cohort. The live contract suite provisions minimal scenario fixtures independently of these volume streams. [Generator](src/p3a/seeds.py), [core 1×](manifests/core-1x.json), [core 10×](manifests/core-10x.json), [core 100×](manifests/core-100x.json).

## Verify the shared verifier

```sh
uv run --locked --project prototypes/shared python -m unittest discover -s prototypes/shared/tests -v
```

**Verified.** Set `P3A_TEST_READ_DSN` and `P3A_TEST_SEED_DSN` to run the PostgreSQL checks against a separate freshly migrated disposable database. These checks cover reader restrictions, advisory gates and writer blocking, cross-table privilege denial, projection forgery, recorded count snapshots and exact serial interval bounds. Run the canonical `probes.sql` separately as the migration owner. Engine HTTP runs validate the hooks and application outcomes. [Oracle tests](tests/test_p3a.py), [PostgreSQL tests](tests/test_postgres.py), [canonical probes](../../docs/project/contract/probes.sql).

**Verified.** The D-025 checks compare stored commissioning evidence with independently ordered positive fixture rows, including the empty opening golden, a serial relocation, zero target omission and removal of all stock. Both reports retain RFC 8785 SHA-256 digests by fixture and basis revision for cross-engine comparison. [Commissioning rule](../../docs/project/CONTRACTS.md#2-transaction-and-policy-rules), [runner cases](src/p3a/counts.py).

**Recommendation.** For the live ADV-02 and ADV-30 schedules, enable the test-only hooks on the disposable engine. The controller login must be able to terminate the disposable application backend observed waiting on the held before-commit advisory gate. Use the existing gate class for `X-P3A-Gate-Read-Snapshot` on `GET /api/v1/holdings`. The read waits on the supplied key after acquiring its report snapshot and before collecting response rows. The schedule commits a writer during that wait and compares the held response with a fresh read. The fault values `deadlock-once-before-commit` and `serialization-always-before-commit` raise SQLSTATE `40P01` once and `40001` on every attempt, respectively, after staging and before commit. [Transaction rules](../../docs/project/CONTRACTS.md#2-transaction-and-policy-rules), [schedules](src/p3a/schedules.py), [controller](src/p3a/runner.py).

**Verified.** The database-detected ADV-30 schedule locks the second of two live place rows by UUID from an oracle session, starts an HTTP transfer, and requests the first row once PostgreSQL shows the writer waiting. The controller login needs permission to set its own `deadlock_timeout` to 10 seconds and inspect both backends. The schedule requires both blocking edges, one PostgreSQL deadlock, a new transaction at the before-commit gate, and one committed event with the original request key. The PostgreSQL-only test reproduces the cycle against the canonical place rows and checks that the writer receives `40P01`. [Shared write order](../../docs/investigation/G-invariants.md#shared-write-order), [schedule](src/p3a/schedules.py), [PostgreSQL test](tests/test_postgres.py).

**Verified.** After each generated command, ADV-24 re-reads every cutoff observed so far, including the pinned clock. One item-scoped historical holdings response per cutoff checks exact keys and quantities across all places. The custody/count histories also compare balances for every place seen so far, including the origin's outstanding loan balance. Offline regressions corrupt one response at 15:50Z after seed 101, cohort 0, step 2 and one response for B's settlement cutoff immediately after a backdated damage at A. Each corruption fails the comparison. [ADV-24](../../docs/investigation/G-adversarial-catalogue.md#adv-24--model-equivalence-across-generated-histories--property-based), [generated cases](src/p3a/generated.py), [offline tests](tests/test_p3a.py).

**Verified.** The stock plans make 2,341 historical holdings reads across 1,024 commands, up from 1,811. That includes final probes for any stock cutoff the history did not encounter. The custody/count plans make 1,216 historical reads across 136 commands, up from 288. The updated case makes 424 holdings and 792 balance reads. Both cases record elapsed seconds in the live JSON and Markdown reports. [Generated cases](src/p3a/generated.py), [reporting](src/p3a/runner.py).

**Assumption.** At 5–20 ms per read, the updated historical reads take about 12–47 seconds for stock and 6–24 seconds for custody/counts, excluding mutations and SQL reconciliation. This is a latency estimate derived from the read counts.

## P3b security and operational gate

**Verified.** `contract --phase p3b` runs the full retained registry followed by the
[P3b cases](src/p3a/__main__.py). The reports include functional wall time per case,
allowed and denied HTTP outcomes, observed retry counts, reconciliation failures, and
the remaining P3c deferrals. The runtime compares against frozen contract v1.0.19 and
the canonical PostgreSQL 18.7 schema. [P3b gate](../../docs/project/CONTRACTS.md#p3b--security-and-operational-seam).

**Verified.** The queued-draft case compares the enqueued payload across two
observed leases and reconciles the single internal receipt by its posted event.
It exercises client requests with the queue key and the stored receipt UUID.
The terminal-thumbnail case verifies the exact 404 for scoped and hidden callers
and checks that original access is unchanged. [Queued drafts](src/p3a/p3b_workflows.py),
[thumbnail failure](src/p3a/p3b_delivery.py), [D-039](../../docs/project/CONTRACTS.md#drafts-approval-and-background-work).

**Verified.** P3B-R2 cases exercise exact error envelopes and positive controls.
[Case registry](src/p3a/__main__.py), [review findings](../../docs/project/REVIEW_FINDINGS.md#review-p3b-r2-integrationp3b-at-df34394-the-r1-fix-round).

| Finding | Case |
| --- | --- |
| R2-02 | `deleted-draft-update-replay` |
| R2-04 | `report-replay-serial-filter-visibility` |
| R2-06 | `approval-clock-before-pin` |
| R2-08 | `production-start-refuses-hooks` |
| R2 CI-A | `draft-update-kind-opacity` |
| R2 CI-B | `upload-validation-expiry-and-bytes` |
| R2 CI-C | `direct-count-confirmation-stage-five` |
| R2 CI-D | `queued-draft-current-grants-version-session`, `worker-bounded-transient-backoff` |

**Recommendation.** Cover R2-05 in engine-native tests. The shared gate observes
guard waits, and `X-P3A-Clock` supplies one instant for the entire HTTP request.
The available hooks cannot advance that request's clock while it is blocked.
[HTTP test clock and gates](../P3A-HARNESS.md#concurrent-requests-and-rollback).

```sh
uv run --locked --project prototypes/shared python -m p3a contract \
  --phase p3b --engine-run "$P3B_ENGINE_RUN" \
  --base-url "$P3A_BASE_URL" --read-dsn "$P3A_READ_DSN" --seed-dsn "$P3A_SEED_DSN" \
  --report-dir prototypes/shared/reports
```

**Recommendation.** Run through each engine's disposable contract entry point on a
fresh canonical fixture database with automatic background delivery paused. The P3a
reader and controller credentials have the same roles as above. Allow the reader to
inspect the P3b tables and the controller to observe PostgreSQL blockers and terminate
the fixture backend blocked at its gate. Use the same `kufang_session` cookie,
`X-CSRF-Token`, and `X-P3A-Clock` conventions for login, expiry and staged uploads.
Support `X-P3A-Gate-Before-Commit` on logout and grant replacement, and the
`X-P3A-Gate-After-Commit` barrier outside the transaction and before the HTTP response.
For throttle fixtures, use `X-P3A-Source-IP` with a synthetic literal IPv4 or IPv6
address. These seams are available only with test hooks enabled.
[Transport](src/p3a/runner.py), [authentication schedules](src/p3a/p3b_auth.py).

**Recommendation.** Set `P3B_ENGINE_RUN` to the absolute path of an executable shared
with the engine's contract entry point. Use the following wrapper operations in the
hooks-enabled profile. [Adapter](src/p3a/p3b_support.py).

| Invocation | Test behavior |
| --- | --- |
| `worker-once JOB_ID` | Run one normal claim/publish attempt for this numeric job ID, including eligibility, version, current authorization, and fencing. Accept `P3B_WORKER_CLOCK` (UTC instant), `P3B_WORKER_GATE_BEFORE_PUBLISH` (durable bytes, before guarded publication), `P3B_WORKER_GATE_AFTER_COMMIT` (after commit, before reply), and `P3B_WORKER_FAULT=transient-before-publish`. |
| `password-reset --account ID --reason TEXT` | Read the synthetic password twice from a hidden terminal, using the real admin reset path. Accept `P3B_RESET_GATE_BEFORE_COMMIT` after staging the reset and locking the account and sessions. |
| `account-disable --account ID --reason TEXT` and `account-enable --account ID --reason TEXT` | Run the real operator commands on a synthetic account. |
| `test-media read\|remove\|restore DIGEST` | On the disposable private volume only, address one known synthetic file by lowercase digest. Read emits raw bytes to stdout and restore reads raw bytes from stdin. |

**Verified.** The HTTP recovery case checks a database interruption before a required
evidence receipt commits, a disconnected HTTP client after commit, replay, private
delivery, worker interruption, and missing-original detection and repair. The
standalone command below exercises PostgreSQL's physical named WAL cutoff and a
paired media archive with synthetic canonical records. Each mode supplies separate
evidence. [Recovery case](src/p3a/p3b_delivery.py), [PITR smoke script](p3b-pitr-smoke.sh).

```sh
prototypes/shared/p3b-pitr-smoke.sh
```

**Recommendation.** Run the [gate](../p3b-gate.sh) for both engines. It runs the
oracle and browser suite on `dev` and `production-test` with hooks enabled, then
uses `python -m p3a production-smoke refusal` and `production-smoke http` to
check the real `production` profile. For `production-start-refuses-hooks`, emit
`production refuses KUFANG_P3A_TEST_HOOKS` on stdout or stderr. The probe requires
refusal wording that names the literal `KUFANG_P3A_TEST_HOOKS` on the same line, a
nonzero exit code, and no remaining stack containers. The offline negative control rejects
an unrelated launcher failure even if it exits nonzero and leaves no containers.
The HTTP smoke requires a fresh canonical database and the hook variable unset.
The timed workload and release recovery experiment are tracked in P3c.
[Refusal probe](src/p3a/p3b_production.py), [negative control](tests/test_p3b.py),
[D-040](../../docs/project/DECISIONS.md#d-040-p3b-r1-rulings-contract-1017-and-production-profile-rules-2026-12-04).
