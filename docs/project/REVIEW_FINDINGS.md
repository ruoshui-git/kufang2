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

## Review P3B-R1: integration/p3b at `a13ce21`

**Reviewer:** codex_ws2 / gpt-6.2-sol high, task `e317ad87`, 2026-12-04. Read-only and static, with 33 offline shared tests. **Verdict:** gate NOT met. Root verified R1-01 (`p3b-gate.sh` exports `KUFANG_P3A_TEST_HOOKS=1` for every profile; PHP `Harness::now` and Rust `main.rs` honor it with no profile check) and R1-02 (PHP `Posting.php:121` attaches evidence with no `attach` check; Rust `http.rs:798` requires it).

| ID | Sev | Engine | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|---|
| P3B-R1-01 | High | Both | The production profile honors test hooks (request clock, faults), so an expired session can be revived with an earlier clock | Accepted | D-040: production refuses hooks; the oracle uses an optimized `production-test` profile; a hooks-off production smoke runs in the gate |
| P3B-R1-02 | High | PHP | Evidence posts without an `attach` grant (direct, draft confirm, queued) | Accepted | 1.0.17 makes it explicit; PHP fix; oracle cases |
| P3B-R1-03 | High | Both | `PUT /drafts/{id}` reveals whether a hidden draft exists, and its kind, through 422 validation before the 404 | Accepted | 1.0.17 stage order for draft update; both engines; oracle case |
| P3B-R1-04 | High | Both | Unauthenticated uploads can tie up PHP workers or pile up Rust staging files | Accepted | D-040 admission bounds; engine fixes and native tests |
| P3B-R1-05 | Medium | Both | Disabling then re-enabling an account revives old cookies and queued session digests | Accepted | 1.0.17 operator disable/enable CLI; both engines; oracle case |
| P3B-R1-06 | Medium | Rust | The report receipt omits the explicit filter reference, so replay after losing read can give `KEY_CONFLICT` instead of 404 | Accepted | Rust fix; oracle case |
| P3B-R1-07 | Medium | Both | Duplicate-digest evidence: PHP collapses it (an optional entry can mask a required one); Rust returns a database `IDENTITY_CONFLICT` | Accepted | 1.0.17 explicit rule; both engines; oracle case |
| P3B-R1-08 | Medium | PHP | A proposal returns `INVALID_TIME` before `ROOM_PHASE`; a provenance-only approval is rejected after visibility instead of at stage 3 | Accepted | PHP fix; oracle mixed-error cases |
| P3B-R1-09 | Medium | Rust | A publication SQL failure escapes retry accounting; the queued draft fences before taking evidence blob guards | Accepted | Rust fix; native tests |
| P3B-R1-10 | Medium | PHP | The worker renews its lease only after preparation; preparation longer than 60 s is reclaimed forever | Accepted | PHP heartbeat; native test |
| P3B-R1-11 | Medium | Rust | A long login used as a raw index key fails the counter write, so the Argon2 work runs without the counter advancing | Accepted | Hash the login bucket key; oracle case |
| P3B-R1-12 | Medium | Runner | The private download accepts a missing `Cache-Control`; the throttle buckets are never filled independently; browser-back is never tested after a grant-only revocation | Accepted | Independent S0 (runner) and S4 (browser suite) fixes |
| P3B-R1-CI-1..4 | — | Contract | Draft kind opacity; unconstructable basis / already-confirmed count; duplicate evidence metadata; ADV-15 mapping | Resolved | D-040, contract 1.0.17 |

## Review P3B-R2: integration/p3b at `df34394` (the R1 fix round)

**Reviewer:** codex (personal) / gpt-6.2-sol high, task `a212fe52`, 2026-12-04. Read-only and static; 35 offline shared tests. **Verdict:** gate NOT met.

**R1 dispositions:**
- **Fixed:** R1-01, 02, 06, 07, 08, 09, 10, 11 and 12.
- **Partial in PHP:** R1-03 (replay of a removed draft, R2-02), R1-04 (R2-01) and R1-05 (R2-03).
- **Contract issues:** CI-1 and CI-2 partial, CI-3 and CI-4 fixed.

The runner (S0) is unchanged from `ab5475b`, and the reviewer found no sign that it was fitted to engine behaviour.

| ID | Sev | Engine | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|---|
| P3B-R2-01 | High | PHP | The nginx timeout runs between reads, so a continuously slow client holds the single upload slot | Accepted | Bound the total time, or per-client admission; test with a slow client |
| P3B-R2-02 | Medium | PHP | Replaying a completed update after the draft is deleted returns 404; the draft guard is taken before the receipt guard | Accepted | 1.0.19; PHP fix; native test corrected; oracle case |
| P3B-R2-03 | High | PHP | The account disable/enable commands run as the fixture database owner from the web container | Accepted | Dedicated narrowly granted operator login; test denial under the web role |
| P3B-R2-04 | Medium | PHP | Replaying a serial-filtered report after losing serial visibility returns `KEY_CONFLICT` instead of 404 | Accepted | Recheck the saved query references; oracle case |
| P3B-R2-05 | Medium | Rust | A successful replay can be returned after the session expired while waiting on guards | Accepted | Fresh session check before any replay; test |
| P3B-R2-06 | Medium | Rust | Approval with a clock earlier than the pin maps `INVALID_TIME` to stage 5 `REVIEW_REQUIRED` | Accepted | Rebuild the basis independently of the clock; time check after stage 6; oracle case |
| P3B-R2-07 | Low | Rust | The hooks-off production profile defaults to the public cursor fixture key | Accepted | Require an injected key or generate one when hooks are off |
| P3B-R2-08 | Medium | Runner | The production-refusal probe passes on any nonzero exit with no containers | Accepted | Require the hook-refusal diagnostic; add a negative control |
| P3B-R2-CI-A..D | — | Contract | Draft header precedence; upload stage-1 form and order; direct count stale codes; deleted queued draft and retry budget | Resolved | D-042, contract 1.0.19 |

## Review P3B-R3: integration/p3b at `311edd3` (narrow: the R2 fixes)

**Reviewer:** codex (personal) / gpt-6.2-sol high, task `76791350`, 2026-12-04. Read-only and static; 35 offline shared tests. **Verdict:** gate NOT met.

**R2 dispositions:**
- **Fixed:** R2-01 (direct ingress), 02 (`PUT`), 05, 06, 07; R2-08 in both launchers.
- **Partial:** R2-03 (see R3-01/02), R2-04 in PHP (see R3-08), and the R2-08 runner probe (see R3-10).
- **Contract rules:** 1.0.19 CI-A and CI-B fixed; CI-C and CI-D partial; D-043 fixed for explicit `itemId`.

Both engines apply the canonical schema unchanged.

| ID | Sev | Engine | Finding (short) | Disposition |
|---|---|---|---|---|
| P3B-R3-01 | High | PHP | The operator CLI runs as root PHP inside the web container, and its bootstrap cache is writable by `www-data` | Deferred: release requirement (D-044) |
| P3B-R3-02 | High | Rust | The prototype DB uses `trust` auth and the operator login has no password. The canonical app role keeps `UPDATE(enabled)` | Deferred: release requirement (D-044) |
| P3B-R3-03 | Medium | PHP | Upload admission is per address; behind a single-address proxy, one slow client still takes the only slot (12 s bound) | Deferred: release (D-044) |
| P3B-R3-04 | Medium | Rust | Create/queue replay after edit+delete authorizes the last input, not the retained receipt scope | Deferred: P4 contract decision (D-044) |
| P3B-R3-05 | Low | Both | The accepted JSON `Content-Type` parameter grammar differs | Deferred: P4 contract decision (D-044) |
| P3B-R3-06 | Medium | Both + runner | A combined wrong digest plus stale revision gives different fields; the shared supersession check is vacuous | Deferred: P4 contract decision (D-044) |
| P3B-R3-07 | Medium | Both | Worker outcome divergences: an edited live queued draft whose scope is now hidden; a report with a transient error after revocation; deleted draft vs fifth lease expiry | Deferred: P4 contract decision (D-044) |
| P3B-R3-08 | Medium | Both | Serial filters are authorized by a retained zero holding row (PHP); Rust holdings browse has no unit visibility check | Deferred: P4 contract decision (D-044) |
| P3B-R3-09 | Medium | Rust | D-043's predicate also applied to posting/draft references (a depleted item at a readable place gives 404) | Deferred: P4 contract decision (D-044) |
| P3B-R3-10 | Medium | Runner | The refusal probe accepts near-miss diagnostics | Accepted: root fix (D-044) |

## Review M1R (production app M1 at `feb5a42`, reviewer codex personal, task `86a2a5b5`)
Verdict: don't merge until the High findings and the D-047 outcome mismatch are fixed.

| ID | Severity | Origin | Finding | Disposition |
|---|---|---|---|---|
| M1R-01 | High | M1 | `production-test` (hooks on) can start against a persistent stack: it accepts `KUFANG_DISPOSABLE=0`, shares the default Compose project name with production, and accepts supplied credentials | Fix: hook-enabled profiles require a disposable stack and refuse persistent volumes |
| M1R-02 | High | Prototype | Login fails behind an HTTPS-terminating proxy: the external scheme isn't passed to PHP, so the origin check returns 403 | Fix: pass the edge-verified scheme only from trusted proxy peers; test the HTTPS edge and direct-peer spoofing |
| M1R-03 | High | Prototype | Raw DB exceptions (worker and API) can put bound private values in logs | Fix: mask bindings, report an allowlist (SQLSTATE, operation, correlation id), test with a synthetic private value |
| M1R-04 | Medium | Prototype | A queued draft whose captured session was revoked ends `UNAUTHENTICATED`; D-047 requires `FORBIDDEN` | ~~Fix: map missing, expired or revoked sessions to `FORBIDDEN`~~ **Reversed by D-057:** not a defect; the fix broke two runner cases at the M1 root gate and was reverted |
| M1R-05 | Medium | M1 | The retry path doesn't recheck `backdate`, so revoked backdating after a transient failure can end `RETRYABLE` | Fix: share posting authorization with retry disposition; test early and final attempts |
| M1R-06 | Low | M1 | The D-051 holdings tests only assert 200 and absence; they'd pass if browse dropped every unit | Fix: assert the row is present, absent, then present again |
| M1R-07 | Low | M1 (root) | The production image copies `app/Testing` and `tests/` (registration is guarded, but the code ships) | Fix: exclude test code from the production image; `verify-production-files` checks it |

## Review M1R2 (M1 fixes `feb5a42..77ddc8d`, reviewer codex personal, task `bfedc494`)
Verdict: don't merge. Status of the M1R findings: M1R-02, 04, 05, 06 and 07 fixed; M1R-01 and 03 partially fixed.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M1R2-01 | High | A persistent project `X_disposable` and a disposable project `X` resolve to the same volume names, so disposable teardown can delete a persistent volume | Fix: project-scoped volume names; check the ownership and disposable labels before mounting or deleting; reject colliding names; regression test in `verify-disposable` |
| M1R2-02 | Medium | The image trusts a caller-supplied `KUFANG_DISPOSABLE=1`: a direct `docker run` against a persistent DB passes both checks | Fix: the test provider and entrypoint require a marker in the database that only the disposable bootstrap creates; test the entrypoint against a persistent DB |
| M1R2-03 | Medium | PostgreSQL's own log can still contain private row values (DETAIL, statements) | Fix: `log_error_verbosity=terse`, no statement logging for the app DB; the regression also checks the DB log |
| M1R2-04 | Low | `HTTP_HOST $host` drops a non-default external port, so Laravel stores a wrong previous URL | Fix: derive URLs from the configured public origin (force the root URL and scheme) or pass the validated authority; assert through the TLS fixture |
| M1R2-05 | Low | CONTRACT ISSUE: the 500 body falls outside the v1 error envelope | Resolved by D-054 / 1.0.26: `INTERNAL` envelope + `X-Request-Id`; test the exact body, headers and log correlation |

