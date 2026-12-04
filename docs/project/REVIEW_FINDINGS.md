# Review Findings Register

Every finding is recorded with its severity, its disposition and the change that resolves it. "Accepted" means root checked the reasoning, not just that a reviewer said so. "Declined" must give a reason.

## Review P1R-1: what would we lose — challenge of A/B/C (`2eea191`)

**Reviewer:** codex_ws3 / gpt-6.2-sol high, task `7dbda7a6`, 2026-12-04. Report: `docs/investigation/reviews/P1R-1.md`. **Verdict:** A+B+C sufficient to start P2 model comparison; freeze contract only after the listed rules are decided.
Root check: reasoning read in full; headline dev counts it re-ran match root's own runs (RN-01/02); new REQ IDs below are proposals to be merged into the P2 requirement baseline.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| P1R1-01 | High | Count anchors ≠ deltas; C's ledger description wrong; migration must reproduce running qty | Accepted | Migration invariant in G-invariants (P2); RN-01 already covers v2 signed deltas |
| P1R1-02 | High | Cancellation/amendment across a later count unspecified | Accepted | P2 invariant; Q26 extended to cancellation/amendment |
| P1R1-03 | High | Settlement chronology per loan line; stale settlement after amend | Accepted | REQ-LOAN-06 (proposed); P2 invariant + G-ADV scenarios |
| P1R1-04 | High | Location retirement vs concurrent first receipt | Accepted | REQ-LOC-02 extension; P2 invariant (serialize subtree eligibility) |
| P1R1-05 | High | Site civil time, DST, tie ordering | Accepted | REQ-TIME-01 (proposed): instants + stable event sequence + site zone for business dates |
| P1R1-06 | High | Count validity: baseline binding beyond equal book balance | Accepted | REQ-CNT-05 (proposed); P2 count model |
| P1R1-07 | High | Rounding point, exact reversals, allocation conservation | Accepted | P2 invariant: one exact base quantity per line = Σ allocations = both legs; reject unrepresentable by default (RN-02) |
| P1R1-08 | Medium | Item code change vs merge | Accepted | Q24 extended (aliases, merges ever needed?); merge deferred |
| P1R1-09 | High | Reference integrity under concurrent delete/assign | Accepted | REQ-AUD-05 (proposed); FK constraints + transactional guards in P2 |
| P1R1-10 | High | Attachment authorization vs shared storage dedup | Accepted | REQ-MED-04 (proposed); auth via attachment+parent, dedup independent |
| P1R1-11 | Medium | Login throttling, recovery | Accepted | REQ-ACL-04 (proposed) with D-007 |
| P1R1-12 | Medium | Named views without Report Builder | Accepted | REQ-REP-08 (proposed); no generic report builder |
| P1R1-13 | Medium | Spreadsheet injection/size limits | Accepted | REQ-IMP-05 (proposed) |
| P1R1-14 | Medium | Commissioning timestamps, rollback evidence | Accepted | REQ-INTK-08 (proposed) |
| P1R1-15 | High | Retry key must bind operation + canonical input | Accepted | REQ-AUD-06 (proposed); P2 idempotency invariant (key scoped by actor+command, bound to input digest) |
| P1R1-16 | Medium | Specify which posted metadata stays editable; parity only at chosen entry points | Accepted | P2 domain model § mutability; Q28 |
| P1R1-17 | Medium | Keep P2 proportional; Q5 default too heavy | Accepted | Q5 default changed to damage/repair outcomes with optional custody seam |

## Review P1R-2: backend stack + infrastructure — challenge of D/H (`10103a5`)

