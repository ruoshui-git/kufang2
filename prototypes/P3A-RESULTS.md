# P3a inventory prototype results

**Verified.** P3a compares three disposable HTTP implementations on the same PostgreSQL 18.7 schema. The independent runner provisions synthetic fixtures, exercises the HTTP services, and reconciles committed rows with a separate ledger fold using a read-only login. [Milestone brief](../docs/project/briefs/P3a-orchestrator.md), [shared runner](shared/README.md), [frozen contract](../docs/project/CONTRACTS.md).

## Gate evidence

| Stack | Shared cases passed / failed / deferred | Allowed / denied / assertions | Independent rebuild | Stack HTTP and unit tests | Canonical probes |
| --- | --- | --- | --- | --- | --- |
| Laravel PHP | Running | Running | Running | **Verified by S1.** 28 tests and 411 assertions passed twice, plus 3 hooks-disabled smoke assertions | **Verified by S1.** 87/87 |
| Laravel Rust | Pending | Pending | Pending | Pending integration | Pending integration |
| Django | **Verified.** 40 / 0 / 3 | **Verified.** 1,201 / 735 / 15,965 | **Verified.** Zero reconciliation failures | **Verified.** 17 HTTP tests passed twice and 7 wire tests passed | **Verified.** 87/87 |

**Verified.** The canonical probe total comprises 24 allowed statements, 56 expected denials and seven assertions. Shared runner totals count allowed and denied HTTP outcomes and assertions actually reached. Stack runners report their own assertion counts when available. [Canonical probes](../docs/project/contract/probes.sql), [runner accounting](shared/src/p3a/runner.py).

**Verified.** The integrated S0 suite passed 17 offline tests. Its six PostgreSQL tests require disposable DSNs and were skipped in that invocation. The S0 worker's separate PostgreSQL 18.7 run passed all six, plus the canonical 87 probes. The offline tests check the deterministic 1×, 10× and 100× manifests, 128 generated histories, exact request and basis vectors and the independent model. The live gate uses minimal scenario fixtures. [Shared runbook](shared/README.md), [offline tests](shared/tests/test_p3a.py), [PostgreSQL tests](shared/tests/test_postgres.py).

## Dev-loop evidence

| Stack | App / test LOC | Build cold / warm seconds | Test cold / warm seconds | Sampled peak RSS |
| --- | ---: | ---: | ---: | --- |
| Laravel PHP | **Verified by S1.** 3,087 / 899 | **Verified by S1.** 53.16 / 0.35 | **Verified by S1.** 11.86 / 13.28 | **Verified by S1.** Cold build 74,596 KiB maximum measured subprocess. Warm cache used no build subprocess. Pest cold/warm 43,776/43,620 KiB. |
| Laravel Rust | Pending | Pending | Pending | Pending |
| Django | **Verified.** 3,586 / 916 | **Verified.** 19.597 / 2.845 | **Verified.** 5.112 / 5.201 | **Verified.** Builder cold/warm 146,680/100,936 KiB. App 224,796/220,964 KiB. DB 186,980/267,968 KiB. |

**Verified.** Django ran with Python 3.12.16, Django 5.2.20, Gunicorn 26.2.0 and PostgreSQL 18.7 Bookworm. Its lock uses `psycopg` and `psycopg-binary` 3.3.9, both LGPL-3.0-only. D-024 permits these for the disposable comparator. The owner retains the production eligibility decision. [Django run evidence](django/RESULTS.md), [D-024](../docs/project/DECISIONS.md#d-024-lgpl-postgresql-driver-allowed-for-the-django-p3a-prototype-only-2026-12-04), [psycopg 3.3.9](https://pypi.org/project/psycopg/3.3.9/), [psycopg-binary 3.3.9](https://pypi.org/project/psycopg-binary/3.3.9/).

**Verified by S1.** The PHP comparator used PHP 8.5.13, Laravel 13.45.0, Composer 2.11.3 and PostgreSQL 18.7. The clean Composer solve installed 121 packages, including Pest 5.3.7, PHPUnit 13.4.7, PHPStan 2.4.0 and Larastan 3.15.0. Static analysis, Pint and the locked dependency audit passed. Its RSS figures measure individual commands. Django samples the sum of process RSS per container. [Laravel PHP run evidence](laravel-php/RESULTS.md), [Django sampler](django/scripts/measure.py).

**Verified.** The numeric container user could not create Gunicorn's default control socket. The Django image runs with the optional control socket disabled. Its HTTP tests and shared gate use the same unprivileged image. [Django image](django/Dockerfile), [Django run evidence](django/RESULTS.md).

## Contract decisions and first Django runner results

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

**Verified.** The frozen contract received ten amendments covering thirteen numbered issues. D-021 defines the review-basis preimage, D-022 rejects decoded U+0000 and same-place transfers, D-023 specifies the site-date floor, D-025 defines commissioning evidence, and D-026 through D-031 set precise business and wire behavior. D-024 records the prototype driver decision separately. [Decision log](../docs/project/DECISIONS.md), [contract revision history](../docs/project/CONTRACTS.md#8-changelog).

## Reproduction

**Recommendation.** In `prototypes/laravel-php`, use the capped stack launcher. The probe command applies canonical SQL to a temporary database. Restart with a fresh Compose volume before running the shared gate. [Laravel PHP launcher](laravel-php/run).

```sh
./run build --no-cache
./run build
docker compose up --wait --no-build
./run test
./run test
./run probes
./run lint
./run static
./run format
./run audit
./run down
docker compose up --wait --no-build
./run contract --engine 'Laravel PHP 13.45.0' --report-dir prototypes/shared/reports/php
./run down
```

**Recommendation.** In `prototypes/django`, run the host checks in the stack report, then run `./scripts/stack.sh measure` for the build, stack tests, SQL probes and reconciliation. Create a fresh stack for the shared gate so its independent fixtures have an empty database. [Django runbook](django/README.md), [scripts](django/scripts/stack.sh).

```sh
./scripts/stack.sh measure
./scripts/stack.sh up
./scripts/stack.sh contract --engine 'Django 5.2.20' --report-dir prototypes/django/results/contract
./scripts/stack.sh reconcile
./scripts/stack.sh down
```

## Deferred coverage

**Verified.** The common runner records three phase deferrals. Required media publication and physical WAL/media restore belong to P3b/P3c. Draft, saved-report and private-file authorization belongs to P3b, and its timed backup/receipt workload belongs to P3c. The approval, upload, draft and report HTTP vectors belong to P3b, with their request and basis hashes verified offline in P3a. [Deferred case registry](shared/src/p3a/__main__.py), [phase gates](../docs/project/CONTRACTS.md#5-p3-phase-gates-and-deliverables).