## Review M1R3 (M1 fix round 2 `77ddc8d..18952a6`, reviewer codex personal, task `e33acecf`)
Verdict: don't merge (M1R3-01). Status: M1R2-02/03/04/05 and M1R-03 fixed; M1R2-01 and M1R-01 partial until M1R3-01.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M1R3-01 | High | Compose also selects volumes by project labels, so a legacy-named volume with the project's labels escaped the launcher's two-name check | Root fix in the next commit after 18952a6: refuse any project-labeled volume other than the two expected names; `verify-disposable` regression (16/16) |
| M1R3-02 | Medium | The entrypoint probe ran Artisan, which refuses by itself, so removing the entrypoint check wouldn't fail the test; the marker probe only tried owner-qualified CREATE | Root fix: the entrypoint probe runs `true` and requires exit 2; plain and owner-qualified `CREATE SCHEMA` probed as the runtime login and `kufang_app` |
| M1R3-03 | Low | The PostgreSQL log threshold also hides WARNING/ERROR operational messages, such as transaction-ID wraparound warnings | Deferred to M6: monitored transaction-ID age and DB health checks |

## Review M2R (M2 at `85e3a3e`, reviewer codex_ws3, task `cffdc039`; first attempt `1a06b184` stopped on a usage limit)
Verdict: don't merge. Root accepted all seven; rulings in D-060.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M2R-01 | High | Old full-path place aliases confirm hidden ancestry | Fix: aliases record ancestor IDs and match only when those are currently visible |
| M2R-02 | High | Grant reads expose place UUIDs the caller can't read | Fix (D-060): whole grant document 404 when any scope is hidden |
| M2R-03 | High | Keyed preference replay returns a now-hidden parent and path | Fix: recheck every disclosed place before replay; ancestor-revocation test |
| M2R-04 | High | Ready report page shows a currently hidden unit's asset tag | Fix: apply D-051 to the display lookup; frozen report authorization unchanged |
| M2R-05 | Medium | Item scan doesn't stage one unit with undo (SCN-02) | Fix: quantity-one staging and guarded undo; repeat-scan test |
| M2R-06 | Medium | An explicit destination override follows the default after reopen | Fix (D-060): reopened lines keep their concrete `to` |
| M2R-07 | Medium | M1-valid codes containing `/` can collide in the M2 path backfill | Fix (D-060): migration refuses with a diagnostic; `/` forbidden in new codes |

### Root UI notes from the M2 screenshots (`85e3a3e`; for M3 UX-01/02)
- **RN-M2-01 · Low:** on desktop, the holdings `状态` and `有效期` columns are squeezed until each character wraps onto its own line. Give short columns `white-space: nowrap` and a minimum width.
- **RN-M2-02 · Low:** the account page shows `./kufang/run …` operator commands. On staging and production the operator runs the deploy script's `operator` verb, so the page should show the command for the running profile (configurable).
- **RN-STG-01 · Medium (M6):** the deploy trusts one Traefik IP (`KUFANG_EDGE_PEER`), but Traefik's address on the shared edge network is dynamic (the network has no user-configured subnet, so it can't be pinned without recreating the network and ERPNext staging's attachment). If Traefik restarts on a new address, v2 stops trusting the forwarded scheme and sign-in can fail (fails closed). Recovery: update the peer in the private `.env` and recreate web. M6: pin the edge address or trust the edge subnet only for that network.
- **RN-STG-02 · Low (M6):** `deploy.sh` defaults the project and router to `kufang-staging`, which collides on the shared host with ERPNext staging's project and router. The first deployment used `kufang-v2` overrides. M6: change the defaults to `kufang-v2` and say so in the runbook.
- **RN-STG-03 · Low (M6):** public responses carry no HSTS or CSP headers and reveal the nginx version. M6 hardening: add them at the app's nginx (not the shared edge).

## Review M2R2 (M2R fixes `85e3a3e..eaa1da4`, reviewer codex_ws5, task `142fa802`)
Verdict: don't merge. M2R-01, 02, 03, 04, 06 and 07 fixed; M2R-05 partially fixed. Five new receipt-editor scan defects, all accepted by root:

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M2R2-01 | High | An item scan increments a row for another destination (match by item only) | Fix: reuse a row only when item and active destination match; otherwise a new row at the active destination |
| M2R2-02 | High | A scan adds one entry unit (e.g. a box of 10) on an existing row but one base unit on a new row | Fix: always stage one base unit; use a separate base-unit row when the entry unit can't represent it exactly |
| M2R2-03 | Medium | A repeat lot scan appends a blank allocation; choosing the same lot duplicates it and confirmation fails `ALLOCATION_MISMATCH` | Fix: merge into the existing allocation for the same lot; test save and confirm |
| M2R2-04 | Medium | Undo is cleared before a save succeeds; a rejected save loses it | Fix: disable undo while saving; discard only after success |
| M2R2-05 | Medium | A serial-scan row freezes the active row's resolved destination even when that row uses the default | Fix: carry default-vs-explicit; resolve `to` at save |

### Root gate finding (2026-12-05)
- **RN-GATE-01 · Medium · fixed in `5f9506b`:** `scripts/m-gate.sh` sets `KUFANG_USE_EXISTING_IMAGE=1`, so a rerun under the same `KUFANG_STACK` reused that stack's dev tools image from an earlier commit. At `eaa1da4`, production-test Pest ran the 155 tests of `85e3a3e` instead of 162. The dev profile (fresh dev image, same test selection) and every runner check (fresh profile images) were valid. M1 evidence is unaffected for the same reason: dev Pest and the runners were fresh at `b954840`. The gate now removes a stack's images left from earlier runs before it starts.

## Review M2R3 (scan fixes `5f9506b..9ef8a86`, reviewer codex_ws5, task `cf9dea5f`)
Verdict: hold. M2R2-02, 04, 05 fixed; M2R2-01 and 03 partial. Root replaced the merge design (D-061) instead of patching it again.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M2R3-01 | High | Default-bound and explicit rows at the same place merge on scan | Removed by D-061 (no merging) |
| M2R3-02 | High | Repeated scans pool units into the first unassigned lot allocation; a wrong lot split can post | Removed by D-061 (one row and allocation per scan) |
| M2R3-03 | Medium | After a reuse, the active row stays on the old item and the next lot scan is rejected | Removed by D-061 |
| M2R3-04 | Medium | The async lookup stages against whichever row is active when it returns | Fix (D-061): capture the row at scan start; discard if it changed |
| M2R3-05 | Low | `addQuantity` rejects `1.0000000` | Fix: normalize trailing fractional zeros |
| M2R3-06 | Low | `unitScales` survives a grant revocation on partial reloads | Fix: recompute on every receipt response; `null` without `catalog_read` |

## Review M2R4 (D-061 at `ecab5eb`, reviewer codex_ws3, task `3fd74bcd`)
Verdict: don't merge yet. Row merging is gone; M2R2-04/05 and M2R3-04..06 fixed. Root added a general binding rule to D-061.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M2R4-01 | Medium | The top-level scanner still merges a lot into an existing allocation | Fix (D-061 addendum): the scanner assigns only to the bound empty allocation; merging only in the explicit picker |
| M2R4-02 | High | A delayed lot lookup applies to whichever allocation now has that index or is the first blank | Fix: stable allocation keys bound at start; discard if changed |
| M2R4-03 | High | After undo, the next scan falls back to another row's destination | Fix: undo restores the source row as active, otherwise none |
| M2R4-04 | Medium | Save or confirm can overtake a pending scan | Fix: draft-level pending scans block save and confirm |

## Review M2R5 (scan binding `ecab5eb..06aadcb`, reviewer codex_ws5, task `70f54d12`)
Verdict: hold. M2R4-01..04 fixed. Root set editor rules and a loop bound (D-062).

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M2R5-01 | High | A late in-editor item-create response overwrites a row that a lot scan already changed | Fix (D-062 rule 2): bind to the row revision; keep the item for explicit selection |
| M2R5-02 | High | The camera keeps detecting after the scan panel collapses and stages at the focused row | Fix (rule 3): stop detection on collapse; settle pending lookups |
| M2R5-03 | Medium | An exact barcode scan in the lot picker auto-merges into an existing allocation | Fix (rule 4): explicit selection before any merge |
| M2R5-04 | Medium | The camera marks a new code as held while busy and silently drops it | Fix (rule 3): handled only once accepted; rescan feedback |
| M2R5-05 | Medium | Switching allocation pickers silently cancels a pending scan | Fix (rule 5): message on cancellation |
| M2R5-06 | Medium | After a successful save the editor re-enables before reload; a scan then disappears | Fix (rule 1): lock through navigation |

## Review M2R6 (D-062 confirmation `06aadcb..26f4d99`, reviewer codex_ws3, task `1df5efe5`)
Verdict: hold, static review only. M2R5-01..05 fixed; M2R5-06 fixed for a navigation that replaces the document. Root disposition under the D-062 loop bound: all five are front-end editor findings with no backend, authorization, contract or data-integrity effect (the server still enforces every check, and v2 on staging is not the system of record), so they **go to the M3 backlog** and are the first M3 editor items. M2 does not wait for them.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M2R6-01 | Medium | A pending optional attribution lookup blocks save and confirm, with no cancel control | M3 backlog (first items): cancel with a visible message when the operator proceeds |
| M2R6-02 | Medium | Lowering the barcode or closing the camera clears ambiguous scan choices while the panel stays open | M3 backlog: keep displayed choices until selection, cancel or collapse |
| M2R6-03 | Medium | Removing a row before submitting its open item form makes Create a silent no-op | M3 backlog: create with a stale target and show the stale-target notice |
| M2R6-04 | Medium | A navigation that leaves the document in place (stopped load, 204) strands the editor lock with no recovery | M3 backlog: offer a retry of the navigation while keeping the editor locked |
| M2R6-05 | Medium | A stale attribution binding returns before 401 handling, skipping the login redirect | M3 backlog: handle 401 before the stale guard (one-line fix). Client-side only; the next request still gets 401 |

**Also M3 backlog (pre-existing, from M2R6):** attribution choices can populate for a superseded query; a stationary camera code seen with no active row isn't retried after a row is selected.

