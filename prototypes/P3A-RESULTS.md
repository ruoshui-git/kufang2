# P3a inventory engine comparison

**Verified.** P3a exercised three disposable HTTP engines against the same PostgreSQL 18.7 schema with the independent oracle. The review round 3 gates ran at `9bbb8bd` on WSL2 Linux x86-64. The live cases used synthetic fixtures and a separate read-only reconciliation login. The frozen contract, schema and SQL probes match `origin/main`. [Milestone brief](../docs/project/briefs/P3a-orchestrator.md), [frozen contract](../docs/project/CONTRACTS.md), [gate launcher](p3a-gate.sh), [oracle](shared/README.md).

## Integrated gate

| Slice and engine | Stack and lint evidence | Probes pass / fail (allowed / denied / assertions) | Shared pass / fail / defer | Shared allowed / denied / assertions | Shared retry / reconciliation failures |
| --- | --- | --- | --- | --- | --- |
| **Verified.** S0 · Independent oracle | 25 offline tests and 7 live PostgreSQL 18.7 tests. | — | — | — | — |
| **Verified.** S1 · Laravel PHP 13.45.0 | 36 Pest tests and 537 assertions on each of two runs. PHP syntax, PHPStan/Larastan and Pint passed. | 87 / 0 (24 / 56 / 7) | 53 / 0 / 3 | 4,615 / 795 / 34,162 | 5 / 0 |
| **Verified.** S2 · Laravel Rust 0.2.0 | 5 unit tests, 22 HTTP groups and 639 stack assertions (178 allowed, 126 denied). Clippy, rustfmt and Ruff passed. | 87 / 0 (24 / 56 / 7) | 53 / 0 / 3 | 4,615 / 795 / 34,162 | 5 / 0 |
| **Verified.** S3 · Django 5.2.20 | 30 stack tests on each of two runs, plus 7 wire tests. Ruff and mypy passed. | 87 / 0 (24 / 56 / 7) | 53 / 0 / 3 | 4,615 / 795 / 34,162 | 5 / 0 |

**Verified.** The probe suite loads the canonical schema in each engine's PostgreSQL 18.7 stack. PHP and Rust use a separate probe database in the same service. The common runner rebuilt projections from the ledger on each stack using its independent fold. Rust's SQL check passed six assertions after the stack suite and after the oracle. Django's SQL check returned six zero mismatch counters after stack tests and after the oracle. PHPUnit/Pest and the Rust client report their own assertion counts. Django's unit runner reports test methods. [Canonical probes](../docs/project/contract/probes.sql), [shared fold](shared/src/p3a/oracle.py), [Rust checks](laravel-rust/tests/reconcile.sql), [Django checks](django/scripts/reconcile.sql).

**Verified.** S0's offline tests check the deterministic 1×, 10× and 100× manifests, generated histories, forged histories, and the frozen request and basis vectors. The PostgreSQL tests check role boundaries, real writer waits, recorded snapshots and forgery detection. [Offline tests](shared/tests/test_p3a.py), [PostgreSQL tests](shared/tests/test_postgres.py).

**Verified.** Each engine's report has the same per-requirement case counts below, written as passed / failed / deferred. A case may cover several requirements. The approval/upload/draft/report HTTP deferral has no additional INV or ADV identifier in the P3a registry. [Coverage registry](shared/src/p3a/__main__.py), [report aggregation](shared/src/p3a/runner.py).

| Gate IDs | Cases per ID |
| --- | --- |
| **Verified.** INV-01–15 | INV-01 11/0/0, INV-02 6/0/0, INV-03 12/0/0, INV-04 18/0/0, INV-05 7/0/0, INV-06 21/0/0, INV-07 11/0/0, INV-08 14/0/0, INV-09 8/0/0, INV-10 13/0/0, INV-11 15/0/0, INV-12 7/0/0, INV-13 14/0/0, INV-14 7/0/0, INV-15 20/0/0 |
| **Verified.** INV-18–22 | INV-18 1/0/1, INV-20 14/0/0, INV-21 7/0/0, INV-22 7/0/0 |
| **Verified.** ADV-01–15 | ADV-01 1/0/0, ADV-02 2/0/1, ADV-03 1/0/0, ADV-04 1/0/0, ADV-05 1/0/0, ADV-06 1/0/0, ADV-07 2/0/0, ADV-08 2/0/0, ADV-09 2/0/0, ADV-10 1/0/0, ADV-11 2/0/0, ADV-12 1/0/0, ADV-13 3/0/0, ADV-14 1/0/0, ADV-15 2/0/1 |
| **Verified.** ADV-18–25 | ADV-18 3/0/1, ADV-22 1/0/0, ADV-23 2/0/1, ADV-24 3/0/0, ADV-25 5/0/0 |
| **Verified.** ADV-26–32 | ADV-26 1/0/0, ADV-27 1/0/0, ADV-28 1/0/0, ADV-30 2/0/1, ADV-31 3/0/0, ADV-32 2/0/0 |

## Exact evidence across the engines