**Reviewer:** codex_ws5 / gpt-6.2-sol high, task `31004c8e`, 2026-12-04. Report: `docs/investigation/reviews/P1R-2.md`. **Verdict:** keep Laravel PHP 13.45 + PostgreSQL 18.7 as preliminary baseline (moderate confidence); Laravel Rust 0.2.0 stays eligible under D-008 on equal P3 gates. Ran: PHP clean solve + 5 smoke checks; Rust 12 PostgreSQL tests + 239 validation + 124 HTTP tests; local PITR drill.
Root check: reasoning read in full; findings are consistent with D/H text cited.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| P1R2-01 | High | D-007 auth must be a tested workflow; Rust has no first-party TOTP/passkeys | Accepted | Contract P3 gate: password/reset/session rotation/TOTP/recovery/WebAuthn on both stacks; Rust app-owned code counted as maintenance cost |
| P1R2-02 | High | D's Pest 5.3.7 + PHPUnit 13.5.1 pins conflict | Accepted | P3 pins from a clean solve (Pest 5.3.7 + PHPUnit 13.4.7); PHP ≥8.4 needed by activitylog/backup |
| P1R2-03 | High | Rust: prepared-statement bind types (#738), NUMERIC, timestamp without tz | Accepted | Contract: instant = `timestamptz`, business date/civil time separate (REQ-TIME-01); typed-param + numeric round-trip gates |
| P1R2-04 | High | Rust scheduler needs shared cache lock; after-commit dispatch can lose jobs on crash | Accepted | D-010: transactional outbox for required background work on both stacks |
| P1R2-05 | High | Inertia protocol parity as authz/data-retention test | Accepted | One shared Vue client against both backends in P3; revocation-in-flight tests |
| P1R2-06 | Medium | D says PG 18, H says 17; count real connections | Accepted | D-010: PostgreSQL 18.7 everywhere; measure pg_stat_activity under load |
| P1R2-07 | High | H's caps exceed 2 vCPU/4 GiB; coexistence envelope negative for FPM | Accepted | P3 mixed-peak benchmark (4 users, 2 imports, 2 reports, photo burst, + backup overlap); coexistence decided on measurement (Q21) |
| P1R2-08 | High | Prove WAL + media restorable watermark | Accepted | P3 recovery gate per H; outbox ordering case included |
| P1R2-09 | High | Crash recovery across a version boundary is the decisive experiment | Accepted | P3 decisive experiment for both stacks |
| P1R2-10 | Medium | Keep Django 5.2 LTS as fallback; measure agent work | Accepted (fallback only) | Not prototyped unless both Laravel candidates fail; agent-productivity comparison added to P3 (same model, swapped-order tasks) |

## Review P2R: domain model, invariants, draft contract (`18315ed` + D-015/D-016)

**Reviewer:** codex_ws3 / gpt-6.2-sol high, task `83e8dc6b`, 2026-12-04. Report: `docs/investigation/reviews/P2R.md`. **Verdict:** keep Model B; freeze after fixes. Ran: DDL on PG 18.7 with 543 constraint probes (all as expected), 100× synthetic browse EXPLAIN, two-session lock probes, three state-fold traces.
Root check: read model traces and all High findings; P3 phasing accepted. Root decisions for the open points are D-017.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| P2R-01 | High | Found-after-loss / found-while-on-loan has no legal posting | Accepted | D-017: explicit dated "custody recovery" operation; loss stays reportable |
| P2R-02 | High | Commissioning vs live counts must follow D-016 | Accepted | Contract revision |
| P2R-03 | High | Approval gate has no adjustment path | Accepted | D-017: approval binds any signed adjustment incl. count adjustments; zero-effect counts need none |
| P2R-04 | High | 5-minute future tolerance semantics | Accepted | D-017: clamp to server time within +5 min, reject beyond; no future-effective events exist |
| P2R-05 | High | Constraint claims vs write privileges | Accepted | Contract revision: precise claims + runtime role grants |
| P2R-06 | High | Damage lineage / exact reversal quantity rule | Accepted | Contract revision |
| P2R-07 | High | Replay scope, wire normalization, failure order under-specified | Accepted | Contract revision (comparability) |
| P2R-08 | High | Lock order misses sessions/rate limits; recovery-code surface vs D-016 | Accepted | D-017: session revocation wins at commit (account→session order); fixed-window throttle; CLI reset only; no recovery codes; WebAuthn separate spike |
| P2R-09 | High | Remove agent import surface throughout P3 | Accepted | Contract revision (D-016) |
| P2R-10 | Medium | Historical reporting revision/snapshot contract | Accepted | D-017: effective history with current corrections; exports record a snapshot manifest |
| P2R-11 | Medium | Browse index gaps on selective filters | Accepted | Contract revision: add indexes for lot and text search (pg_trgm) |
| P2R-12 | Medium | Local checks admit alternate states | Accepted | Contract revision |
| P2R-13 | High | Unreachable recovery checkpoint; old envelope | Accepted | Contract revision; envelope 3 GiB primary (D-015) |
| P2R-14 | Medium | Some R1 requirements only partially accepted | Accepted | Contract revision lists P3 coverage vs later |

## Review P3A-R1: integration/p3a at `6b0fb18`

**Reviewer:** codex_ws1 / gpt-6.2-sol high, task `44cc37d6`, 2026-12-04. Read-only; ran the 17 offline harness tests and reproduced the fold false negative. **Verdict:** exit gate NOT met.
**Root check:** read the entry-scale paths in all three engines and confirmed B1 (Rust `ledger.rs` and Django `inventory.py` skip the entry-unit scale check, PHP `Posting.php` does it).
**Fix round:** row 3.3.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| R1-1 | Blocker | Rust and Django accept fractional packages when the base quantity fits (ADV-13) | Accepted | Engine fix plus oracle case (3.3) |
| R1-2 | Blocker | The oracle fold accepts serial resurrection from terminal state; no custody-recovery cross-check | Accepted | Independent oracle worker (3.3) |
| R1-3 | Major | Rust count custody ignores condition (a same-shelf fit→damaged change is possible via count) | Accepted | Rust fix plus oracle case |
| R1-4 | Major | Rust correction on an empty/hidden-room opening bypasses room visibility | Accepted | Rust fix plus oracle case |
| R1-5 | Major | Django runs expiry confirmation before the damageFrom allocation check | Accepted | Django fix plus oracle case |
| R1-6 | Major | Rust D-030 first pointer is lost when a placeId is malformed | Accepted | Rust fix plus oracle case |
| R1-7 | Major | Generated histories (ADV-24) are narrow; a case with zero assertions counts as passed | Accepted | Oracle extension |
| R1-8 | Major | Concurrency gaps: 40P01, retry exhaustion, kill before commit, ADV-30 engine snapshot | Accepted | Oracle extension |
| R1-9 | Major | Missing controls (opening targets digest, confirm-time custody, terminal scan positive, hidden-origin recovery, multi-line overdraw, physical-loss credit, legacy tie-break) | Accepted | Oracle extension |
| R1-10 | Minor | Integrated per-case reports are not committed | Accepted | Commit reports under `prototypes/results/` |
| R1-11 | Minor | Shared oracle's psycopg LGPL disposition | Accepted | D-024 extended to test tooling (`9f8a902`) |

## Review P3A-R2: integration/p3a at `382bd24`

**Reviewer:** codex_ws1 / gpt-6.2-sol high, task `2cefea35`, 2026-12-04. Read-only. It ran 22 offline shared tests and 7 Django wire tests, rebuilt the forged-resurrection history (now rejected), and ran mocked Django scope checks. **Verdict:** exit gate NOT met. Of the R1 findings, R1-1..6 and R1-9..11 are fixed and R1-7 and R1-8 are partially fixed. The published totals reconcile with the committed JSON. The test-harness commits keep their acceptance conditions.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| R2-1 | Blocker | Django rediscovery after a reversed recovery uses B instead of A for authorization, count boundary, locks and `event_place` | Accepted | Engine fix in all engines (3.6) plus an independent oracle case (3.5) |
| R2-2 | Major | D-033 precedence: retirement is checked before conversion, with divergent retired-item codes | Accepted | D-034 (contract 1.0.13), plus engine fixes and oracle cases |
| R2-3 | Major | ADV-24 lacks per-step effective-prefix comparison (rest of R1-7) | Accepted | Oracle (3.5) |
| R2-4 | Major | No real DB-detected deadlock; the termination case accepts any 5xx (rest of R1-8) | Accepted | D-034 requires typed 503 `RETRYABLE`; oracle and engines |
| R2-5 | Minor | Gate logs do not retain the probe, test and timing totals that the results summary claims | Accepted | Gate log retention plus a wording fix (3.6) |

## Review P3A-R3: integration/p3a at `2cabcc3`

**Reviewer:** codex_ws1 / gpt-6.2-sol high, task `0d65d3d1`, 2026-12-04. Read-only, plus a broad rescan. **Verdict:** gate NOT met, with no blockers. R2-1, R2-2, R2-4 and R1-8 are fixed. R2-5 is fixed for R2 but its archived baseline is untraceable. R2-3 and R1-7 are partly fixed. The oracle is unchanged since `dc0b518`.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| R3-1 | Major | ADV-24 never re-reads earlier cutoffs or places that the current command didn't touch | Accepted | Oracle |
| R3-2 | Major | PHP and Django current reads ignore the server effective cutoff and use projections directly | Accepted | Engine fix plus oracle case (contract §3 already specifies this) |
| R3-3 | Major | Django requires `adjust` to reverse a settlement that only affects the loan | Accepted | Engine fix plus oracle case (contract §2 already specifies this) |
| R3-4 | Major | Rust rejects a count inverse before action authorization; the oracle accepts either code | Accepted | D-035 (contract 1.0.14), plus engine fix and an exact oracle case |
| R3-5 | Minor | The pre-oracle timing baseline is not committed | Accepted | Commit the baseline or drop the comparison |

## Review P3A-R4: integration/p3a at `eafe510` (narrow: R3 fixes only)

**Reviewer:** codex_ws1 / gpt-6.2-sol high, task `282e7ccc`, 2026-12-04. The review was read-only and ran 25 offline tests. **Verdict:** P3a exit gate MET with caveats. R3-1 through R3-5 are fixed in all relevant engines. The oracle is unchanged since `11aafc7`. The published totals, timings and digests agree with the committed artifacts.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| R4-1 | Minor | Current reads now check whether any later effect exists, and loan detail sums deltas per allocation. Both add read cost that hasn't been measured. | Accepted, deferred | Measure in P3c (benchmarks); revisit the projection strategy in P4 |
| R4-2 | Minor | The D-035 tests do not submit a valid backdate before a count boundary, so the precedence between `COUNT_BOUNDARY` and `DEPENDENCY` is not pinned by a test | Accepted, deferred | Carry into the production test plan (P4); the engines implement the correct order |