## Review M5R (intake `main...5c406c8`, uploads `v2-path` e667e94; reviewer codex personal, task `9d6bb9c5`)
Verdict: don't merge. All ten accepted. Server fixes go to the ws4 worker; client and uploads fixes to the ws3 worker.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M5R-01 | High | An intake-staged PDF or WebP can be attached as native event evidence, get a thumbnail job and be served inline | Fix: native evidence admits JPEG/PNG only; PDFs are always download-only (second check at delivery) |
| M5R-02 | High | Replay authorizes the latest opening before the accepted-version lookup, so a later opening with hidden scope blocks an authorized exact replay | Fix: replay reauthorizes the submitted and retained document only; current-holdings discovery only for a fresh apply |
| M5R-03 | High | Predecessor checks include unscoped item media from the prior plan without authorizing it (FILE_REQUIRED leaks a hidden item) | Fix: keep exact media dependencies per opening; authorize item/place scope before checking bytes |
| M5R-04 | High | The uploads wrapper accepts `--env production` once a credential file exists | Fix: refuse production outright in this milestone; when allowed later, require the exact production plan approval on apply and recovery |
| M5R-05 | Medium | An intervening native replacement resets the reviewed source opening time | Fix: resolve the room-level source anchor independently of the immediate predecessor |
| M5R-06 | Medium | An imported observation can link to another room's target for the same item | Fix: check reviewed keys against the observation's own room target; two-room test |
| M5R-07 | Medium | A catalog dependency cycle can return INVALID_FIELD before APPROVAL_REQUIRED | Fix: compute order at its business stage; combined test |
| M5R-08 | Medium | Reconciliation fails when the register has both an item's canonical code and an alias | Fix: coalesce resolved aliases to one item UUID; test |
| M5R-09 | Medium | The staging runbook's reconcile example omits `--accepted` and would exit 3 | Fix: show the accepted artifacts in the example |
| M5R-10 | Medium | No reusable procedure builds the snapshot seed from current uploads data | Fix: reusable snapshot builder in the client with synthetic tests, plus the private cross-check procedure in the runbook |

## Review M5R2 (fix confirmation `5c406c8..8222aa1`, uploads `e667e94..6c7db71`; reviewer codex personal, task `fbb53d2e`)
Verdict: don't merge. M5R-01..09 fixed. M5R-10 partial: the snapshot builder feeds the staging seed, so its gaps block. Server fix → ws4 worker; client fixes → ws3 worker.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M5R2-01 | High | The snapshot accepts stale cover or gallery bytes when the attachment count is unchanged | Fix: compare projected media with the current catalog export's per-attachment identity where it exists. Where the export lacks identity, mark the item's media "projected, unverified against current". The builder refuses unless the reviewer passes an explicit acknowledgement flag, and the report counts it as an explained gap |
| M5R2-02 | Medium | Malformed `disabled: "false"` strings pass and generate a retirement | Fix: validate source field types before comparing or using them |
| M5R2-03 | Medium | Stock on an explicit shelf is rejected | Fix: map a shelf to a native shelf holding inside its parent room's complete target; reconcile the register at room level |
| M5R2-04 | Medium | Archive scanning opens encrypted or oversized members before checking them; uncaught error | Fix: validate members before decompressing, bound the work, return a structured error |
| M5R2-05 | Medium | Live reconciliation lost batched lookups (one call per code; trips the 120/min token window) | Fix: restore bounded batches; split only on missing selectors or duplicate resolved identities |
| M5R2-06 | Medium | A never-accepted lower version runs latest-opening discovery before the stale-version check (NOT_FOUND instead of STALE_VERSION) | Fix: classify stale versions under the plan guard and authorize submitted and retained scope before current holdings |
| M5R2-07 | Low (contract issue) | A retired item needs separate create and retire steps, so the synthetic snapshot splits into two parts under the real bounds | Root ruling (clarifies D-065): a split is allowed where the plan bounds **or native operation ordering** require it. The report states each split's reason |

**Root note RN-M5-01 · Low (accepted for staging):** the uploads catalog export records only an attachment count, so the snapshot can't verify any of the 559 items' projected cover and gallery bytes against live ERPNext. The staging seed runs with `--accept-projected-media`, and the report counts each item as an explained gap. ERPNext stays authoritative (D-055). Before any production use of v2, the export must carry per-attachment identity (digest or file URL).

## Review M5R3 (confirmation `8222aa1..ca5a71e`; reviewer codex personal, task `1d25cccc`)
Verdict: don't merge. M5R2-02, 04, 05, 06 and 07 fixed; 01 and 03 partial. Root disposition per D-066.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M5R3-01 | High | A current descriptor with only `file_name` verified a stale projected gallery without acknowledgement | Fixed by root: only a file URL or digest verifies identity; regression test fails before the fix |
| M5R3-02 | Medium | Separate direct-room and shelf register rows for one item give SNAPSHOT_MISMATCH (fails closed) | M6 backlog (D-066) |
| M5R3-03 | Medium | A valid 1,000-item basis response can exceed the client's 16 MiB read limit (fails closed) | M6 backlog |
| M5R3-04 | Low | A BZIP2 ZIP is rejected (fails closed) | M6 backlog |
| M5R3-05 | Low | The attachment matcher recurses past Python's limit on 1,001 descriptors (fails closed) | M6 backlog |
| M5R3-06 | Low (pre-existing) | The packer ignores the 16 MiB JSON bound (fails at plan generation) | M6 backlog |
- **RN-STG-04 · Medium (server half fixed in M4 with a bounded 1-second permit wait and logging; client retry in M6, D-072):** during the staging seed, intake evidence uploads returned an unlogged `503 RETRYABLE` once the thumbnail worker was busy. `Media.php` takes the single image-decoder permit with a non-blocking `flock`, and derivative jobs hold the same permit, so uploads collide with thumbnailing. The client retries only 429, so the apply stopped (no partial effects; an exact-request recovery succeeded). Workaround used: stop the worker during the seed and restart it after. M6: give uploads priority, or make the permit wait with a bound; have the client retry a `RETRYABLE` evidence upload with backoff; log permit refusals.

## Review M3R (`main...192bca7`; reviewer codex personal, task `eb11313c`)
Verdict: don't merge. Static review; no tests were run. Every finding is assigned to a fix worker.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M3R-01 | High | Approval page props expose the UUID and asset tag of a proposed serial that has since moved out of the reviewer's scope (D-051, M3 §A) | Fix F1: apply the current-custody check to every required approval row before building props; regression test |
| M3R-02 | High | Count preview and the first draft review accept a hidden required baseline row (a serial now in a hidden room) and persist a count that the owner then reads as 404 (M3 §C) | Fix F1: authorize every required baseline reference at the cutoff under the guards before persisting or returning; native and draft preview tests check for opaque 404 and zero writes |
| M3R-03 | Medium | Print page props still carry the raw `Posted` prop with an unreadable lineage `originalId` (M3 §E) | Fix F1: build print `data` from the scope-filtered representation; assert the full Inertia response omits the ID |
| M3R-04 | Medium | The web role has table-wide INSERT on `record_pdf`, including `artifact_digest`, and any outbox row is accepted as the job reference (M3 §I) | Fix F2: column-level INSERT for intent fields only; validate outbox topic, actor and effect identity; role test denies artifact assignment by `kufang_app`. The migration isn't deployed anywhere yet, so editing `000009` in place is allowed |
| M3R-05 | Medium | `/loans/{E}/settle` posts directly to `/settlements`, bypassing the saved-draft workflow (M3 §C) | Fix F3: seed the shared settlement editor from the authorized checkout allocation; test save, resume and confirm |
| M3R-06 | Medium | A saved correction draft is read-only on `/drafts/{id}`, so it can't be revised on another device (M3 §B) | Fix F3: mount the correction editor with the saved input and version; test second-device edit and stale-version finalization |
| M3R-07 | Medium | Loan and count editors cancel lookups silently, and drop a 401 when the binding is stale (D-062 rule 5) | Fix F3: route lookup replacement through the shared cancellation; handle 401 before the binding check; delayed-response tests |
| M3R-08 | Medium | Printed split allocations repeat the line's entered quantity on every allocation row (M3 §F) | Fix F2: show entered quantity and conversion once per line, with per-allocation base quantities; assert content for a split-lot receipt in HTML and PDF |

## Review M3R2 (confirmation `192bca7..740f6a6`; reviewer codex personal, task `bd697c47`)
Verdict: don't merge. M3R-03, 04 and 05 are fixed. M3R-06 and 08 are fixed in their main path, with the follow-ups M3R2-03 and 05 below. M3R-01, 02 and 07 are partial. The loop is bounded by D-068.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M3R2-01 | High | Approval writes (approve, propose and replay) skip the current-custody check that GET now applies. A reviewer holding the ID can reach the basis or digest checks after the serial moved to a hidden room (CONTRACTS §3 visibility for GET and approve) | Fix G1: share approval scope discovery between reads, proposals and finalization; include the stored basis references on approve and replay; recheck custody under the guards before stage 5 |
| M3R2-02 | High | Count preview checks hidden rows after action, identity and version checks, so it returns 403 or 409 where the required answer is 404 (CONTRACTS §3 stage 4 before stages 5 and 6) | Fix G1: determine the required rows at the guarded cutoff and check their visibility before identity, version, action, phase or time errors; keep the +5-minute clamp; add combined-failure tests for native and first draft-review paths |
| M3R2-03 | Medium | After reapplying recovered input and saving, the correction page's own `dirty` flag still disables confirm and approval | Fix G3: use the workflow flag for correction drafts; extend the two-device test to reapply, save and confirm in one visit |
| M3R2-04 | Medium (pre-existing) | Removing the count damage-source picker cancels its lookup with no message (D-062 rule 5) | Fix G3: notify the parent editor on picker removal; delayed-response test |
| M3R2-05 | Low | Allocation rows after the first lose the item name, so a split line continuing onto a new PDF page shows unlabelled rows | Fix G2: keep the item name on every allocation row and show the entered quantity and conversion once per line |

## Review M3R3 (final confirmation `740f6a6..95d9006`, D-068 scope; reviewer codex personal, task `f1155076`)
Verdict: don't merge. M3R2-01, 03, 04 and 05 are fixed. M3R2-02 is partial: fresh previews are correct, but receipt-retry handling has the two gaps below. Both block under D-068 (contract error order; hidden data).

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M3R3-01 | Medium | A changed count retry returns 404 instead of 409 `KEY_CONFLICT`, because inventory gathered for locking enters the read-scope check (CONTRACTS §3: recheck read scope for submitted targets and independently for stored targets) | Fix H1: keep lock-only inventory out of the visibility set; check submitted cutoff rows and stored count rows independently |
| M3R3-02 | High (narrowed from pre-M3) | An exact count replay checks custody unit by unit without the guards, so a concurrent custody swap can return a count with a required unit that was never readable. Before M3 the replay didn't check custody at all | Fix H1: discover the stored rows, take the place and master guards in the existing order, and check custody and replay while holding them; concurrency test |
| M3R3-03 | Low | A page break inside one allocation row doesn't repeat the item label | M6 backlog (D-068) |

After H1, root verifies with the red-then-green tests, the full gate and its own reading of the diff, plus one confirmation limited to M3R3-01/02. Further findings follow D-068.

## Review M3R4 (confirmation of M3R3-01/02, `95d9006..de3363e`; reviewer codex personal, task `7f73a841`)
Verdict: merge. M3R3-01 and M3R3-02 are fixed. The lock order is unchanged. The adjacent callers keep their custody checks. All three regression tests would fail without the fix.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M3R4-01 | Low | No test of a changed draft-review retry where the submitted and stored count IDs differ and each side's custody is hidden independently | M6 backlog (D-068) |