**Verified.** The D-021 count fixture with two revision-zero places passed its preview response and zero-delta confirmation on all three engines. The persisted review digest on each was `30ca1e34774c376007778ec590efb48ba49a63b5a0e8774605e8193ecaf642ec`. The fixture checked revision increments and denied an older posting to each place. [HTTP count golden](shared/src/p3a/goldens.py), [read-only digest check](p3a-gate.sh).

**Verified.** D-025's independent verifier checked each stored JSONB array against the fixture before calculating its RFC 8785 SHA-256 digest. All three reports have the same 8 pairs by fixture and basis revision. [Evidence comparison](shared/src/p3a/counts.py).

| Fixture | Basis revision | Before SHA-256 | Target SHA-256 |
| --- | ---: | --- | --- |
| `wire-goldens` | 0 | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` |
| `commissioning-complete-target` | 0 | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` | `018dd998b7b8e56448b6f4e333e2a89c8bbac10bc000b5988699528e62ec3c31` |
| `commissioning-complete-target` | 1 | `018dd998b7b8e56448b6f4e333e2a89c8bbac10bc000b5988699528e62ec3c31` | `3840543196a7646faeed643edeb8a349fa7b0712d53206d6954d3eb2ac15b3de` |
| `commissioning-complete-target` | 2 | `3840543196a7646faeed643edeb8a349fa7b0712d53206d6954d3eb2ac15b3de` | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` |
| `commissioning-complete-target` | 3 | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` | `3840543196a7646faeed643edeb8a349fa7b0712d53206d6954d3eb2ac15b3de` |
| `empty-opening-provenance-scope` | 0 | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` |
| `empty-opening-provenance-scope` | 0 | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` |
| `nonstorable-opening-provenance-scope` | 0 | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` | `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945` |

## Dev-loop measurements

| Slice | Application / test physical LOC | Build cold / warm, seconds | Test cold / warm, seconds | Peak RSS, cold / warm, KiB |
| --- | ---: | ---: | ---: | --- |
| **Verified.** S0 | 3,832 / 563 | — | — | — |
| **Verified.** S1 Laravel PHP | 3,134 / 978 | 53.16 / 1.07 | 10.78 / 11.58 (Pest) | Build command 74,596 / cached layers. Pest 43,292 / 43,464. |
| **Verified.** S2 Laravel Rust | 5,392 / 1,919 | 144.00 / 0.74 | 3.62 / 0.29 (units) | Build 887,588 / 86,988. Units 601,800 / 87,376. HTTP client 32,112 for 3.969 s. |
| **Verified.** S3 Django | 3,642 / 1,175 | 25.260 / 2.851 | 10.953 / 10.620 | Builder 148,236 / 101,028. App 231,856 / 233,596. DB 225,660 / 289,300. |

**Verified.** S1 and S2 timing values in the table are the slice measurements. S3 timing values are from the earlier review measurement run. LOC counts describe the contract 1.0.12 integration sources. S1's cold build used `5464362` with local base images and its warm build and tests used `11dfadb`. S2 used `ba659fa`, downloaded dependencies, an empty Cargo target directory and disabled compiler-result caching. Its cold build overlapped the worker's correctness run. Its test LOC include 172 inline Rust test lines, 1,643 Python test lines and 104 SQL lines. Counts include blanks and comments. PHP and Django exclude SQL and infrastructure from their app and test LOC. [S1 results](laravel-php/RESULTS.md), [S2 results](laravel-rust/RESULTS.md), [S3 results](django/RESULTS.md).

**Verified.** The earlier integrated PHP image build took 86.82 s including base-layer pulls. Its largest measured build command used 74,588 KiB. The two integrated Pest runs took 12.89 and 12.05 s and peaked at 43,508 and 43,744 KiB. [Timed build](p3a-gate.sh), [timed tests](laravel-php/run).

**Verified.** The earlier integrated Rust build from an empty Cargo cache took 156.73 s including downloads and peaked at 675,200 KiB. Its first unit run after the build took 3.51 s and peaked at 596,624 KiB. The HTTP driver took 5.277 s and peaked at 33,596 KiB. The timing commands are part of the gate launcher. [Timed Rust commands](p3a-gate.sh).

**Verified.** PHP and Rust use maximum command process RSS. Django samples the sum of container process RSS, which can count shared pages more than once and miss peaks between samples. The RSS values describe distinct measurement scopes. [PHP build](laravel-php/Dockerfile), [Rust timing script](laravel-rust/scripts/timings.sh), [Django sampler](django/scripts/measure.py).

## Dependencies, licenses and framework friction

**Verified.** Laravel PHP used PHP 8.5.13, Laravel 13.45.0, Composer 2.11.3 and PDO PostgreSQL. The clean lock has 74 runtime and 47 development packages. It uses Pest 5.3.7, PHPUnit 13.4.7, PHPStan 2.4.0, Larastan 3.15.0 and Pint 1.32.3. Laravel, Brick Math and Pest declare MIT, and PHPUnit declares BSD-3-Clause. Composer lock labels 90 packages MIT, 28 BSD-3-Clause, one Apache-2.0 and two with a BSD-3-Clause option alongside GPL options (`nette/schema` and `nette/utils`). The locked floor is PHP 8.4.1. PHP uses a four-worker CLI HTTP server for this slice. [Composer lock](laravel-php/composer.lock), [PHP image](laravel-php/Dockerfile), [S1 run evidence](laravel-php/RESULTS.md).

**Verified.** Laravel Rust uses Rust 1.100.1, Laravel Rust 0.2.0 and SQLx 0.9.0 with PostgreSQL features. Cargo Audit examined 417 locked dependencies. The selected Linux normal/build graph contains 335 dependency entries. Laravel Rust declares MIT, SQLx declares MIT OR Apache-2.0, and the graph also includes terms for Unicode data and `webpki-roots` trust data (CDLA-Permissive-2.0). These are declared dependency licenses. [Cargo manifest](laravel-rust/Cargo.toml), [Cargo lock](laravel-rust/Cargo.lock), [S2 run evidence](laravel-rust/RESULTS.md).

**Verified.** Cargo Audit 0.22.1 exited 1 using advisory database `5cbfe49`. Its one vulnerability is RUSTSEC-2026-0459 for locked `libsqlite3-sys` 0.37.0. The advisory concerns SQLite builds that open affected files. The selected Linux normal/build graph omits both `libsqlite3-sys` and `sqlx-sqlite`. The manifest disables default database features and selects PostgreSQL, and the locked reverse tree for `libsqlite3-sys` returns no dependents. These facts explain the lockfile finding for this build. The three warnings concern maintenance of `chrono` and `chrono-tz`, and Tokio's `AsyncFd` advisory. [Cargo feature choices](laravel-rust/Cargo.toml), [S2 audit evidence](laravel-rust/RESULTS.md), [SQLite advisory](https://rustsec.org/advisories/RUSTSEC-2026-0459), [chrono](https://rustsec.org/advisories/RUSTSEC-2026-0543), [chrono-tz](https://rustsec.org/advisories/RUSTSEC-2026-0555), [Tokio](https://rustsec.org/advisories/RUSTSEC-2026-0386).

**Verified.** Django uses Python 3.12.16, Django 5.2.20 (BSD-3-Clause) and Gunicorn 26.2.0 (MIT). The lock has 47 package entries, including the project and platform-conditional packages. `uv tree --locked --no-dev` resolves eight dependencies in the Linux runtime tree. The `psycopg` and `psycopg-binary` 3.3.9 distributions declare LGPL-3.0-only. D-024 permits these in the disposable comparator and separately covers the shared oracle as test tooling. The production eligibility decision remains with the owner. Gunicorn's default control socket required a write unavailable to the numeric user, so the image disables that optional socket. [Django lock](django/uv.lock), [Django image](django/Dockerfile), [D-024](../docs/project/DECISIONS.md#d-024-lgpl-postgresql-driver-allowed-for-the-django-p3a-prototype-only-2026-12-04), [psycopg metadata](https://pypi.org/project/psycopg/3.3.9/), [psycopg-binary metadata](https://pypi.org/project/psycopg-binary/3.3.9/).

**Verified.** The oracle uses a separate lock of six package entries, including the project and platform markers, and four dependencies in the Linux `uv tree --locked --no-dev` output. Its test-tool dependencies also include LGPL-3.0-only `psycopg` and `psycopg-binary` 3.2.13. The runner imports no engine modules and uses exact integers, rational arithmetic and RFC 8785 canonical bytes. [S0 project and lock](shared/pyproject.toml), [S0 lock](shared/uv.lock), [S0 independence](shared/README.md), [psycopg 3.2.13](https://pypi.org/project/psycopg/3.2.13/), [psycopg-binary 3.2.13](https://pypi.org/project/psycopg-binary/3.2.13/).

## First Django runner

**Verified.** The first integrated Django runner executed 38 cases, with 26 passed and 12 failed. It recorded 1,081 allowed outcomes, 664 denied outcomes, 14,977 assertions, one retry and zero reconciliation failures. At that revision four additional entries were deferred, including exact commissioning JSONB evidence pending P3A-05. The later D-025 verifier compares both stored JSONB arrays and their SHA-256 digests with the same independent fixture. [Shared evidence comparison](shared/src/p3a/counts.py), [contract decisions](../docs/project/DECISIONS.md).

| Initial failed case or cases | Classification and correction |
| --- | --- |
| `site-instant-floor`, `effective-and-recorded-history` | **Verified. Oracle bugs.** The two cases had used the stage-3 field pointer for a stage-7 future-time policy error. The corrected checks expect `INVALID_TIME` with a null field after stage 4. |
| `conversion-and-aliases` | **Verified. Engine bug.** Django required `aliases` on item edits. The validator now accepts omission, preserves the omitted member during hashing, and retains the stored aliases. |
| `commissioning-closure-race` | **Verified. Contract issue P3A-06.** D-026 sets stale revision before room phase. A fresh key at revision 2 exercises `ROOM_PHASE`, a fresh stale revision exercises `STALE_VERSION`, and the original key replays. |
| `serial-count-identity`, `open-loan-recovery`, `recorded-loss-recovery` | **Verified. Contract issue P3A-07.** D-027 requires an invalid positive serial observation to be rejected at preview, including attempted relocation between selected places. The recovery fixtures also exposed an engine bug in Django's retained-zero count baseline rows. Django now reads the effective ledger through the cutoff and keeps zero sums for previously effective keys. |
| `scope-and-cross-temple-traces` | **Verified. Contract issue P3A-08.** D-028 distinguishes plain catalog visibility from tracked-unit custody visibility and filters candidates before deciding whether a scan is ambiguous. |
| `multi-borrower-and-damage` | **Verified. Contract issues P3A-09, P3A-11 and P3A-12.** D-029 distinguishes inactive from unknown borrowers and leaves existing loans settleable. D-031 fixes the error mapping for known trace mismatches and damaged-use quantities and sources. |
| `matched-blank-and-zero-counts` | **Verified. Contract issue P3A-10.** D-030 rejects observations outside the submitted selection as a stage-3 wire error. |
| `settlement-remainder-race`, `concurrent-return-recovery` | **Verified. Contract issues P3A-11 and P3A-13.** D-031 requires the first offending settlement line pointer after a race. Recovery with a known wrong identity or closed custody returns `DEPENDENCY` and a null field. |

**Verified.** The previous Django recheck report and its status log were present. They recorded 40 passes with no explicit command status. The integrated gate repeats the run and prints the exit status of the oracle, the read-only digest query, SQL reconciliation and cleanup separately. [Integration launcher](p3a-gate.sh), [Django stack launcher](django/scripts/stack.sh).

## Contract issues

**Verified.** Root closed the thirteen P3a contract issues in ten contract amendments. D-024 is a separate license decision. [Decision log](../docs/project/DECISIONS.md), [contract changelog](../docs/project/CONTRACTS.md#8-changelog).

| Issue | Decision | Resolution |
| --- | --- | --- |
| **Verified.** P3A-01 | D-021 | Freeze the count and approval basis preimages and their RFC 8785 goldens. |
| **Verified.** P3A-02 | D-022 | Decoded U+0000 is a stage-3 field error. |
| **Verified.** P3A-03 | D-022 | Same-place transfer fails at the submitted destination field. |
| **Verified.** P3A-04 | D-023 | Use the literal America/New_York instant floor and stage-3 `INVALID_TIME`. |
| **Verified.** — | D-024 | Permit the LGPL PostgreSQL drivers for the Django P3a comparator and the shared test oracle. |
| **Verified.** P3A-05 | D-025 | Persist sorted positive commissioning rows with full holding keys and canonical decimal strings. |
| **Verified.** P3A-06 | D-026 | Check stale revision before room phase. |
| **Verified.** P3A-07 | D-027 | Reject custody-conflicting positive serial observations at preview and recheck at confirm. |
| **Verified.** P3A-08 | D-028 | Plain scans follow catalog visibility. Tracked scans follow custody visibility. |
| **Verified.** P3A-09 | D-029 | Reject an inactive borrower or donor for new business and allow settlement of outstanding loans. |
| **Verified.** P3A-10 | D-030 | Reject an observation outside the selected places at its submitted index. |
| **Verified.** P3A-11 | D-031 | Give exact settlement trace, chronology and remainder outcomes at the offending line, including race losses. |
| **Verified.** P3A-12 | D-031 | Give exact damaged-use total and source denials. |
| **Verified.** P3A-13 | D-031 | Use a body-level business error for a known wrong recovery identity or custody state. |

## Review round 1

**Verified.** The independent review found two blockers, seven major findings and two minor findings in the original gate at `6b0fb18`. The review-round gate used the independent oracle changes at `84ab91f` and the engine fixes below. The frozen contract and both SQL files match `origin/main`. [Review findings](../docs/project/REVIEW_FINDINGS.md#review-p3a-r1-integrationp3a-at-6b0fb18).

| Finding | Fix and evidence |
| --- | --- |
| **Verified.** R1-1 | Rust `355c31b` and Django `3f2c077` enforce the configured entry scale before conversion. The common ADV-13 controls distinguish a fractional package with exact converted stock from a valid whole-package posting. |
| **Verified.** R1-2 | Oracle `84ab91f` rejects illegal serial resurrection and checks recovery source and signed effects. The forged-history tests exercise the independent rebuild. |
| **Verified.** R1-3 | Rust `355c31b` matches the full serial holding key during count preview and confirmation. The oracle checks a same-shelf condition change. |
| **Verified.** R1-4 | Rust `355c31b`, Django `3f2c077` and PHP `e444753` cover source room visibility and scoped permission. Oracle `bef91f0` covers the no-storable-descendant case. |
| **Verified.** R1-5 | Django `3f2c077` validates damage allocation before expiry confirmation. The common expired fit distribution control checks the exact allocation pointer. |
| **Verified.** R1-6 | Rust `355c31b` preserves the D-030 first submitted pointer in the mixed valid and malformed selection case. |
| **Verified.** R1-7 | Oracle `84ab91f` extends generated histories and fails active cases that complete with zero assertions. |
| **Verified.** R1-8 | Oracle `84ab91f` and the three engine fixes exercise deadlock retry, retry exhaustion, disposable backend interruption before commit and a holdings HTTP snapshot held across a commit. |
| **Verified.** R1-9 | Oracle `84ab91f` covers targets-only opening conflict, confirm-time custody with current revisions, terminal scan, hidden origin, the second settlement line, physical-loss effects and the legacy tie-break. |
| **Verified.** R1-10 | Per-case reports and command logs are committed under `prototypes/results`. |
| **Verified.** R1-11 | D-024 covers the shared oracle's psycopg dependency as disposable test tooling. [Decision](../docs/project/DECISIONS.md#d-024-lgpl-postgresql-driver-allowed-for-the-django-p3a-prototype-only-2026-12-04). |

**Verified.** The first Rust build in this round exited 101 on a missing module import. The fix is `4b8a52c`. [Rust read scope](laravel-rust/src/reads.rs).

## Contract 1.0.12 follow-up

**Verified.** D-032 resolves the recovery unit visibility issue. Stage 4 applies D-028 custody visibility. The new case submits the same unrelated unit twice and verifies `404 NOT_FOUND` when hidden and `409 DEPENDENCY` with a null field when visible. The authorized recovery control checks the stock credit and loan debit. [D-032](../docs/project/CONTRACTS.md#2-transaction-and-policy-rules), [recovery case](shared/src/p3a/counts.py).

**Verified.** D-032 resolves the empty-room provenance scope issue. The opening and its correction both persist `[roomId]` in `event_place`, and the correction returns it as `Posted.placeIds`. The controls verify the hidden-room and scoped-capability denials, and scope inheritance when one covered shelf has no opening effects. [Opening cases](shared/src/p3a/counts.py).

**Verified.** D-033 standardizes the unknown entry-unit error. The oracle verifies stage 7 time precedence, stage 8 `422 UNREPRESENTABLE_QTY` at `/lines/1/entryUnit`, and the exact base quantity for a configured conversion. [Conversion cases](shared/src/p3a/domain.py).

**Verified.** The independent controls are in `f8586db`. The engine fix is `bbe4c00`. The contract 1.0.12 command logs recorded invocations and exit codes, including teardown. [Decision log](../docs/project/DECISIONS.md).

**Verified.** The per-case reports and gate logs contain synthetic fixtures and run evidence only. [PHP cases](results/php/contract.md), [PHP exits](results/php/gate.log), [Rust cases](results/rust/contract.md), [Rust exits](results/rust/gate.log), [Django cases](results/django/contract.md), [Django exits](results/django/gate.log).

**Verified.** The first follow-up PHP gate exited 2. The 1,000-line test reached the database barrier after its three-second deadline, and its pending write finished during the subsequent test. Commit `23989f0` extends the barrier wait for this fixture and drains the response before the next test. [Bulk test](laravel-php/tests/InventoryTest.php).

**Verified.** The second PHP gate exited 1. Its independent runner passed all D-032 and D-033 controls. In ADV-30, the first staged writer returned `503 RETRYABLE` during the transfer-first schedule. Commit `c473e24` extends the test-only database barrier deadline to 20 seconds and preserves the normal ten-second write lock timeout. [PHP test hooks](laravel-php/app/Harness.php), [ADV-30 schedule](shared/src/p3a/schedules.py).

**Verified.** The first follow-up Rust gate exited 1 in the nonstorable opening fixture, where the newly scoped provenance request was expected to succeed while the fixture room was still commissioning. Commit `9212c8d` verifies `ROOM_PHASE`, takes the room live, and verifies the same correction succeeds. [Rust stack fixture](laravel-rust/tests/stack.py).

## Review round 2

| Finding | Fix commit | Verification |
| --- | --- | --- |
| **Verified.** Rediscovery after reversing a physical-loss recovery uses the original loss place. | `cdaf6fe`, `9dcfcd2`, `b987f32` | Each stack tests loss at A, recovery to B, reversal and rediscovery to C. It checks scan visibility at A, the count cutoffs at A and B, a held row lock at B and the persisted and returned endpoints. The independent case also checks authorization and the count cutoff at C. [PHP](laravel-php/tests/InventoryTest.php), [Rust](laravel-rust/tests/stack.py), [Django](django/tests/test_http.py), [oracle](shared/src/p3a/counts.py). |
| **Verified.** D-034 retirement returns `DEPENDENCY` at `/lines/{n}/itemId` after conversion. | `cdaf6fe`, `665d167` | Each stack checks recovery of the retired item and both valid and unknown entry-unit inputs for a new line. [Contract 1.0.13](../docs/project/CONTRACTS.md#2-transaction-and-policy-rules). |
| **Verified.** D-034 classifies terminated database sessions and bounds deadlock retries. | `cdaf6fe`, `9dcfcd2` | Each stack terminates the backend at its pre-commit gate, then forces three PostgreSQL deadlocks with a second transaction. It checks the exact 503 response after termination and exhaustion, no business writes, same-key resubmission and replay. [PHP](laravel-php/tests/InventoryTest.php), [Rust](laravel-rust/tests/stack.py), [Django](django/tests/test_http.py). |
| **Verified.** Gate logs retain run summaries. | `94a6c8b`, `15c576b`, `7b85f62`, `4e7bcfb` | The launcher captures emitting commands and selects summary lines while replacing the worktree root with `<repo>`. [Gate launcher](p3a-gate.sh). |

**Verified.** The first Rust gate stopped at compilation because the conversion pass no longer supplied the submitted line index for damage allocations. Commit `665d167` restores the index during allocation validation. [Rust allocation validation](laravel-rust/src/ledger.rs).

**Verified.** The merged oracle at `dc0b518` adds the retired-line, real deadlock and reversed-loss cases. The per-step ADV-24 checks increased the stock history reads from 384 to 1,811 and custody/count history reads from 16 to 288 per engine. [Case registry](shared/src/p3a/__main__.py), [generated history checks](shared/src/p3a/generated.py).

### Shared runner durations

**Verified.** Each entry is one run in seconds against a fresh database with the same engine build and stack caps. The pre-merge runner is the oracle from `9dcfcd2` with the same per-case monotonic timer added in a disposable copy. The R2 runner uses `dc0b518`. Wall time includes fixture setup and report generation. The pre-merge command invokes the archived runner directly. The R2 command includes the engine’s contract launcher. An em dash marks a case that the runner did not execute. The R2 case JSON and gate logs are retained at commit `2cabcc3` under `prototypes/results`. [Timing code](shared/src/p3a/__main__.py), [PHP baseline](results/php/baseline-r2/contract.json), [Rust baseline](results/rust/baseline-r2/contract.json), [Django baseline](results/django/baseline-r2/contract.json).

| Case | PHP before / R2 | Rust before / R2 | Django before / R2 |
| --- | ---: | ---: | ---: |
| **Total wall time** | 215.07 / 291.26 | 160.33 / 175.12 | 155.01 / 171.49 |
| `frozen-digests` | 0.010 / 0.009 | 0.008 / 0.018 | 0.008 / 0.007 |
| `wire-goldens` | 0.984 / 1.199 | 0.422 / 0.410 | 0.778 / 0.613 |
| `transport-and-bindings` | 1.670 / 1.076 | 0.707 / 0.679 | 0.638 / 0.621 |
| `site-instant-floor` | 0.841 / 0.565 | 0.333 / 0.317 | 0.502 / 0.328 |
| `nul-and-same-place-wire` | 0.519 / 0.500 | 0.272 / 0.266 | 0.318 / 0.249 |
| `receipt-identity` | 0.561 / 0.573 | 0.402 / 0.380 | 0.365 / 0.378 |
| `interrupted-ledger-effect` | 0.319 / 0.364 | 0.175 / 0.174 | 0.228 / 0.164 |
| `retry-exhaustion-and-terminated-writer` | 0.796 / 0.759 | 0.469 / 0.517 | 0.560 / 0.456 |
| `split-lot-concurrent-issue` | 0.866 / 0.561 | 0.459 / 0.443 | 0.445 / 0.384 |
| `retirement-and-rollback` | 0.891 / 0.562 | 0.379 / 0.384 | 0.362 / 0.424 |
| `opposite-transfer` | 0.731 / 0.716 | 0.453 / 0.446 | 0.405 / 0.397 |
| `count-with-movement` | 1.048 / 1.091 | 0.791 / 0.722 | 0.638 / 0.662 |
| `count-boundary-and-provenance` | 0.357 / 0.457 | 0.392 / 0.254 | 0.217 / 0.220 |
| `reversal-dependencies` | 0.598 / 0.638 | 0.447 / 0.384 | 0.396 / 0.338 |
| `multi-borrower-and-damage` | 1.125 / 1.167 | 0.692 / 0.779 | 0.658 / 0.667 |
| `borrower-and-donor-eligibility` | 0.473 / 0.512 | 0.300 / 0.362 | 0.287 / 0.288 |
| `serial-checkout-race` | 0.826 / 0.626 | 0.543 / 0.484 | 0.467 / 0.442 |
| `serial-count-identity` | 1.454 / 0.852 | 0.562 / 0.582 | 0.509 / 0.549 |
| `confirm-count-custody-conflict` | 0.500 / 0.415 | 0.230 / 0.239 | 0.196 / 0.191 |
| `expiry-and-fefo` | 1.180 / 0.813 | 0.598 / 0.527 | 0.496 / 0.471 |
| `catalog-lot-and-serial-wire` | 0.486 / 0.465 | 0.330 / 0.312 | 0.262 / 0.279 |
| `conversion-and-aliases` | 1.147 / 1.261 | 0.721 / 0.738 | 0.754 / 0.608 |
| `unconfigured-entry-unit` | 0.222 / 0.211 | 0.161 / 0.159 | 0.144 / 0.176 |
| `retired-item-line-precedence` | — / 0.627 | — / 0.542 | — / 0.397 |
| `atomic-thousand-line-receipt` | 8.981 / 8.823 | 4.254 / 4.368 | 2.670 / 2.492 |
| `scope-and-cross-temple-traces` | 1.169 / 1.328 | 0.693 / 0.904 | 0.610 / 0.641 |
| `scan-catalog-and-custody` | 0.427 / 0.459 | 0.192 / 0.242 | 0.274 / 0.168 |
| `closest-grant-and-global-fallback` | 0.191 / 0.219 | 0.119 / 0.171 | 0.092 / 0.094 |
| `count-clock-clamp` | 0.373 / 0.362 | 0.272 / 0.376 | 0.258 / 0.255 |
| `matched-blank-and-zero-counts` | 1.897 / 1.986 | 1.319 / 1.888 | 1.348 / 1.301 |
| `effective-and-recorded-history` | 1.300 / 0.901 | 0.564 / 0.733 | 0.568 / 0.508 |
| `fixed-model-trace` | 1.065 / 0.640 | 0.459 / 0.680 | 0.550 / 0.437 |
| `seeded-model-histories` | 137.370 / 181.564 | 110.377 / 119.159 | 105.718 / 115.884 |
| `seeded-custody-and-count-histories` | 12.340 / 20.110 | 9.387 / 10.129 | 9.345 / 11.207 |
| `commissioning-complete-target` | 1.675 / 1.866 | 1.360 / 1.237 | 1.602 / 1.317 |
| `commissioning-active-history` | 0.231 / 0.351 | 0.227 / 0.186 | 0.247 / 0.194 |
| `empty-opening-provenance-scope` | 0.626 / 0.588 | 0.644 / 0.539 | 0.459 / 0.507 |
| `nonstorable-opening-provenance-scope` | 0.642 / 0.602 | 0.579 / 0.463 | 0.426 / 0.472 |
| `commissioning-closure-race` | 0.907 / 0.965 | 0.909 / 0.775 | 0.715 / 0.747 |
| `settlement-remainder-race` | 0.736 / 0.673 | 0.748 / 0.514 | 0.490 / 0.503 |
| `historical-and-gross-prefixes` | 0.740 / 0.747 | 0.772 / 0.521 | 0.507 / 0.495 |
| `bulk-and-transfer-overlap` | 10.862 / 12.086 | 5.676 / 5.197 | 4.556 / 4.419 |
| `database-detected-deadlock` | — / 2.786 | — / 1.981 | — / 2.231 |
| `open-loan-recovery` | 7.255 / 8.722 | 5.220 / 5.147 | 6.259 / 6.948 |
| `recovery-unit-visibility` | 1.089 / 1.214 | 0.859 / 0.786 | 0.965 / 0.945 |
| `concurrent-return-recovery` | 0.526 / 0.598 | 0.368 / 0.475 | 0.432 / 0.431 |
| `recorded-loss-recovery` | 6.422 / 7.766 | 5.061 / 4.920 | 6.480 / 6.113 |
| `reversed-physical-loss-rediscovery` | — / 4.370 | — / 3.072 | — / 3.391 |
| `legacy-running-balance` | 0.000 / 0.000 | 0.000 / 0.000 | 0.000 / 0.000 |
| `projection-rebuild` | 0.156 / 0.172 | 0.164 / 0.160 | 0.450 / 0.174 |
| `durable-media-and-WAL-restore` | — / — | — / — | — / — |
| `draft-report-and-private-file-branches` | — / — | — / — | — / — |
| `approval-upload-draft-report-http-vectors` | — / — | — / — | — / — |

## Review round 3

| Finding | Fix commit | Verification |
| --- | --- | --- |
| **Verified.** R3-1 checks earlier effective cutoffs and places outside the latest command's scope. | `11aafc7` | The independent model rereads the generated cutoffs and case places after each step. [Generated checks](shared/src/p3a/generated.py), [oracle tests](shared/tests/test_p3a.py). |
| **Verified.** R3-2 applies the server cutoff to current quantities. | `81ebf9a`, `9bbb8bd` | The engine stacks check holdings, balances, FEFO, loan detail and the loss list before and at a later committed effect. PHP and Django reuse the scoped fold when later events are present. All three loan detail routes fold the remainder through the server cutoff. Direct event reads return the immutable `Posted` document after checking its recorded scope. [Contract §3](../docs/project/CONTRACTS.md#3-http-interface), [PHP](laravel-php/tests/InventoryTest.php), [Rust](laravel-rust/tests/stack.py), [Django](django/tests/test_http.py). |
| **Verified.** R3-3 authorizes a loan-only inverse through `correct` and `settle`. | `81ebf9a` | The Django stack denies the inverse without `settle`, restores the remainder with those two grants and verifies zero physical legs. It also denies a stock-changing inverse without `adjust`. [Django](django/tests/test_http.py), [independent case](shared/src/p3a/domain.py). |
| **Verified.** R3-4 applies D-035 to every correction mode. | `81ebf9a` | Stack tests check hidden targets, missing `correct` and `count`, and authorized `409 DEPENDENCY` with field null for reverse, adjust and provenance. The independent case checks both places in a signed count. [Contract 1.0.14](../docs/project/CONTRACTS.md#2-transaction-and-policy-rules), [independent case](shared/src/p3a/counts.py). |
| **Verified.** R3-5 makes the pre-merge timing evidence traceable. | `48c6006` | The archived baseline JSON contains 47 case durations per engine, and its runner log records wall time. [PHP log](results/php/baseline-r2/runner.log), [Rust log](results/rust/baseline-r2/runner.log), [Django log](results/django/baseline-r2/runner.log). |

## Deferred and unverified

**Verified.** `durable-media-and-WAL-restore` defers required media publication to P3b and physical WAL/media restore to P3c. `draft-report-and-private-file-branches` defers draft authorization, saved reports and private file delivery to P3b, and the timed backup/receipt peak to P3c. `approval-upload-draft-report-http-vectors` defers those HTTP surfaces to P3b. Their frozen request and basis vectors are hashed offline in P3a. [Deferred case registry](shared/src/p3a/__main__.py), [phase gates](../docs/project/CONTRACTS.md#5-p3-phase-gates-and-deliverables).

**Verified.** The gate covers seeded identities, local PostgreSQL and minimal live fixtures. Browser flows, password login and reset, approval publication, private media, the queued export and production eligibility remain unverified. The generator's scale manifests are verified offline. Timed 1×/10×/100× workloads, scaled query plans, an ERPNext comparison, WAL/media recovery, and portability beyond WSL2 remain pending. A production license review of transitive packages and runtime impact of the Rust audit warnings was outside this gate. [S0 runbook](shared/README.md), [P3a brief](../docs/project/briefs/P3a-orchestrator.md), [later gates](../docs/project/CONTRACTS.md#5-p3-phase-gates-and-deliverables).

## Reproduction

**Recommendation.** From the repo root, run the three commands sequentially. The launcher selects integration loopback ports 8340/8341, starts each engine with caps, and tears down its disposable resources. Each engine gets a fresh database for the common oracle. The launcher writes command invocations and exit statuses to `gate.log` beside each report. It retains the emitted probe totals, stack-test totals, timing and measurement lines, and shared-runner summary JSON. [Gate launcher](p3a-gate.sh).

```bash
set -o pipefail
mkdir -p scratch/p3a-gate
bash prototypes/p3a-gate.sh php 2>&1 | tee scratch/p3a-gate/php.log
bash prototypes/p3a-gate.sh rust 2>&1 | tee scratch/p3a-gate/rust.log
bash prototypes/p3a-gate.sh django 2>&1 | tee scratch/p3a-gate/django.log
```

**Recommendation.** Compare D-025 directly from the three JSON reports. Each launcher run also checks the D-021 digest via its reader login.

```sh
python3 - <<'PYTHON'
import json
from pathlib import Path