## Review M4R (`main...e598739`; reviewer codex personal, task `5c7202b7`)
Verdict: don't merge. Static review; no tests were run. Every finding goes to the M4R fix round (ledger 9.3) under D-071.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M4R-01 | High | Unscoped activity exports: selection needs `manage_people`, but the retained dependency check needs only global `report`, so a revocation can publish a narrower file or keep serving the label (M4 §D) | Fix G1: one activity authorizer for selection and retained dependencies; revocation tests before execution, publication and download |
| M4R-02 | High | Document exports keep only place, activity and attachment dependencies; a serial moving to a hidden room hides the receipt, yet a queued export omits it silently and a rendered one still publishes and serves it (M4 §D, D-051) | Fix G1: persist required document dependencies; recheck whole-record access at execution, publication and download under guards; custody-loss test |
| M4R-03 | Medium | Default reconciliation signs the cursor before filling the default period, so page two returns 422 at `/cursor` (M4 §A) | Fix G3: resolve the period before building and checking the cursor; follow-the-cursor test with stable totals |
| M4R-04 | Medium | Cover supersession doesn't take the digest guard the ZIP publication holds, so a ready export can reference a detached cover (M4 §D) | Fix G1: serialize supersession and publication through a shared guard; force both lock orders in a test |
| M4R-05 | High | Export caps are enforced after rows and group totals are materialized; one statement timeout, deadline checked after save/close; 50k-row CSV peaked at 154.5 of 160 MiB (M4 §D) | Fix G2: budgets during retrieval, bounded spill, one attempt deadline across retrieval and rendering; long-text, many-group measurement under the staging cap (D-071) |
| M4R-06 | Medium | The worker authorizes unlink from a horizon copied into the database, so a removed setting can still delete bytes (D-069) | Fix G3: require the worker's current deployment setting at unlink; test removing it with cleanup queued |
| M4R-07 | High | The runbook and generic rollback still allow an image-only M4→M3 downgrade; M3 would leave M4 jobs pending and write galleries and covers without M4 rows (D-070) | Fix G3: matched image + database + media restore procedure in the runbook; guard the rollback command against a live M4→M3 downgrade, counting scheduler writes as M4 data |
| M4R-08 | Medium | Sign-out skips the browser unsubscribe in a tab without the CSRF record and swallows both cleanup failures, so push can continue after the session ends (M4 §F) | Fix G3: unsubscribe locally on every sign-out path and retire the identified device in the authenticated logout; fresh-tab, failure and second-device tests |

Reviewer's additional test gaps, assigned with the fixes: cover supersession during ZIP publication (G1), custody loss during a document export (G1), an archive pin racing cleanup (G3), two simultaneous digest schedulers (G3), and an assertion of the reauthorized page state in the media browser-back case (G3). Four runs per forced concurrency schedule were judged sufficient for the orderings they control.

## Review M4R2 (D-071 confirmation `e598739..5618ac9`; reviewer codex personal, task `1706a559`)
Verdict: merge with fixes. Static review; no tests were run. M4R-01, 02, 03, 04, 06 and 07 fixed; M4R-05 and M4R-08 partial (their remainders are M4R2-01, 03 and 04). Blocking under D-071: M4R2-01, 02, 05 (fix round ledger 9.6).

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M4R2-01 | High | Sign-out in a fresh tab (shared cookie, no tab-local CSRF record) skips the server logout, so the session and cookie survive and the next protected visit shows the previous operator's data; a failed local unsubscribe also leaves the device enabled | Blocking (leaks hidden data). Fix: complete fresh-tab logout server-side (same-session CSRF recovery or an equivalent safe path); assert the old cookie then gets 401 and the second device stays enrolled |
| M4R2-02 | Medium | Reconciliation applies the future-period check before cursor validation, so a malformed cursor with a future period returns `INVALID_TIME` at `/from` instead of `INVALID_FIELD` at `/cursor` (M4 §A, CONTRACTS §3 order) | Blocking (contract error order). Fix: resolve defaults, validate the cursor, then the period time check; combined-invalid test |
| M4R2-03 | Medium | The projected-text budget (512-byte minimum row charge, +1,536 when grouped, 12 MiB) caps ordinary exports far below the frozen format caps: about 7,000 ungrouped CSV rows and 3,800 grouped rows with short notes; fails closed with `LIMIT` | M6 backlog (D-071): spill ordered rows and group state incrementally and measure short-note success at both caps, or raise a CONTRACT ISSUE with the measured limits. Real staging data (655 holdings) is far below the effective ceiling |
| M4R2-04 | Medium | The shared export deadline can't interrupt a CSV write blocked on storage, or a publication rehash/fsync | M6 backlog (D-071): cancellable, deadline-bound storage I/O; stalled-storage test |
| M4R2-05 | High | After a permitted image-only rollback to M3 the M4 migrations stay recorded, so M3 gallery and cover writes miss M4 metadata and the next M4 activation skips the backfill; the gallery disappears from the all-scopes view and the old cover's retained original is unreachable | Blocking (loses operator files from view). Fix: forward activation reconciles missing M4 media metadata idempotently before writers reopen; rollback → M3 media writes → M4 activation test that reads the gallery and retained cover |

## Review M4R3 (narrow D-071 check of M4R2-01/02/05, `5618ac9..235aff4`; reviewer codex personal, task `bef7fe5c`)
Verdict: don't merge until M4R3-01 is fixed. M4R2-01, 02 and 05 fixed, each with a regression that fails on revert. The logout-only proof can't be obtained or redeemed cross-site and replaces CSRF only on `DELETE /session`; sign-out still unsubscribes the browser locally through `requireLogin()` (M4 §F).

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M4R3-01 | Medium | A malformed cursor with a future `asOf`/`asOfDay` returns `INVALID_TIME` at the cutoff field before `INVALID_FIELD` at `/cursor` (CONTRACTS §3 order); also present at 5618ac9 | Blocking (contract error order). **Fixed by root in `49e7c98`**: the cutoff is derived without the time check for the cursor digest and validated after the cursor; new test covers `asOf`, `asOfDay` and reconciliation, fails on 235aff4 (`INVALID_TIME` instead of `INVALID_FIELD`), passes on 49e7c98 |
| M4R3-02 | Low | A modified same-origin caller holding the logout proof can submit another of the account's device UUIDs and stop that device's push | M6 backlog (D-071): bind logout device retirement to proof of this browser's enrollment; test that another same-account UUID stays enabled |

## Root staging check after the M4 release (2026-12-06)
| ID | Severity | Finding | Disposition |
| --- | --- | --- | --- |
| RN-STG-05 | High | The M4 scheduler runs as `kufang_worker_runtime`, which had no privilege on `public.cache`. `schedule:run` reads its interrupt signal there, so every run failed with 42501 and media maintenance and the expiry digest never ran. No gate ran the scheduler with the database cache: the schedule test used `CACHE_STORE=array`. | Fixed by root: migration 000012 (`SELECT, DELETE` on `public.cache`) and a scheduler test under the worker role that checks both commands committed. Reviews SCHED (3 findings, all fixed in 46e4c8b) and SCHED2 (merge). Merged as 76fb40e and deployed to staging |

## Root staging check after the M7 release (2026-12-10)
| ID | Severity | Finding | Disposition |
| --- | --- | --- | --- |
| RN-STG-06 | High | Every 5-minute checkpoint failed from 17:14Z with "WAL proof exceeded its deadline", before the M7 release. `verify_wal` (`kufang/ops/backup/backup.py`) reads back every WAL segment since the start of the base full backup within 240 s. Checkpoints force segment switches, so the range grows about 12 segments an hour and passed the deadline at about 688 segments (2.5 days after the Sunday full). The weekly full comes too late, so the combined watermark goes stale for about a day each week | Mitigated: root ran a full backup (`20261210-203405F`) and a checkpoint at 20:35Z; both verified. Recurs about 2026-12-13 05:00Z. Fix before production with M6M-09: bound the proof to WAL since the latest verified point, or take a full or differential base often enough |
| RN-STG-07 | High | The POSIX backup repository on the staging host grows by about 950 MB of WAL a day and no timer runs expiry. Repository 6.3 GB, host free disk 3.9 GB (shared with ERPNext staging), so the disk fills in about four days. `backup-pitr expire` verifies the oldest surviving point in scratch volumes (DB plus 3.1 GB media), which itself does not fit | Open, owner decision: grow the host disk, move the repository off-host, or lower the WAL rate (checkpoint interval); then schedule expiry |
| RN-STG-08 | High | **Verified on staging, 2026-12-11 01:06Z.** Bounded WAL proof races archive_command for the just-switched segment. Readback ran before PostgreSQL archived the segment, and the failed proof cleared the recovery catalog. | **Verified on staging, released 2026-12-11 (53c4264, then 797ce3c).** Wait while PostgreSQL has a pending push (`.ready`). Read back archived (`.done`), recycled or removed segments, and accept markerless local WAL once the repository returns the exact segment size. Allow retries within the proof deadline. Archiver stats are advisory, and no sample starts in the last 10 seconds of the deadline. At the deadline, report the waiting segment and the last available archiver failure observation, or point to the archiver log. Normalize the `pg_switch_wal()` return position when it lands just after the next segment's long page header. [Checkpoint proof](../../kufang/ops/backup/backup.py) · [Regression tests](../../kufang/ops/backup/test_recovery.py) |
| RN-STG-09 | High | **Verified on staging by root, 2026-12-11.** Every 5–10 minute checkpoint inserted about 4,730 recovery roots. The table reached 2.5 million rows and about 660 MB with indexes. `pg_waldump --stats` attributed about 94% of WAL to B-tree insert full-page images on the root indexes. The pgBackRest repository received about 1.7 GB/day on a 38 GB host with 6 GB free. | **Verified on staging, released 2026-12-11 (797ce3c): 4,730 spans, root table dropped, checkpoints verified.** Migration 000018 backfills one presence span per legacy digest and drops the old table and indexes. Checkpoints write spans on membership changes. Expiry and reclaim guard the digest union, including closed spans retained by the oldest cutoff. [Migration](../../kufang/database/migrations/sql/000018_m6_recovery_root_spans.sql) · [Catalog controller](../../kufang/ops/backup/backup.py) |

- **Verified · RN-STG-09 residual accepted by root (2026-12-11).** The migration fixture proves 000018 takes the recovery admission lock, not that it takes it before the backfill. Lock order was verified by the final review from source and by a two-session PostgreSQL check, in which the fixed migration waited for a late legacy publisher and kept its roots.

- **Verified locally · RN-STG-06.** Checkpoints list the entire required archive range, compare the verified prefix's object names and stored sizes, and read back the previous endpoint and newer segments. The proof and scratch restore pin the latest compatible full or differential base. Scratch restore checks the pinned archive range before replay. The endpoint cache uses the existing status volume and verified catalog. A disposable PostgreSQL 18.7 and pgBackRest 2.60.1 run rejected an interior WAL gap at checkpoint and before restore. On 599 synthetic idle WAL segments from a differential, named replay took 37.856 seconds and timestamp replay took 38.371 seconds, within the existing 120-second bound. Staging verification is pending. [Checkpoint and catalog](../../kufang/ops/backup/backup.py) · [Scratch replay](../../kufang/ops/backup/restore.py)
- **Verified · RN-STG-06 residual accepted by root.** The cached WAL endpoint in `wal-proof.json` is bound to a registered manifest digest. The cache is trusted without cross-checking its endpoint against the manifest contents. Tampering requires write access to the DB side's private status volume. [Cache validation](../../kufang/ops/backup/backup.py#L251) · [Status volume](../../kufang/ops/backup/compose.yml#L21)
- **Verified locally · RN-STG-07.** Under D-090 the DB entrypoint validates the archive timeout as integer seconds from 60 to 300, with a 60-second default. POSIX recovery checks that the supplied role files agree on full retention, and expiry uses that value. The local POSIX drill verified PostgreSQL at 300 seconds and completed expiry with all three roles set to 14 days, including the oldest-point restore and a fresh combined checkpoint. The staging runbook specifies weekly expiry after Sunday’s full. Staging rollout and scratch disk headroom remain open. [Settings](../../kufang/ops/backup/settings.py) · [Staging timers](../../kufang/deploy/README.md#m6-physical-backup-and-health)

## Review M6R (`main...8c26a4f`; milestone reviewer claudeAgent opus, security reviewer claudeAgent opus; no Codex credits)
Verdict: no blocker, no critical or high. Batched posting (c55d7d3) is sound: one global lock order, the same error order, and no ids zipped from `RETURNING`.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M6R-01 | Important | The upload helper's 10 s budget aborted a single slow transfer | Fixed in `2767759` (budget stops only new retries); Playwright slow-upload case fails on revert |
| M6R-02 | Important | Harness upload latency started at the first attempt, leaving out thread-pool queueing | Fixed in `a46a3ab` (measured from the scheduled offer; queue time reported) |
| M6R-03 | Minor | Export cleanup could delete a generation whose publish commit was landing | Fixed in `823eb5e` (row lock; commit and rollback outcomes tested) |
| M6R-04 | Minor | Public `/ready` is costly and unbounded; stale probe files | nginx budget in `8d12572` (+ trailing-slash spelling, M6R2-N1); stale-file sweep in `faa7d6d` |
| M6R-05 | Minor | Drill reconciliation collapsed duplicate legs and holdings | Fixed in `4f9fcef` (full sorted tuples) |
| M6R-06 | Minor | The load observer could die silently | Fixed in `a46a3ab` (all exceptions recorded, liveness and 90% coverage gate, final memory.events) |
| M6R-07 | Minor | The load gate ignored other topics, deadlocks and missing classes | Fixed in `a46a3ab` (+ drain deadlocks, M6R2-N4) |
| M6R-08 | Minor | c55d7d3 edge cases untested | Tests in `7a896c6`; exclusive-lock concurrency case M6R2-N5 |
| M6R-09 | Nit | Readiness schema check depended on collation order | Fixed in `faa7d6d` |
| M6R-10 | Nit | Backup window fixed at 02:00–04:00 UTC | Documented in `9d18d94` |
| M6S-01 | Medium | The pgBackRest repository server reachable from the DB container returns any repository option (cipher pass, S3 keys) and permits repository writes and removals | D-076: accepted for staging; must close before production cutover. Docs corrected in `9d18d94` and M6R2-N6 |
| M6S-02 | Low | Public `/ready` flood can mark the container unhealthy | Fixed by root in `8d12572` (2 r/s, burst 10, loopback healthcheck exempt) |
| M6S-03 | Low | `/index.php/` prefix bypassed the nginx ops-route block | Fixed by root in `8d12572`; mutation-checked |
| M6S-04 | Low | An S3 checkpoint manifest could be overwritten | Fixed in `29bf31e` (+ null-stat handling, M6R2-N2) |
| M6S-05 | Low | Expiry and restore run as root with default capabilities | D-076: must close before production |
| M6S-06 | Low | The ops bearer is no boundary inside the web container | D-076: accepted; documented in `9d18d94` |

## Review M6R2 (fix confirmation `9aa0448..30536a1`; reviewer claudeAgent opus; codex_ws2–ws4 out of credits)
Verdict: no blocker. R1–R3, R5–R7, R9, R10, S-F3 and S-F6 fixed. The new findings follow.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M6R2-N1 | Important | `/ready/` skipped the nginx budget and still reached the route | Fixed by root: regex location for every spelling; the ingress check floods each spelling separately |
| M6R2-N2 | Important | The S3 manifest check assumed a non-zero exit for a missing object | Root verified in the backup image that rclone 1.60.1 exits 3 for a missing local or crypt object. Manifest and media-object lookups now share one stat helper: exit 3/4 or exit 0 with `null`/empty is missing, and other failures refuse a manifest write. Tests cover each missing and failure response (`c43aab9`) |
| M6R2-N3 | Important | Steady runs gained CSV and image offers that the frozen schedule lacks | D-076 ruling 1: kept as a stricter amendment |
| M6R2-N4 | Minor | Deadlocks during the drain and late counter publication were missed | Fixed by root: the deadlock delta is read again after the drain |
| M6R2-N5 | Minor | The concurrency test used only shared item locks | Fixed in `4f26745`: opposite-order intake catalog updates take exclusive item locks (3 repetitions); removing the item sort fails it with a deadlock. Full Pest 471 cases / 15,808 assertions |
| M6R2-N6 | Minor | The S-F1 doc named only the cipher pass | Fixed by root: any option, including S3 keys |
| M6R2-N7 | Nit | The drain waits on all topics | D-076 ruling 5: accepted |

## Review M6R3 (final review `main...4f26745`, confirmation at `984ed87`; reviewer codex_ws3)
Verdict at `4f26745`: don't merge until the S3 media lookup and the post-drain deadlock gate are fixed. Confirmation at `984ed87`: merge after the fresh-clone gate passes.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M6R3-01 | Important | A new media object whose stat returned exit 0 with `null` or empty output crashed `copy_from_live` before manifest publication | Fixed in `c43aab9`: object and manifest lookups share one stat helper; readback checks size and SHA-256 before reuse and after upload |
| M6R3-02 | Minor | The load gate passed a report with no `runDeadlocks` | Fixed in `c43aab9`: a missing post-drain reading fails the gate; regression test added |
| M6R3-03 | Minor | A backend can publish a deadlock increment after the immediate post-drain read | Partly fixed in `c43aab9`: the final read follows an 11 s settle period. Live publication timing is unverified; accepted |
| M6R3-04 | Minor | The readiness ingress check could pass an unbudgeted spelling | Fixed in `c43aab9`: each spelling must start with 200, reach 503, return only 200/503, and every 503 carries nginx's `Retry-After: 1` |
| M6R3-05 | Minor | Manifest stat tests missed exits 3/4 and empty output | Fixed in `c43aab9`: parameterized missing and failure responses |
| M6R3-06 | Minor | Repeated N5 runs accumulate admission calls under a fixed token and source network | Fixed in `c43aab9`: fresh token id and a random /24 per run (dev and production-test only) |
| M6R3-07 | Minor | D-076 named M6S-02 for the expiry and restore hardening; the N5 row was stale | Fixed in `984ed87` (M6S-05) |
| M6R3-08 | Minor | RESULTS overstated observer coverage and the memory envelope | Fixed in `984ed87`: 175/181 and 236/238 samples, actual caps 2,944/3,072 MiB |
| M6R3-09 | Minor | Settle-period samples could lift an incomplete observation over the 90% floor | Fixed by root in `5a4766b`: coverage ends at the drain snapshot; the final deadlock read stays separate |
| M6R3-10 | Nit | M6R2-N2 pointed to a missing M6R3 entry | Fixed by this section |

## Root fresh-clone gate fixes (`984ed87..4dbcebb`; reviewer codex_ws3 approved `de0a7bb`)
The gate at `984ed87` failed on four items. All were fixed and the gate at `4dbcebb` passed in every profile.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M6G-01 | Important | Contract probe: `m6_recovery_root.point_id` used `ON DELETE CASCADE`; every foreign key must be NO ACTION | Fixed in `de0a7bb`: the cascade is removed and expiry deletes the expired points' roots explicitly in the same transaction and lock |
| M6G-02 | Minor | Browser M2R-06 still used the old destination-button name | Fixed in `de0a7bb` |
| M6G-03 | Minor | The new Letter print browser test expected 200 from `POST /receipts`, which returns 201 | Fixed in `de0a7bb` |
| M6G-04 | Nit | Pint: fully qualified `Str` in the N5 test | Fixed in `4dbcebb` |
| M6G-05 | Low | A database that applied the earlier M6 migration keeps the cascade | Accepted: only disposable local stacks ran it; staging upgrades from M4 and receives the corrected migration |

## Review M6M (media checkpoint fix `cb23c98..1b54dd1`; reviewer codex_ws3, three rounds)
The staging bootstrap showed that the media checkpoint re-copied and re-read every object on every run. Rounds: 1 at `311e1bb` (merge after fixes), 2 at `64719da` (merge after fixes), 3 at `1b54dd1` (merge, no new defects). Root added two findings from the staging release.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M6M-01 | High | S3 reused a readback proof keyed on name, size and second-precision `LastModified`, so a same-length replacement in the same second inherited the proof | Fixed in `325d769..64719da`: S3 reads back every inventory object in batches |
| M6M-02 | Medium | A corrupt verification index failed every later checkpoint before listing | Fixed: corruption quarantines the index and rebuilds from verified readbacks |
| M6M-03 | Medium | A hard-killed publisher released its lock while an rclone child kept transferring | Fixed: the lock fd is passed to rclone children, staging is per attempt and purged only under the lock, S3 manifests use `If-None-Match: *` |
| M6M-04 | Medium | POSIX block corruption that keeps device, inode, size and ctime would survive on a cached proof | Fixed: each checkpoint scrubs 64 MiB / 256 objects, oldest first; a failure invalidates the proof and repairs only from matching live bytes |
| M6M-05 | Low | The CLI readiness override worked in any app container | Fixed: honoured only under the `kufang_operator` database role |
| M6M-06 | Medium | A damaged primary-key index passed `quick_check` and still blocked every retry | Fixed in `1b54dd1`: `integrity_check` at open; extended corruption errors quarantine |
| M6M-07 | Medium | rclone 1.60.1 `move` deletes the destination before the rename, so an interrupted repair could lose an object an older manifest references | Fixed in `1b54dd1`: repairs publish with one `os.rename` over the object, with directory fsync |
| M6M-08 | Low | The post-repair digest check, S3 single-PUT/no-HEAD flags and the scrub count limit had no regression tests | Fixed in `1b54dd1`: each removal fails a targeted test |
| M6M-09 | Low | Staging: two checkpoint attempts that ran out of deadline returned `media: failed` with no reason in the proof or container logs | Open, before production. The incremental WAL proof addresses RN-STG-06. The media failure proof still reports generic failure. [Media broker](../../kufang/ops/backup/media.py) |
| M6M-10 | Low | The supervised `backup.py schedule` window (02:00–04:00 UTC) is evening in `America/New_York` | Open, before production: make the window per installation; staging timers already use 07:02 UTC (D-077) |

## Review M7SR — M7 spec pre-freeze (personal account, `bfa894c`, 2026-12-08)
| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M7SR-01 | Blocker | Evidence thumbnail metadata vs legacy byte policy differ | D-082.1: item covers only |
| M7SR-02 | Blocker | Multi-root export fence unspecified | D-082.2: single-root export |
| M7SR-03 | High | Resolved cutoff echoed into query turns live → historical | D-082.3 |
| M7SR-04 | High | groupKey token/revocation | D-082.4: dropped |
| M7SR-05 | High | Place tree across hidden intermediates; inherited `active` | D-082.5 |
| M7SR-06 | High | Field-level auth for search/sort/facets | D-082.6: narrowed + matrix |
| M7SR-07 | High | R09/R13 per-action rules | D-082.7 |
| M7SR-08 | High | R11 lineage joins | D-082.8: room + event only |
| M7SR-09 | High | Legacy pref write clears override; saved-view opt-in | D-082.9 |
| M7SR-10 | Medium | Error precedence and duplicate handling | D-082.10 |
| M7SR-11 | High | Group explorer infeasible; snapshot parity | D-082.4 |
| M7SR-12 | High | Thumbnail batch + document lens latency | D-082.11 |
| M7SR-13 | Medium | Export endpoint cells, loan history seek, recovery paths | D-082.12 |
| M7SR-14 | Medium | Dashboard drill-down overreach | D-082.13 |
| M7SR-15 | Medium | Staging-only compat; first-release cuts | D-082.14 |
| M7SR-16 | Medium | Inventory missed library primitives; UTable first | D-082.15 |
| M7SR-17 | Medium | Acceptance assertions too broad | D-082.16 |

## Review M7UX1 — root visual review of Phase 1 stock screenshots (`d2b1ba37`, 2026-12-08)
Compared with the original app's stock page at 1440×900 and 390×844 (`kufang2-data/m7-shots/phase1/`). The structure works: thumbnails, density, two-level groups with totals and the layout switch. The visual layer is well behind the original and must be fixed before Phase 2 copies it.

| ID | Severity | Finding | Required fix |
|---|---|---|---|
| M7UX-01 | High | No icons render anywhere. Blank padding is reserved in the search field, 扫码/筛选, the layout tabs, the nav items and the 库存 disclosure. | Bundle the icon set locally (for example `@iconify-json/lucide` through Nuxt UI's icon config; D-013 license check), so icons work offline and under the CSP. Add a browser test asserting rendered SVG icons. |
| M7UX-02 | High | Shell is bare: no brand mark or app name, no environment badge (spec requires 开发/演示/预发布), no inbox bell, a bare 退出登录 instead of an account menu, no nav icons, no breadcrumb. | Implement the spec shell: brand plus badge, nav with icons and the 库存 chevron menu, bell, and an account menu holding display settings and 退出登录; breadcrumb row on desktop. |
| M7UX-03 | High | Desktop content is a centered column about 1,140 px wide with no filter rail. The original uses the full width with a collapsible left category rail. | Fluid width with density gutters. Desktop ≥1024 gets the collapsible filter rail (category tree with checkboxes and search), using library primitives (`UDashboardSidebar`/`UCollapsible`/`UTree`/`UCheckbox`). |
| M7UX-04 | High | The toolbar is a plain input plus separate text buttons, and the default restriction is an unlabeled, non-removable text chip. | One search field containing removable chips (截至, 库存状态, 物品状态, …) with scan and filter icon buttons inside it. Title and toolbar share a row on desktop. Right-side actions: ··· menu, 选择, and the primary 新建物品 split button (when granted). |
| M7UX-05 | Medium | Table: quantities left-aligned, item name not a link, header shows permanent "\|" resize bars, no sort indicators, cover column far wider than the thumbnail, default columns lack 位置 and 批次. | Right-aligned tabular quantities with the available amount bold; jade item links; resize separators visible on hover/focus only; sort indicators on sortable headers; cover column sized to the thumbnail; default columns per D-081.3, including the location chip ("N 个库位" or code path) and 批次. |
| M7UX-06 | Medium | Summary shows unit codes ("m7ea") and both "560 结果行" and "560 物品" when they're equal. "数量明细" sits on its own line on phone. | Use unit labels. Show 结果行 only when the grain differs from items. Format "N 种物品 · 可用库存 X 个 · … +N 单位 ▸" as the original does. |
| M7UX-07 | Medium | Phone list: separate bordered cards with labeled metadata ("分类 …", "物品编号 …"); text-button layout switch; no FAB; bottom nav without icons. | One list container with dividers; thumbnail left; name bold with quantity and unit right-aligned; metadata as a dot-separated line without labels; icon buttons for layout, fields, sort and analysis; 新建物品 split FAB; bottom nav icons. |
| M7UX-08 | Low | Screenshot fixtures use English names and a unit code, which hides CJK width and density issues. | Use Chinese synthetic names, categories and unit labels (个, 张, 包, 箱) in the screenshot and performance fixtures. |

**M7UX1 disposition (root, 2026-12-08):** all eight resolved in the Phase 1b captures at `bc7a8d6`. Aggregate location and batch columns follow D-084. Remaining nit: the account button should show the display name (D-084.2).

## Review M7UX2 — root visual review of Phase 2 screenshots (`0cdc639`, 2026-12-09)
Compared the 38 captures in `kufang2-data/m7-shots/phase2/` with the original's references. Stock, selection preflight and the phone list pattern hold up. The new lenses regressed on layout: M7UX-03 is back on every page except stock, and the movement and loan tables push their quantity columns off screen.

| ID | Severity | Finding | Required fix |
|---|---|---|---|
| M7UX-09 | High | Every Phase 2 page except stock (movements, loans, counts, reconciliation, activities, drafts, approvals, inbox, saved views, exports) sits in a centered column about 1,136 px wide. This regresses M7UX-03. | Use the stock page's fluid width with density gutters in one shared page layout, so no page sets its own max width. Add a browser assertion that the content spans the viewport minus the gutters at 1440. |
| M7UX-10 | High | The movements and loans tables overflow at 1440 behind scroll arrows. The quantity columns (流动数量/可用变化, 未归还/借还数量) are off screen, though the original shows them as the rightmost visible column. Columns are near-equal widths, so names, dates and sources truncate while 类型 and 活动 waste space. | Size columns to their content: compact code, type, date, status and quantity columns, with name and location as the flexible ones. The D-081.3 default columns must fit at 1440 without horizontal scroll, quantity included. Assert this in a browser test. |
| M7UX-11 | High | Dates render as long locale strings with an offset ("2026年11月30日 GMT-5 11:00:00") and truncate. The zone label is also wrong for the app (shown as GMT-5). | Lists show `YYYY-MM-DD` as the original does, and `YYYY-MM-DD HH:mm` where time matters, with the full timestamp in a tooltip. Use one shared formatter in the app timezone, never the browser's zone, and no GMT label. Same on phone metadata lines. |
| M7UX-12 | Medium | Numeric headers (期初/入库/出库/调整/期末, 盘盈/盘亏/盘点差异, 流动记录数) are centered or left-aligned over right-aligned values. | Right-align numeric headers with their cells, in the shared column definition. |
| M7UX-13 | Medium | The movement type filter shows all 13 types as chips, most with 0, and wraps to 2 rows on desktop and 4 on phone. | Show 全部 plus the types with non-zero counts. Put the rest behind a "更多类型" menu (UDropdownMenu) or the filter panel. Phone gets one horizontally scrolling row. |
| M7UX-14 | Medium | On the pages under 更多, the breadcrumb's current crumb reads "更多" instead of the page (盘点记录, 库存收支, 活动, 我的草稿, …). | The breadcrumb ends with the page title, e.g. 库房 › 库存收支. |
| M7UX-15 | Medium | Counts summary shows an untranslated key: "increase 2 ↑". | Translate it (e.g. 盘盈). Add a check that fails on untranslated enum or keys in rendered summaries. |
| M7UX-16 | Medium | The phone loan rows show two unlabeled quantities stacked ("1 个 / 1 个"). | Show one primary quantity right-aligned (未归还 on open loans) and put the other in the metadata line with a short label (借出 1 个). |
| M7UX-17 | Medium | Drafts uses its own labeled filter form with an 应用 button. Activities has a lone 筛选 button. Approvals' empty state is a bare text line. Exports is a single card with just an id and percent. These are inconsistent with the lens toolbar. | Drafts and activities use the shared search field with chips and the filter icon. Empty states use the library `UEmpty` (D-080). The export list uses the shared table (scope, format, status with progress, created, size, actions). |
| M7UX-18 | Low | Primary create actions are missing on movements (入库 split) and loans (登记借出 split); the original has them in the header. | Phase 3, with the editors: the same header slot and split-button pattern as 新建物品, plus a phone FAB. |

**M7UX2 disposition (root, 2026-12-09):** M7UX-09..17 fixed in the shared layer before Phase 3 builds on it; M7UX-18 goes into Phase 3. The orchestrator recaptures the affected pages into `m7-shots/phase2b/` and then proceeds to Phase 3; root checks the recaptures asynchronously.

**M7UX2 recheck (root, 2026-12-09):** M7UX-09..17 are resolved in the `m7-shots/phase2b/` captures (main capture `c9390fb`). Lists are fluid, and the movement and loan defaults fit at 1440 with the quantity column visible. Dates show as `YYYY-MM-DD HH:mm`. Type chips collapse into 更多类型. Breadcrumbs, the 盘盈 label, phone loan quantities, the drafts toolbar, the UEmpty states and the export table all match the fix. M7UX-18 is reported shipped in Phase 3 and is checked in the Phase 4 captures. Three nits, for Phase 4 polish:
- the movement 可用变化 cells show a bare "−1" without the unit or direction mark the original uses ("+12 个 ↑");
- export rows show "—" for 创建时间, and a job created outside a lens shows its scope as "导出任务";
- desktop list cells top-align against the 32 px thumbnails instead of centering vertically.

## Review M7UX3 — root visual review of Phase 3 screenshots (`m7-shots/phase3/`, 2026-12-09)
Compared with the original dashboard and editor references and with D-080 (library components first). The picker dialog works well: a combobox with thumbnails, and a bottom sheet on phone. The 货物流动 create split button and menu (M7UX-18) also matches. Everything else in Phase 3 is still the pre-M7 page with native browser controls, so it doesn't yet look like the same app as the Phase 2 lenses.

| ID | Severity | Finding | Required fix |
|---|---|---|---|
| M7UX-19 | High | Editors (入库, 出库, 调拨, 借出, 结算, 盘点, 损坏, 修复, 报废, 遗失) use native controls throughout: a US-format `datetime-local` shown as "mm/dd/yyyy, --:--:-- --", native `<select>`, a native file input reading "Choose File No file chosen", `<details>` triangles, and fieldset legends cutting the card border. 调拨 still runs a separate "查找来源库存" form-and-submit search. The editor has none of the original layout. | Use library controls (D-080): `UFormField`, `UInput`, `USelectMenu`, a Chinese date and time input (`UInputDate`/`UInputTime` or `UPopover`+`UCalendar`), `UFileUpload`, `UCollapsible`, `UButton`. Follow the original editor layout: back link, icon and title with subtitle; the main card; a right summary rail on desktop that becomes a sheet on phone; and a sticky footer with the row count, 保存草稿 and the primary confirm button. 生效时间 defaults to "确认时自动记录当前时间" with a 指定时间 toggle. Source stock is added only through the shared picker and scan, never a separate search form. |
| M7UX-20 | High | The dashboard is still the M4 report page with panels appended: a native select and date inputs with an 查看范围 submit, two rows of underlined text links, the query-metadata chips printed twice, and long "2026年12月1日 GMT-5 12:00:00（纽约时间）" dates. The phone layout opens with metadata chips. | Rebuild it as the original's card dashboard, per UI_UX "Item detail, exports and dashboard":<ul><li>a header with 刷新, 导出 and a 总览范围 menu (`UDropdownMenu`/`UPopover`) instead of a form;</li><li>quick-action icon buttons (入库/出库/借出/调拨/更多) below the title;</li><li>cards for 库存概览 (multi-unit stat tiles), 货物流动 (period menu, kind chips, recent records), 借出中 (list with quantities), 效期 and 库存分布 (bars with a dimension switch);</li><li>one compact scope line instead of chip rows;</li><li>dates through the M7UX-11 formatter.</li></ul>Phone stacks the cards, with the quick actions under the title. |
| M7UX-21 | High | Admin lists (物品目录, and likewise 人员, 账户, 活动, 库位, 单位) keep the old filter form: a native select and checkbox, a separate 筛选 button and a `<details>` "▶ 分类和单位". The breadcrumb is a lone underlined "管理", and the actions are an unaligned button pair. | Use the shared lens toolbar (search field, chips, filter icon) and the shared table with thumbnails where the item has one. Header actions go in the title row (新建物品 primary). Secondary sections use `UCollapsible`/`UTabs`. Breadcrumb is 库房 › 管理 › page. |
| M7UX-22 | Medium | Detail pages:<ul><li>Loan detail puts its actions as underlined text links, shows the unit code "m7ea" (an M7UX-06 regression) and leaves an empty grey bar where 结算与找回记录 has none.</li><li>Item detail says "1 种物品" in item scope, has no per-place stock table, and lists its actions as a row of plain buttons at the bottom.</li></ul> | Actions in the header (primary plus a ··· menu). Unit labels only. `UEmpty` for empty sections. Item detail follows the UI_UX item-detail recommendation: cover and gallery beside the facts; quantities by condition per unit; places, lots and units as linked tables; related movements and loans. No grain counts on a single-item page. |
| M7UX-23 | Low | In the picker dialog the open option list overlaps the 取消 button. | Let the list portal over the footer, or reserve space for it. |

**M7UX3 disposition (root, 2026-12-09):** fix M7UX-19..23 in Phase 4 before the perf protocol and axe matrix are finalized, because they change the measured pages. Recapture into `m7-shots/phase4/` for root review.

## Review M7UX4 — root visual review of Phase 4 captures (`m7-shots/phase4/`, builds up to `a0a95d2`, 2026-12-09)
M7UX-19..23 are resolved:
- Editors use library controls in the original layout: back link, icon and subtitle, main card, summary rail (a sheet on phone), sticky footer, and the automatic or explicit time toggle.
- The dashboard is the card layout with header actions, quick-action buttons and a scope line.
- Admin lists use the shared toolbar and table with a proper breadcrumb.
- Detail pages have header actions, linked tables and `UEmpty`.

The remaining polish:

| ID | Severity | Finding | Required fix |
|---|---|---|---|
| M7UX-24 | Medium | Editors show unit codes instead of labels: "m7pack" in the 录入单位 select, the row's "查找时可用 2 m7pack" and the 操作摘要 rail. The same item's detail page shows 包. | Use the shared unit-label formatter everywhere in editors and pickers, and add the unit-code guard from M7UX-15 to the editor tests. |
| M7UX-25 | Medium | Detail tables (item 库存分布, loan 借出/待结算) left-align their quantity columns. Catalog rows top-align code, unit and status against the vertically centered thumbnail and name. | Use the shared numeric column definition (right-aligned, tabular) in detail tables. Vertically center every cell in rows that carry a thumbnail (shared table, matching the M7UX2 recheck nit). |
| M7UX-26 | Low | Dashboard 近期货物流动 labels every row "库存操作 · N", shows thumbnails on only some rows, and prints four metrics per row. On phone the stat tiles stack one per row, so 库存概览 alone fills the first screen. | Row = kind label and record number, item thumbnail and name (or "N 种物品"), and one signed quantity with unit, as in the movement list. Phone stat tiles go in a 2-column grid. |

**Disposition (root, 2026-12-09):** M7UX-24..26 are fixed in the Phase 4 polish before the perf protocol and axe matrix are finalized. No re-review round is needed: root checks them in the milestone verification.

## Review M7IR — cumulative independent review, Phases 1–4 plus gate fixes (fresh codex_ws4 thread, `integration/m7` 5317aaa, 2026-12-09)
The reviewer worked read-only on refs, by code inspection; it did not execute the scenarios. The root re-checked M7IR-01, 02, 03, 05, 11 and 13 against the code.

Result:
- **Conforming:** R01, R06, R07, R08, R09 and R15.
- **Nonconforming** through the findings below: R02, R03, R04, R05, R10, R11, R12, R13, R14 and R16.
- **Checked clean:** the legacy redirects (fixed relative destinations, allowlisted filters, no open redirect or guest bypass); the whole-document fence on the batched movement and loan reads; media bytes guarded by the active association; the 200-option boundary in Pest; and the transfer clock test.

| ID | Severity | Finding | Required fix |
|---|---|---|---|
| M7IR-01 | Major | Export path cells (`ReportEndpointsProjection` codePath) carry ancestor codes, but `ExportDependencies::collect` records only the source, physical and endpoint places, not the ancestors. After room read is revoked (leaf grants kept), the published file still downloads with the room code. | Record the read dependency of every ancestor used in a path cell, group heading or match predicate. Test revocation with the leaf grants surviving. |
| M7IR-02 | Major | An item-barcode match (`OperatorStockFacts::barcodes`, catalog read) doesn't set `catalogDependency` (`ExportQuery::result` only looks at category selectors and columns). After catalog read is revoked, a `recordId`-only CSV matched by barcode stays downloadable. The existing test also filters by category, which hides the gap. | Set the catalog dependency for item-barcode matches. Test with no category selector or column. |
| M7IR-03 | Major | The operator settlement picker delegates `q` to `LoanBrowse`, which matches `activity.label` without checking current activity visibility. `SettlementEditor` also displays that label. Moving the activity's scope to B lets an A-only settler match and see a hidden activity label. | Apply the activity guard before operator matching and display. Keep the native allocation contract and keep the eligible allocation usable. |
| M7IR-04 | Minor | The operator place page's `roomId` and room links cross a denied intermediate place, which the operator tree correctly detaches (R02). | Apply the contiguous readable-path rule to the room prop and links. Keep the native place API shape. |
| M7IR-05 | Major | Autosave defers only for controls that bind the editor. `EditorDate` (checkout due-date calendar) and the settlement outcome and destination `EditorSelect`s don't, so first save can replace the page while they're open. | Bind the editor in every shared overlay control. Extend the transfer clock test to checkout and settlement, with each control open past the autosave interval. |
| M7IR-06 | Minor | Inbox and unit cursors don't bind the authorization revision, so after a grant replacement a cursor continues at the old seek position. | Bind the revision in both operator filters. Add same-session grant-replacement tests. Keep the legacy inbox cursor. |
| M7IR-07 | Minor | Marked export preview uses Laravel's parsed query, which collapses repeated scalar keys (no 422 at `/placeId`). Queue cutoff validation reports `/asOf` instead of `/query/asOf`. | Use the raw parser for marked previews and pass the nested path to the cutoff validator. Test both. |
| M7IR-08 | Minor | `scopeNarrower` compares only the selected storable leaves and misses rows excluded by the whole-document report fence (an A→B transfer with report only on A). | Account for the document envelope. Test a cross-root transfer with an identical leaf set. |
| M7IR-09 | Minor | Operator export admits the display-only `remainingDays` field (also by default), and the renderer blanks it. | Give export its own admissible projection, with `first`/`last` as in the browser registry. Test default and explicit columns. |
| M7IR-10 | Minor | `baseUnits` entries skip the reference check: an unknown code returns an empty 200, and with a forged cursor a 422 at `/cursor` comes before the required opaque 404. | Resolve explicit base-unit codes before the token stage. Keep filtering on codes visible through scoped stock metrics. |
| M7IR-11 | Minor | R12 requires trailing 7/30, current/previous quarter and calendar-year quarter presets, with the preset keys stored locally by account and lens. The dashboard offers 7, 30 and current month without persistence. Browse has only manual bounds. | Add the contracted presets to the dashboard and the dated browse lenses. Persist the keys by account and lens. Send absolute bounds. |
| M7IR-12 | Minor | Dashboard range shape and ordering are checked after selector visibility: a hidden `placeId` plus a reversed range gives 404 instead of 422 at `/through`. | Validate range shape and ordering before selector visibility. Keep future-date checks at the time stage. |
| M7IR-13 | Minor | The Inertia dashboard extends the frozen `recentEvents` DTO with a nested `movement` object, and a test expects the difference. | Keep the DTO intact. Put the page-only display data (kind, item count, item name, thumbnail) in a separately named prop. |
| M7IR-14 | Minor | The default inbox reauthorizes every owned notice (read ones too) for facets, then the displayed rows again. Event notices walk the whole event per entry. | Batch source authorization by kind and reuse it within the snapshot. Add a query-count test over a large synthetic history. |
| M7IR-15 | Minor (test gap) | No browser test covers the R09 101–200 arrival narrowing dialog. | Add one, desktop and phone. |

**Disposition (root, 2026-12-09):** fix all of M7IR-01..15 on `integration/m7` before the milestone closes. For each finding, write a failing test first. If a finding can't be reproduced, report it with evidence instead of changing code. The orchestrator runs the full fresh-clone milestone gate before reporting. The root then reviews the diff, reruns the root gate, does the browser check (including the new presets and the narrowing dialog), and starts a fresh-thread recheck of M7IR-01..05.

## Review M7IR2 — fresh-thread recheck of the M7IR fixes (personal account, `integration/m7` 56fd14e, 2026-12-09) and root visual check of `m7-shots/m7ir/`
Fully closed: M7IR-06, 07, 09, 10, 12, 13, 14 and 15. Partially closed: M7IR-01, 02, 03, 04, 05, 08 and 11. The root re-checked R04 and R07 against the code.

| ID | Severity | Finding | Required fix |
|---|---|---|---|
| M7IR-R01 | Major | (01) Unmarked `locations` exports still match `q` against the readable code path without retaining the ancestors. A shelf exported through an ancestor-only match stays downloadable after ancestor read is revoked. | Retain the ancestor read dependency for every code-path match predicate in every export view and profile that uses it. Test revocation with the leaf grants kept. |
| M7IR-R02 | Minor | (01) The marked observer also checks activity-scope places that never take part in the movement place predicate. Revoking an unrelated ancestor hides a valid record-ID export. The CSV group test selects the grouped endpoint as a column, so a collector that ignores group-only projections (XLSX/PDF) would pass. | Record only places the predicate or projection actually used. Add a group-only (not a column) XLSX or PDF test. |
| M7IR-R03 | Major | (02) Lot and unit barcode matches retain no target dependency. A receipt matched by a lot barcode, or a historical stock export matched by a unit barcode, stays downloadable after catalog read (or custody visibility) of that target is lost. | Retain the matched lot/unit target as a dependency and recheck it at download. Test both. |
| M7IR-R04 | Major | (03) `/loans/{checkoutId}/settle` still puts the historical activity label in the page props (`loanContext.activity`) and shows it in `LoanSettlement.vue`'s summary for an A-only settler after the activity's scope moves to B. | Apply the activity visibility guard to `loanContext` for both LoanSettlement and LoanDetail (omit the activity when it's hidden). Test the checkout settlement page. |
| M7IR-R05 | Minor | (03) A search adds one scope query per distinct eligible activity before pagination, even when the needle matches nothing. The browser also makes one native allocation request per returned search row. | Batch the activity visibility check (one query, or only for activities whose label matches the needle). Avoid the per-row allocation requests. Add a query-count test. |
| M7IR-R06 | Minor | (04) Operator count rows can still link a matched leaf to its room across a denied non-storable intermediate shelf. | Apply the contiguous readable-path rule to count-row room links. Test it. |
| M7IR-R07 | Major | (05) The receipt item picker binds only after an item is chosen, and the phone summary drawer (`EditorWorkspace` `UDrawer`) has no binding. Reopening either within the one-second timer lets the first autosave replace the page with the overlay open. This is the third round of per-control misses. | **Fix it structurally.** Preferred: the first autosave doesn't remount the editor (update the URL and history in place, e.g. an Inertia replace with preserved state), so open overlays survive. If that's infeasible: one mechanism in the draft editor that defers while any overlay layer inside the editor is open, not per-control bindings. Browser tests: the receipt picker before item choice, and the phone summary drawer. |
| M7IR-R08 | Minor | (08) An activity row keeps the same count while losing linked events to the export fence, so `scopeNarrower` stays false. The second browse in `scopeNarrower` scans all matching rows despite `limit: 1`. | Compare the fenced linked-event content for activities too. Compute the comparison with a count query, not a full browse. |
| M7IR-R09 | Minor | (11) The stored preset drives the displayed selection independently of the applied dates. A pinned 2025-03-01..05 link shows "近 7 日", and the browser test expects this mismatch. Conversely, the root visual check found the default range (2026-11-24..12-01, the trailing 7 days) labelled "手动". | Derive the displayed preset from the applied bounds: show the preset whose resolution equals them, otherwise 手动. Use the stored key only to choose the default when the URL has no bounds. Fix the test. |
| M7IR-V1 | Minor | The browse filter period fields (`ReportPeriodFields.vue`, the 截至 field) and the dashboard 流动日期 form use native `<input type="date">`. The captures show "12/01/2026" in US format. This is the same class as M7UX-19, which the editors fixed. | Use the shared `EditorDate` control (UInput + UCalendar, YYYY-MM-DD, zh-CN) for every date field outside editors too. |

**Disposition (root, 2026-12-09):** fix all of the above on `integration/m7`, test first, as before. Then the orchestrator's full fresh-clone gate, a root diff review, the root gate, recaptures of the presets and date fields, and one more fresh-thread recheck limited to R01, R03, R04 and R07.

## Review M7IR3 — fresh-thread recheck of the M7IR2 fixes (codex_ws4, `integration/m7` 56d6cfc, 2026-12-10)
Fully closed: R01, R02, R06 and R09. Partially closed: R03, R04, R05, R07, R08 and V1.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M7IR-S01 | Major | (R03) The `lot` and `serial` **text** search branches check visibility at match time but retain no target. A historical stock export searched by asset tag with `searchFields:['serial']`, or a receipt selected by lot code, stays downloadable after the target becomes hidden. | **Fix now**, as for barcodes: retain the matched lot/unit target and recheck it at download. Test both. |
| M7IR-S02 | Minor | When the item name and its lot barcode both match, the export requires the barcode target even though the item match alone admits the row. Moving the lot out of view hides a still-valid `recordId` CSV. | **Fixed in `ed04596`.** A visible search match suffices for each contributing allocation. Projected trace and whole-record visibility are checked separately. |
| M7IR-S03 | Major (as reported) | The settlement editor's blank-search and exact-allocation calls to the native allocation endpoint bring a since-rescoped checkout activity's ID and caption into the browser. | **No change (D-088).** M2 PEO-02: the activity attributed at checkout remains visible through authorized settlement and loan reads. The native endpoint is frozen. |
| M7IR-S04 | Major (as reported) | The event record (`lines[].allocations[].loan.activity`) and the checkout print page show the checkout's activity caption after a rescope. | **No change (D-088)**, same rule. M3 AUD-04 shows attribution on the event record. |
| M7IR-S05 | Minor | The editor's default native allocation request and the operator picker's per-row projection walk `wholeEvent` per returned allocation (bounded by the page limit). | **Fixed in `8b5e937`.** Check checkout visibility for the page in one batch and retain the native activity snapshot. |
| M7IR-S06 | Major | On phone: the first autosave POST is in flight, the user opens the summary drawer, the POST resolves, and the page replaces itself with the drawer open. The guard runs only before the POST. | **Fix now:** after a successful first save, defer the page replacement until no overlay in the workspace portal is open, keeping the saved draft ID. Browser test with the response held. |
| M7IR-S07 | Minor | `scopeNarrower` compares only loan row counts. A loans preview can blank the selected activity column (A+B activity, report only on A) and still report `false`. | **Fix now:** include the activity cell fence in the loans comparison. |
| M7IR-S08 | Minor | The activity comparison queries scope once per scanned activity. | **Fixed in `2d3da95`.** Read activity scopes with the scanned activities and stream their linked records. |
| M7IR-S09 | Minor | The `按纽约时间` cutoff modes (`BrowseCutoff.vue`, `ReportCutoff.vue`) still use the browser-localized native `datetime-local`. | **Fix now:** the shared EditorDate plus a 24-hour time field (library `UInputTime` if it fits). |
| M7IR-S10 | Minor (root) | The M7IR2 R04 fix stripped `loanContext.activity` and `data.activity` from the LoanDetail and LoanSettlement page props. That deviates from M3 (LoanDetail keeps the native DTO) and M2 PEO-02, and protects nothing because the event page shows the same label. | **Fix now:** restore the native DTO on both pages (D-088). Keep the M7IR-03 operator-search guard. |
| M7IR-S11 | Minor (root) | The stock filter chip showed the raw wire instant `历史截止 · 2026-11-30T21:45:00.000000Z`. | Fixed: the shared `siteCutoffTime` formatter, giving `2026-11-30 16:45（纽约时间）`. |
| M7IR-S12 | Minor (root) | The history banner used the long `2026年11月30日 GMT-5 16:45:00（纽约时间）` format. | Fixed with the same formatter across stock, reports, the dashboard and the export, activity and item pages. Browser assertions reject `T…Z` and `GMT`. |

**Disposition (root, 2026-12-10):** S01, S06, S07, S09 and S10 are the final M7 batch. S02, S05 and S08 move to the post-M7 backlog under the review-loop bound (as with D-062). After the batch: orchestrator gate, root diff review, root gate, merge. No further fresh review round.

**M7IR3 result (root, 2026-12-10):** S01, S06, S07, S09, S10, S11 and S12 are fixed at `integration/m7` 0b16d31 and verified by the orchestrator's gate and the root gate at d332efb. S03 and S04 are closed by D-088. S02, S05 and S08 stay in the post-M7 backlog.

## Review M7IR4 — follow-up on the final M7 batch (2026-12-10)

**Verified.** The findings below were reproduced on the original implementation. For M7IR4-07, the test reproduced the exposure with the trace-evidence presence check removed.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M7IR4-01 | Medium | Entering the hour first leaves the optional stock cutoff valid and applies a live query. | **Fixed in `d632183`.** Use the time input's empty-segment state to flag partial input. Clearing the date and time returns to current stock. |
| M7IR4-02 | Low | A lot-code search dependency hides a record CSV even when the item name independently matches. | **Fixed in `ed04596`.** Apply the same per-allocation search alternatives to text and barcode targets. |
| M7IR4-03 | Low | Loan export previews read the same activity scope separately for screen and exporter visibility, with queries growing per distinct activity. | **Fixed in `2d3da95`.** Evaluate both authorizers from the scope selected with the checkout. |
| M7IR4-04 | Low | The two instants in the repeated New York hour have identical cutoff labels. | **Fixed in `af93ffc`.** Display the UTC offset during the repeated hour. |
| M7IR4-05 | Low | Export previews show a long GMT heading timestamp and a raw wire timestamp in the restrictions. | **Fixed in `e1f1083`.** Use the shared New York cutoff formatter in both locations. |
| M7IR4-06 | Minor | Export publication takes one advisory lock query per matched lot. | **Fixed in `8c21be5`.** Acquire distinct lot locks in sorted order in one statement. |
| M7IR4-07 | Minor | The trace-search tests do not cover removal of only the published trace-evidence field. | **Covered in `24831a8`.** Missing trace evidence yields an opaque 404 for detail and download and hides the artifact from the tray. |

## Review M7BL — independent recheck of the M7 backlog fixes (2026-12-10)

**Verified.** The recheck used branch head `94fa521`. The lock regression was verified with separate mutations to the key namespace and acquisition order.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M7BL-01 | Medium | Legacy ready exports can contain projected lot or serial detail without evidence of the trace targets they disclosed. | **Fixed in `62b6afc`.** Operator and unmarked exports record projection evidence, including empty lists. Legacy artifacts missing required evidence are unavailable until regenerated. |
| M7BL-02 | Medium | Removing published search requirements can leave a ready artifact accessible under the older evidence checks. | **Fixed in `53980ef`.** Mark newly tracked searches at admission and publication and require the published requirements list. Existing artifacts use the legacy checks. |
| M7BL-03 | Low | The activity preview and scope comparison buffer linked history before applying the activity scope and place filters. | **Fixed in `f736733`.** Filter activities first, query bounded batches of eligible IDs, and fetch link rows incrementally. |
| M7BL-04 | Low | The New York cutoff formatter misses the 3 minute 58 second overlap in 1883. | **Fixed in `c9250cc`.** Resolve the possible instants from offsets on either side of the civil time and display the offset for ambiguous times. |
| M7BL-05 | Minor | The lot lock query-count test does not verify the lock keys or acquisition order. | **Covered in `ba487e1`.** Compare exact keys with the canonical guard and observe the earlier lock held while publication waits on the later one. |

## Review M7BL2 — export authorization recheck (2026-12-10)

**Verified.** The regressions were reproduced on branch head `e6b39e9`.

| ID | Severity | Finding | Disposition |
|---|---|---|---|
| M7BL2-01 | Medium | Native receipt and loan line exports deny historical lot cells after the lot moves outside the requester's visible stock, although the requester can still read the whole record. | **Fixed in `be76a5f`.** Reauthorize native document lots and document serials through the retained event. Stock-family trace and operator document lots retain their current-visibility checks and require projection evidence. |
| M7BL-02 (remaining gap) | Low | Native location search exports can be read without their published place-search evidence. | **Fixed in `910365b`.** Newly tracked native location searches publish a read-place list, including an empty list, and require it for ready artifacts. Older artifacts retain their legacy checks. |
| M7BL2-02 | Low | Compatibility with the intermediate `traceTargets` shape would matter if that shape had been deployed. | **Not applicable.** `94fa521` was never merged or deployed, so no artifact carries its legacy `traceTargets` shape. |

Final recheck (fresh ws5 reviewer, 2026-12-10, `e6b39e9..f4be538`): M7BL2-01 fixed, M7BL-02 gap fixed, no findings in scope, ready to merge. The loop ends here (D-089).