def commissioning(engine):
    report = json.loads(Path(f"scratch/p3a-gate/{engine}/contract.json").read_text())
    return [(case["name"], row) for case in report["cases"] for row in case["opening_evidence"]]

php = commissioning("php")
assert len(php) == 8
assert php == commissioning("rust") == commissioning("django")
PYTHON
```

**Verified.** The launcher prints each exact invocation and its status before moving on. Digest and reconciliation statuses were recorded separately from the oracle.

| Invocation | Exit | Evidence |
| --- | ---: | --- |
| `./prototypes/p3a-gate.sh php` | 0 | Locked S0 tests, two Pest runs, probes, syntax, static analysis, format, Composer audit and licenses, fresh shared run and digest. |
| `./prototypes/p3a-gate.sh rust` | 0 | Locked build/unit tests, Clippy, rustfmt, HTTP stack tests and SQL reconciliation, probes, fresh shared run, digest and reverse dependency tree. |
| `./prototypes/p3a-gate.sh django` | 0 | Locked sync, lock check, Ruff, mypy, wire tests, pip-audit, measured builds/tests and probes, fresh shared run, digest and SQL reconciliation. |
| `cargo audit --json` using the checksum-verified Cargo Audit 0.22.1 release in the capped Rust image | 1 | One lockfile advisory and three warnings. The PostgreSQL graph check is recorded above. |
| `cargo tree --locked --offline --target x86_64-unknown-linux-gnu -e normal,build -f '{p}\|{l}' --prefix none` | 0 | Selected Rust dependency licenses and SQLite absence. |
| `uv tree --locked --no-dev` from `django/` and `shared/` | 0 each | Linux dependency counts. |
| ShellCheck 0.10.0 on the gate launcher and engine shell scripts | 0 | The generated-credential source and builder trap carry local ShellCheck annotations. |
| Ruff 0.14.10 `check --no-cache` and `format --check --no-cache` on the Rust HTTP driver | 0 each | Rust stack driver's Python checks. |

**Verified.** In the baseline round, the first integrated Rust launcher exited 1 when Compose rejected `--no-build` on `compose run`. The launcher uses `--pull never` for that prebuilt test image as of `61978a5`. The Rust gate continues to use the corrected launcher in review round 1. [Rust launcher command](p3a-gate.sh).

**Verified.** `sha256sum` on the frozen inputs returned the following values. `git diff --exit-code origin/main -- docs/project/CONTRACTS.md docs/project/contract/schema.sql docs/project/contract/probes.sql` exited 0.

| Frozen input | SHA-256 |
| --- | --- |
| [Contract 1.0.14](../docs/project/CONTRACTS.md) | `055d6e08b9b2762b350eafa02775a6f692f05b44ab98e445240b2f2355dbb74f` |
| [Schema](../docs/project/contract/schema.sql) | `32fbe095c2113f67017bf2ebf3df7561d400700bedbcab589bb5d5d449b5070b` |
| [Probes](../docs/project/contract/probes.sql) | `2957c284f88fe149a4064189409a0f86bd3a4fe16eb5169ddedbf9c052635621` |

**Recommendation.** For the slice-specific measurement recipes and audit commands, use the [PHP results](laravel-php/RESULTS.md), [Rust results](laravel-rust/RESULTS.md) and [Django results](django/RESULTS.md).
