# Kufang M1 verification

**Verified scope.** M1 ports the inventory engine and exposes the 48 frozen `/api/v1` routes and seven Inertia pages. It covers the M1 portions of REQ-ACL-04, REQ-AUD-03, REQ-AUD-06 and REQ-TIME-01. CONTRACTS v1.0.25 defines the wire behavior. D-049, D-051 and D-053 settle count precedence, tracked-unit visibility and report scope. [Implementation plan](../docs/investigation/16-implementation-plan.md#milestones), [M1 addendum](../docs/project/contracts/M1.md), [decisions](../docs/project/DECISIONS.md).

## Verification

**Verified.** Run from the repository root on WSL2 with Docker. The launcher uses local, disposable PostgreSQL 18.7 data and prints the report directory. [Gate script](../scripts/m-gate.sh), [launcher](run).

```sh
KUFANG_STACK=kufang2-m1-gate-dev P3A_HTTP_PORT=8340 P3A_DB_PORT=8341 scripts/m-gate.sh dev
KUFANG_STACK=kufang2-m1-gate-production-test P3A_HTTP_PORT=8343 P3A_DB_PORT=8344 scripts/m-gate.sh production-test
KUFANG_STACK=kufang2-m1-gate-prod P3A_HTTP_PORT=8346 P3A_DB_PORT=8347 scripts/m-gate.sh production
```

**Verified.** These profiles ran at integration revision `62e04777ae151846fb58e192089cedfbcf3e5313` in separate clean checkouts on the same host. All three exited 0. Total wall times were 1,781.90 s for `dev`, 1,043.00 s for `production-test` and 253.17 s for `production`. Timings include host contention. The default `scripts/m-gate.sh` runs the profiles in sequence. [Gate profile dispatch](../scripts/m-gate.sh).

**Verified.** The exact integration revision passed all native, database and ingress checks in both test profiles. Pest timings include launcher work. The first optimized Pest command also built its development tooling image. [Native cases](tests/Feature/InventoryTest.php), [database probes](../docs/project/contract/probes.sql), [gate instrumentation](../scripts/m-gate.sh).

| Check | `dev` | `production-test` |
| --- | --- | --- |
| Cold / warm app build | 355.53 / 1.48 s | 197.34 / 1.57 s |
| Cold / warm Pest | 114.52 / 123.62 s | 100.30 / 65.03 s |
| Each Pest run | 93 passed, 0 failed, 1,342 assertions | 93 passed, 0 failed, 1,342 assertions |
| Frozen SQL probes | 87 of 87 | 87 of 87 |
| Shared suite with PostgreSQL | 45 of 45 in 2.317 s | 45 of 45 in 2.132 s |
| Trusted proxy, upload admission and throttle identity | Passed | Passed |
| Independent `/api/v1` runner | 84 passed, 0 failed, 3 deferred in 993.35 s | 84 passed, 0 failed, 3 deferred in 564.87 s |

**Verified.** Each independent runner reported 5,146 allowed, 1,073 denied, 39,747 assertions, 14 retries and zero reconciliation failures, matching the frozen baseline. The three deferred release cases belong to M6. [M1 acceptance](../docs/project/contracts/M1.md#runner-and-m1-acceptance), [runner](../prototypes/shared/src/p3a/__main__.py).

**Verified.** The frozen SQL probes count 24 allowed, 56 denied and seven assertion probes. Offline discovery spans 45 cases and skips the ten that need a PostgreSQL connection. The PostgreSQL-backed run executes all 45. [Shared verifier README](../prototypes/shared/README.md), [probe summaries](../docs/project/contract/probes.sql).

**Verified.** The final `dev` browser run passed 12 of 12 cases and 688 top-level assertions, six cases each at 390 × 844 and 1440 × 900. It took 60.44 s inside Playwright and 63.68 s through the launcher. It produced 12 traces and 22 screenshots after axe checks, with zero serious or critical violations. A separate integrated `production-test` browser run also passed all 12 cases in 44.36 s through the launcher. The scenarios cover receipt lookup and exact quantity input, holdings sorting and keyset pagination, private back-navigation revalidation and public-only service worker caching. The preliminary run exposed asset URLs that lost the host port. The Compose public origin now supplies the asset base. [Browser tests](tests/browser/operator.spec.ts), [Compose asset setting](compose.yml).

## Hooks-off production and dependency checks

**Verified.** The cold and warm optimized builds took 168.11 and 1.66 s. The HTTP smoke took 1.30 and 1.29 s and reported 5 allowed, 14 denied and 126 assertions each time. It checked the precise refusal diagnostic, login and receipt processing, ignored test headers and session expiry. Nine SCRAM role logins passed positive and negative connection checks. The isolated operator entry was non-root, backup could dump the full schema and its writes were denied, and shutdown removed the worker and scheduler before the database. [Hook smoke](../prototypes/shared/src/p3a/p3b_production.py), [role verification](docker/postgres/verify), [runtime launcher](run).

**Verified.** Composer validation, Composer platform checks, both dependency audits, Pint (71 files), Larastan level 6, `vue-tsc` and ESLint passed. The license inventory passed 124 Composer and 395 pnpm package/version entries, with zero disallowed or unknown licenses and zero security advisories. The D-052 gate verified that the listed build and test packages were absent from the served JavaScript and CSS and the production image. The publication scan reported zero leaks. [D-052](../docs/project/DECISIONS.md#d-052-buildtest-only-mpl-20-tools-and-one-license-metadata-override--root-decision-under-d-046-2026-12-04), [license rules](docker/licenses.py), [asset checks](docker/build-frontend.mjs), [production-file checks](docker/verify-production-files).

## Runtime memory

**Verified.** RSS shows the largest sum of live process RSS observed for each service, sampled during the test-profile runs and after each production HTTP smoke. Shared mappings can appear in several processes. Cgroup values are the maximum recorded `memory.peak` from the corresponding gate checkpoints and include cache. [Metrics command](run), [gate checkpoints](../scripts/m-gate.sh).

| Profile | App RSS (KiB) | DB RSS (KiB) | App cgroup peak (bytes) | DB cgroup peak (bytes) |
| --- | ---: | ---: | ---: | ---: |
| `dev` | 324,300 | 223,156 | 255,602,688 | 201,039,872 |
| `production-test` | 261,264 | 242,628 | 208,826,368 | 187,609,088 |
| `production` | 168,908 | 91,556 | 83,460,096 | 107,634,688 |

**Verified.** In the production run, worker RSS reached 5,588 KiB and scheduler RSS reached 53,768 KiB at the gate checkpoints. Their maximum recorded cgroup peaks were 35,528,704 and 68,198,400 bytes. No M1 containers, volumes, or networks remained after the runs. [Runtime services](compose.yml), [cleanup](run).

## Source size

**Verified.** Physical lines in tracked text files, excluding dependency lockfiles and generated outputs. Backend and frontend include their framework integration code. [Application](app), [schema migrations](database/migrations), [frontend](resources), [tests](tests), [runtime tooling](docker).

| Area | Files | Lines |
| --- | ---: | ---: |
| Backend, Laravel integration and schema | 66 | 7,960 |
| Frontend and public service worker | 24 | 1,663 |
| Pest tests and harness | 5 | 2,643 |
| Browser tests and fixtures | 3 | 1,064 |
| Containers, launcher and verification tooling | 28 | 1,643 |

## Framework and application responsibilities

| Area | Verified implementation |
| --- | --- |
| Laravel and Inertia | Laravel provides routing, database transactions, container bindings, migrations and Artisan entries. The Inertia adapter supplies the HTML and page protocol, partial responses and history encryption. Kufang defines page data, privacy headers, session and CSRF behavior, and scoped views. [Page controller](app/Http/Controllers/PageController.php), [private Inertia middleware](app/Http/Middleware/PrivateInertia.php), [access domain](app/Domain/Access) |
| Inventory and background delivery | PostgreSQL provides the transactional constraints, locks and stable snapshots. Kufang applies the canonical normalization, receipts, posting rules, scopes, worker claims and fencing and report evidence. The unchanged independent Python runner reconciles committed effects. [Business schema migration](database/migrations/sql/000003_business_schema.sql), [command bus](app/Domain/Stock/CommandBus.php), [worker](app/Domain/Jobs/Worker.php), [shared verifier](../prototypes/shared/README.md) |
| UI and runtime | Nuxt UI provides the operator controls and layout primitives. Kufang provides exact decimal input, the location picker, server sort and cursor state, and navigation privacy. Nginx resolves client identity at trusted ingress, and Compose starts separate web, worker, scheduler and non-root operator processes. [Receipt editor](resources/js/components/ReceiptEditor.vue), [holdings](resources/js/pages/Holdings.vue), [ingress configuration](docker/nginx.conf), [runtime configuration](compose.yml) |

**Recommendation.** Retain Nuxt UI 4. The receipt editor uses `UInput` and decimal strings because `UInputNumber` uses JavaScript numbers. The holdings page uses a native table with server ordering and cursors. Both screens passed on the two browser sizes. The optimized browser build's entry JavaScript was 118.67 kB gzip, and CSS was 28.65 kB gzip. [Receipt editor](resources/js/components/ReceiptEditor.vue), [quantity conversion](resources/js/receiptQuantity.ts), [holdings](resources/js/pages/Holdings.vue).

## Build recovery

**Verified.** The PHPStan archive stalled during multiple Composer installs. The dev Docker build now fetches the archive from the URL recorded in `composer.lock` before Composer starts its parallel downloads. The clean dev build passed using this path. One parallel production attempt completed its runtime smoke but timed out while downloading development tooling. The passing production run reused the identical tools image built by the final dev gate, and built its production runtime cold. It used a separate stack name so the frozen refusal probe could distinguish it from the concurrently running `production-test` stack. [Dev Docker stage](docker/Dockerfile), [refusal probe](../prototypes/shared/src/p3a/p3b_production.py).

## Outside this verification

**Verified scope.** Physical iPhone installation, release-transition and physical backup/restore rehearsal, and deployment remain outside the M1 acceptance gate. The gate uses synthetic data on local disposable stacks. [Milestone plan](../docs/investigation/16-implementation-plan.md#milestones).

# Kufang M2 verification

**Verified scope.** M2 adds catalog, places, people, traceability and access administration over the M1 inventory engine. The application registers 95 versioned API method and path pairs and 15 Inertia pages. D-060 governs the seven independent-review fixes. The local checks use synthetic data on disposable PostgreSQL. [API routes](routes/api.php), [web pages](routes/web.php), [M2 addendum](../docs/project/contracts/M2.md), [D-060](../docs/project/DECISIONS.md#d-060-m2r-review-rulings--root-decision-under-d-046-2026-12-05), [M2R findings](../docs/project/REVIEW_FINDINGS.md).

## Review coverage

| Finding | Verified behavior and regression coverage |
| --- | --- |
| M2R-01 | Old full-path aliases resolve for an administrator who can read their recorded ancestors. They give 404 to a room-only reader after a rename and to a new-temple reader after a move. The move test also checks the recorded posting path and legacy scan. [Place cases](tests/Feature/M2Backend/MasterDataTest.php) |
| M2R-02 | A global grant administrator with scoped read can open the complete grant document only while all named places are readable. A hidden scope yields 404 for the API and account page. [Access cases](tests/Feature/AccessAdminTest.php) |
| M2R-03 | A keyed destination retry returns the original summary while its places remain visible. Revoking read on either the parent or a higher ancestor denies the retry even while the destination remains readable. [Preference case](tests/Feature/M2Backend/MasterDataTest.php) |
| M2R-04 | A ready report omits its supplementary asset tag after the unit moves to hidden custody. The frozen manifest and authorized artifact bytes remain available. [Report case](tests/Feature/InventoryTest.php) |
| M2R-05 | An item scan stages one unit locally. A repeat increments the existing line, and one-shot undo reverses the last staging action. The browser covers untracked and lot items, retired-item denial, a superseding edit and the posted draft. [Admin browser cases](tests/browser/admin.spec.ts) |
| M2R-06 | Two-line receipt and transfer drafts reopen with their saved destinations. Changing the common default affects newly added receipt rows and rows explicitly set to use it. [Admin browser cases](tests/browser/admin.spec.ts) |
| M2R-07 | The populated M1 upgrade reports a slash-bearing local code or a flattened path collision with a correction hint. After correction, the migration backfills the paths. New slash-bearing codes are denied by PostgreSQL and the API returns 422 `INVALID_FIELD` at `/code`. [Upgrade cases](tests/Feature/M2Backend/PlaceUpgradeTest.php), [API and constraint case](tests/Feature/M2Backend/MasterDataTest.php) |

## Development profile

**Verified.** The local WSL2/Docker run used the `dev` image with PostgreSQL 18.7 and separate disposable projects for the HTTP runner and the other checks. Build timings include Docker cache reuse. Wall times include launcher overhead and host contention. [Launcher](run), [quality configuration](phpstan.neon), [gate](../scripts/m-gate.sh).

| Command | Result | Wall time |
| --- | --- | ---: |
| `kufang/run build` | Dev application image and frontend tooling image built | 31.89 s |
| `kufang/run check` | Pint passed on 99 files. Larastan level 6 passed for `app`, `routes` and `tests`. `vue-tsc --noEmit` and ESLint passed. | 28.73 s |
| `kufang/run test --filter=M2R` | 7 passed, 0 failed, 86 assertions | 7.39 s |
| `kufang/run test` | 162 passed, 0 failed, 3,628 assertions | 258.18 s |
| `kufang/run probes` | 87 passed, 0 failed, including 24 allowed, 56 denied and seven assertion probes | |
| `kufang/run shared-tests --database` | 45 passed, 0 failed | 2.164 s inside unittest |
| `kufang/run browser --grep M2R-05` | 2 passed, 0 failed | 18.96 s |
| `kufang/run browser` | 24 passed, 0 failed, including 12 cases at each viewport | 158.59 s |
| `kufang/run contract --report-dir "$reports/contract"` | 84 passed, 0 failed, 3 deferred | 1,033.97 s |

**Verified.** The full Pest run included 32 M2 black-box cases. Each of the five LOC-02 schedules ran ten times per commit order, for 100 place race repetitions. [M2 black-box cases](tests/Feature/M2Blackbox), [race schedules](tests/Feature/M2Blackbox/RacesTest.php).

**Verified.** Playwright ran at 1440 × 900 and 390 × 844. The suite produced 24 traces, 998 top-level `expect` calls and 48 screenshot captures after axe checks, with zero serious or critical violations. Playwright reported 151.31 s internally. The focused rerun and full suite used draft-read snapshots and verified that local staging left holdings unchanged before save. `pnpm check` and `pnpm lint` also passed against the final browser test sources in 9.37 s. [Playwright configuration](playwright.config.ts), [admin cases](tests/browser/admin.spec.ts), [operator cases](tests/browser/operator.spec.ts).

**Verified.** The independent dev runner matched the frozen baseline exactly. It recorded 5,146 allowed outcomes, 1,073 denied outcomes, 39,747 assertions, 14 retries and zero reconciliation failures. All worker containers, volumes, networks and local image tags were removed after the runs. [Runner invocation](run), [runner and parity check](../scripts/m-gate.sh), [M2 exit gate](../docs/project/briefs/M2-orchestrator.md#exit-gate).

## Source size

**Verified.** Physical lines in tracked PHP, SQL, Vue, TypeScript, JavaScript and CSS sources. Application counts cover `app`, `bootstrap`, `config`, `database/migrations`, `routes`, `resources` and the public service worker. Test counts include fixtures and harnesses. [Application](app), [migrations](database/migrations), [frontend](resources), [tests](tests).

| Area | Files | Lines |
| --- | ---: | ---: |
| Backend and schema | 83 | 11,000 |
| Frontend, views and service worker | 47 | 3,783 |
| **Application total** | **130** | **14,783** |
| Pest and harnesses | 16 | 5,080 |
| Browser tests and fixtures | 4 | 1,541 |
| **Test total** | **20** | **6,621** |

## Uploads handoff

**Verified contract mapping.** M2 can hold reviewed place paths, legacy item-code aliases, normalized item metadata, unit quantities, lot date evidence and scoped people attribution. M5 owns legacy leaf-to-place resolution, reviewed item reuse and external identity, complete commissioning room targets and preservation of source opening timestamps. Mixed expiry evidence needs a reviewed allocation or an explicit unknown date. Grouping needs a reviewed category mapping. [Uploads field crosswalk](../docs/project/contracts/M2.md#uploads-register-mapping).

**Verified mapping gaps.** Structured Capture dimensions and per-entry count detail have no M2 schema. Raw titles, notes, quantities, dimensions and recorder text remain private source evidence. M5 needs entry IDs, source versions, groups, batches, import-edit history and repeatable entry-to-item/place linkage. It also owns exclusion and deferral outcomes, photo-only supplements and the mapping of private photo associations. The documented movement package supplies no exact serial allocation plan. M5 needs reviewed serial mapping before loading those movements. [Uploads field crosswalk](../docs/project/contracts/M2.md#uploads-register-mapping).

## Local staging profile

**Verified.** The cached `P3B_PROFILE=production kufang/run build` took 4.24 s. The local `verify-local.sh PRODUCTION_IMAGE` run passed all 11 checks in 116.42 s. The verifier checked startup and migration, first-admin bootstrap, TLS login and secure cookies, rejection of test hooks, forwarding from trusted and untrusted peers, a synthetic backup and restore into a fresh project, image rollback, and cleanup. A temporary verifier copy used the assigned loopback port and project prefix, separate disposable bridge ranges and a capped rollback image build. The run used two image IDs with identical application code and database schema. [Staging fixture](deploy/verify-local.sh), [Compose profile](deploy/compose.staging.yml), [reproduction](deploy/README.md#reproduce-s4-locally).

## Outside this verification

**Verified scope.** Separate full `production-test` and `production` gates on the review branch remain root integration checks. Local staging verification used a self-signed certificate and Traefik's file provider. Docker-provider discovery, ACME issuance, deployment to a remote host, production data, the M5 import path and rollback between releases with different schemas are outside this run. [M2 exit gate](../docs/project/briefs/M2-orchestrator.md#exit-gate), [staging runbook](deploy/README.md#reproduce-s4-locally).

# M5 · Intake and uploads

**Verified scope.** M5 uses the frozen intake addendum with D-063 and D-064. D-065 makes the current authoritative uploads snapshot the seed for a fresh v2 database. Subsequent reviewed batches use the parallel v2 importer path. [M5 addendum](../docs/project/contracts/M5.md), [D-063–D-065](../docs/project/DECISIONS.md), [uploads client](../tools/uploads-v2/README.md).

## Verification

**Verified.** The locked `production-test` gate passed on WSL2 with PostgreSQL 18.7. Each Pest pass ran 232 cases and 7,770 assertions. Cold Pest took 335.42 s and warm Pest took 286.73 s. The gate passed 45 shared database tests and 87 SQL probes. The independent runner took 603.28 s and matched the frozen counts of 84 passed, zero failed, three deferred, 5,146 allowed outcomes, 1,073 denied outcomes, 39,747 assertions, 14 retries and zero reconciliation failures. [Gate script](../scripts/m-gate.sh), [independent acceptance cases](tests/Feature/M5Blackbox).

**Verified.** The isolated locked `dev` rerun matched 232 Pest cases and 7,770 assertions in both passes, at 462.90 s cold and 455.35 s warm. It also matched the 45 shared database tests, 87 probes and all independent runner counts, with 988.90 s for the runner. The cold and warm suites in both test profiles each exercised 60 independent intake race trials, for 240 successful trials across the two profiles. [Intake concurrency schedules](tests/Feature/M5Blackbox/RacesTest.php), [gate script](../scripts/m-gate.sh).

**Verified.** The isolated browser run passed 70 Playwright cases across desktop and mobile in 335.78 s, including both receipt reload regression cases. An earlier run passed 69 cases and reported Chromium's `ERR_NETWORK_CHANGED` while loading a JavaScript asset in the desktop reload case. The isolated rerun used the same application code. [Browser acceptance cases](tests/browser/admin.spec.ts), [Playwright configuration](playwright.config.ts).

**Verified.** The locked `production` gate passed, including startup rejection of test hooks and cold and warm HTTP smoke checks at 11.23 s and 1.10 s. The gates passed Pint, PHPStan, Vue type checking, ESLint, the locked dependency and license audits, and the publication scan. [Gate script](../scripts/m-gate.sh), [launcher](run).

**Verified.** The locked Python 3.13 client suite passed all 41 cases and six CLI help invocations. Ruff accepted all 16 files. Six private wrapper commands passed through the actual client against a disposable protocol fixture, including exact-request recovery. [Client tests](../tools/uploads-v2/tests), [client invocation](../tools/uploads-v2/README.md#verification).

## Source size

**Verified.** These counts are physical lines in tracked PHP, SQL and Python sources at the M5 integration head. [Application](app), [migrations](database/migrations), [M5 tests](tests/Feature/M5Blackbox), [client](../tools/uploads-v2/src).

| Area | Files | Lines |
| --- | ---: | ---: |
| Backend application and schema | 96 | 14,222 |
| M5 Pest cases and harnesses | 15 | 2,426 |
| Python client | 11 | 4,325 |
| Python tests and fixtures | 4 | 1,557 |

## Current-state snapshot rehearsal

**Verified.** One logical seed applied in 14 independently reviewed groups within the M5 bounds. SQL matched all 49 complete room targets and all 655 positive item-room balances. The register supplied 571 pairs. The current catalog and reviewed count snapshot agreed on 84 supplemental pairs for items without a Capture source. The totals were 4,765 countable units and 187.95 lb, with zero unexplained quantity mismatches. [D-065](../docs/project/DECISIONS.md), [M5 room and observation mapping](../docs/project/contracts/M5.md#mapping-the-uploads-inputs).

**Verified.** The snapshot retained 654 mapped observations, 589 imported and 65 excluded. It recorded 368 explicit skips, including the existing exclusions and the reviewed gaps. There were 76 observations without a reviewed current room, two missing exclusion reasons, 140 Capture photo records without an exact reviewed observation parent, one note difference and the 84 supplemental balances. The 140 photo records resolved to 81 distinct available originals kept privately as reference-only evidence. Another 880 Capture original digests had reviewed links. The source provenance distinguished 1,677 generated image variants from the current catalog originals. [D-065](../docs/project/DECISIONS.md), [client reviewed gaps](../tools/uploads-v2/README.md#reviewed-input-mapping).

**Verified.** PostgreSQL held 538 active and 21 retired catalog items, with 559 covers, 729 gallery associations and 19 manuals. The live acceptance span was 1,239.05 s. Each approval digest matched the exact private preview artifact. With the thumbnail worker paused, all 14 exact saved POSTs returned their original results and left the counts and row hashes of 22 business tables identical. The replay check took 21.01 s. [D-064](../docs/project/DECISIONS.md), [intake apply and replay contract](../docs/project/contracts/M5.md#routes-and-transactional-publication).

## History replay (not required)

**Verified.** The historical baseline applied to a separate disposable stack. Its approved targets matched all 38 positive item-room pairs for 30 items in three rooms, totaling 275 countable units. The apply retained 48 imported observations and associated 44 item media records from 88 originals. Staging took 11.83 s and apply took 2.30 s. The exact saved POST returned the original result. With the thumbnail worker paused, SQL counts and row hashes matched across 22 business tables before and after replay. The private approved artifact was the exact preview report, as required by D-064. [M5 intake and replay](../docs/project/contracts/M5.md#routes-and-transactional-publication), [D-064 and D-065](../docs/project/DECISIONS.md).

**Verified.** Of 55 reviewed historical parts generated from four oversized batches, 40 planned offline. They contained 30 complete room replacements and 429 target rows. The 15 remaining parts required legacy observation mappings, evidence ownership decisions or unresolved place and stock inputs. D-065 superseded historical replay as the repopulation acceptance criterion. [D-065](../docs/project/DECISIONS.md).

## Scope of verification

**Verified.** The rehearsal used a disposable production-profile stack with the locked `production-test` image and hooks off. Verification covers local disposable profiles and the reviewed current-state seed. Staging approvals and deployment belong to root. The live transaction-mode intake cases are scheduled for M3. [M5 brief](../docs/project/briefs/M5-orchestrator.md), [D-064 and D-065](../docs/project/DECISIONS.md).

# M3 · Operator workflows and audit

**Verified scope.** M3 adds Chinese receipt, issue, transfer, damage, repair, review, loan, settlement, count and room go-live workflows. It adds cross-device draft autosave, correction lineage, signed receipt copies, Letter printing and transaction-mode intake. D-067 applies the native count clock rule and keeps a recount requiring a second approver in the distinct-principal native workflow. [Frozen addendum](../docs/project/contracts/M3.md), [D-067](../docs/project/DECISIONS.md#L565).

## Gate reproduction

**Verified.** Run from the repository root on an isolated WSL2/Docker checkout. The gate uses disposable PostgreSQL 18.7 and emits a report directory for each invocation. The dev profile owns the browser suite. [Gate script](../scripts/m-gate.sh), [launcher](run), [disposable profile](compose.disposable.yml).

```sh
KUFANG_STACK=kufang2-m3-exit-dev P3A_HTTP_PORT=8340 P3A_DB_PORT=8341 scripts/m-gate.sh dev
KUFANG_STACK=kufang2-m3-exit-optimized P3A_HTTP_PORT=8344 P3A_DB_PORT=8345 scripts/m-gate.sh production-test
KUFANG_STACK=kufang2-m3-exit-production P3A_HTTP_PORT=8348 P3A_DB_PORT=8349 scripts/m-gate.sh production
```

## Integration measurements

**Verified.** At `efa3841`, both test profiles passed cold and warm Pest with 317 cases and 12,235 assertions per pass. Each profile passed 45 offline shared tests, 45 shared database tests and 87 SQL probes. Both independent runners matched the frozen 84 passed, zero failed and three deferred. Each recorded 5,146 allowed outcomes, 1,073 denied outcomes, 39,747 assertions, 14 retries and zero reconciliation failures. The production profile passed test-hook refusal and both HTTP smoke runs, with five allowed outcomes, 14 expected denials and 126 assertions per smoke. [Gate parity check](../scripts/m-gate.sh), [SQL probes](../docs/project/contract/probes.sql), [production smoke](../prototypes/shared/src/p3a/p3b_production.py).

| Measured step at `efa3841` | Dev (s) | Production-test (s) | Production (s) |
| --- | ---: | ---: | ---: |
| Cold build | 334.14 | 240.10 | 217.37 |
| Warm build | 189.78 | 16.44 | 5.56 |
| Cold Pest | 747.75 | 487.16 | |
| Warm Pest | 747.81 | 439.05 | |
| Independent runner | 1,007.49 | 592.41 | |
| Cold HTTP smoke | | | 1.51 |
| Warm HTTP smoke | | | 1.46 |

**Verified.** The 46 independent M3 Pest cases cover allowed and denied stock effects, retained scope, version binding and v1/v2 intake. Each full Pest pass runs 65 forced native schedules, 30 linked draft and reference-retention schedules and ten v2 intake schedules. Each ordering runs five times, for 420 successful trials across the four passes. The locked Python 3.13 client suite passed all 81 tests. [Independent cases](tests/Feature/M3Blackbox), [v2 schedules](tests/Feature/M3Intake/TransactionTest.php), [client tests](../tools/uploads-v2/tests).

**Verified.** The browser run at `efa3841` passed 99 of 100 cases in 541.57 s, including all 50 desktop cases. The mobile receipt case exposed a saved quantity that failed autosave when its item was absent from the first catalog page. The dedicated regression supplies 50 real catalog results ahead of the saved item, verifies the omission in the server response, and checks the persisted quantity, allocation and reopened display. It reproduced the autosave failure in both viewports on the earlier image, then passed both with `6923591` in 13.17 s including the launcher. Its screenshots at 1440 × 900 and 390 × 844 had zero serious or critical axe violations. [Receipt regression](tests/browser/admin.spec.ts), [receipt editor](resources/js/components/ReceiptEditor.vue).

**Verified.** The browser correction and PDF smoke passed at both viewports in 26.70 s including the launcher. It denies a correction action with incomplete scope, then reverses the saved receipt, follows both audit links and downloads a queued PDF with a 612 × 792 point Letter media box. The captured views had zero serious or critical axe violations. The worker cases also cover embedded Chinese fonts, private delivery and publication fencing. [Browser correction and print cases](tests/browser/m3-s3.spec.ts), [PDF publishing cases](tests/Feature/M3DraftAuditPrint/PublishingTest.php).

## Source size

**Verified.** Physical lines in tracked sources on the M3 branch, including fixtures and test harnesses. Backend includes bootstrap, config, migrations and routes. Frontend includes Vue, styles, views and tracked public PHP and JavaScript. [Backend](app), [migrations](database/migrations), [frontend](resources), [tests](tests), [intake client](../tools/uploads-v2).

| Area | Files | Lines |
| --- | ---: | ---: |
| Backend and schema | 119 | 18,240 |
| Frontend, views and public scripts | 75 | 7,472 |
| Pest and harnesses | 41 | 9,754 |
| Browser tests and fixtures | 8 | 3,142 |
| Python intake client and tests | 21 | 9,676 |

## Staging upgrade

**Verified.** The existing `kufang/deploy/deploy.sh up IMAGE_TAG` flow stops web, worker and scheduler, applies the two forward M3 migrations and restarts the services on the selected image. The draft migration backfills `last_saved_at` under the table lock and adds version-bound reviews, signed evidence, display preferences and queued print records. The intake migration preserves v1 plans while adding v2 operation lineage and evidence parents. The image includes Cairo, Pango and Noto Sans CJK for PDF delivery. [Deploy activation](deploy/deploy.sh), [draft migration](database/migrations/sql/000009_m3_draft_audit_print.sql), [intake migration](database/migrations/sql/000009_m3_intake_operations.sql), [runtime image](docker/Dockerfile).

**Verified.** The only new optional setting is `KUFANG_OPERATOR_COMMAND_PREFIX`. Staging Compose defaults it to `kufang/deploy/deploy.sh operator`. The migrations preserve each room's phase. To activate a commissioning room, review its opening and have a scoped operator with direct `commission` confirm the permanent transition. For a new live-room intake plan, use the v2 transaction commands and capture a fresh basis. A recount requiring a second approver goes through native review. [Staging settings](deploy/compose.staging.yml), [room and intake rules](../docs/project/contracts/M3.md#g--going-live), [client commands](../tools/uploads-v2/README.md).

## Outside this verification

**Verified scope.** LOAN-04 (separate legacy lending switches) and CNT-04 (retired count scope and baseline controls) are Rejected and were skipped. Browser verification uses Chromium viewport emulation. Physical iPhone image picking, a remote staging upgrade and production data were outside this run. [Requirements](../docs/project/REQUIREMENTS.md), [Playwright configuration](playwright.config.ts), [M3 brief](../docs/project/briefs/M3-orchestrator.md#exit-gate).

# M4 · Reports, exports, media and notifications

**Verified scope.** M4 delivers the dashboard, nine browse views, effective history, reconciliation and saved views (REP-01/02/03/06/08). It adds queued XLSX, CSV and PDF exports, private archives and spreadsheet safety (REP-04/05, IMP-05), private galleries and attachments (MED-01/02/04), and the inbox, optional Web Push and expiry digest (NOT-01). RN-STG-04 adds a bounded wait for the shared decoder permit and a correlated retry when the wait expires. [Frozen addendum](../docs/project/contracts/M4.md), [requirements](../docs/project/REQUIREMENTS.md), [decoder handling](app/Domain/Media/Media.php).

## Gate reproduction

**Verified.** Root ran the final three gates at `49e7c98` on WSL2 with Docker and disposable PostgreSQL 18.7, after the M4R, M4R2 and M4R3 fixes. All three exited 0. Run the profiles serially from the repository root. The launcher prints each report directory. The production gate uses the hooks-off runtime and HTTP smokes. [Gate script](../scripts/m-gate.sh), [frozen commands](../docs/project/contracts/M4.md#h--self-check-against-frozen-interfaces-and-independent-runner).

```sh
KUFANG_STACK=kufang2-m4-gate-dev P3A_HTTP_PORT=8340 P3A_DB_PORT=8341 ./scripts/m-gate.sh dev
KUFANG_STACK=kufang2-m4-gate-prodtest P3A_HTTP_PORT=8340 P3A_DB_PORT=8341 ./scripts/m-gate.sh production-test
KUFANG_STACK=kufang2-m4-gate-prod P3A_HTTP_PORT=8340 P3A_DB_PORT=8341 ./scripts/m-gate.sh production
```

| Verified check | Dev | Production-test | Production |
| --- | ---: | ---: | ---: |
| Gate exit | 0 | 0 | 0 |
| Offline shared suite | 35 passed, 10 database cases skipped | 35 passed, 10 database cases skipped | 35 passed, 10 database cases skipped |
| Shared suite with PostgreSQL | 45/45 | 45/45 | — |
| SQL probes | 87/87 | 87/87 | — |
| Independent runner, passed / failed / deferred | 84 / 0 / 3 | 84 / 0 / 3 | — |
| Allowed / denied / assertions / retries / reconciliation failures | 5,146 / 1,073 / 39,747 / 14 / 0 | 5,146 / 1,073 / 39,747 / 14 / 0 | — |
| Cold Pest | 442 passed, 0 failed, 15,315 assertions | 442 passed, 0 failed, 15,315 assertions | — |
| Warm Pest | 442 passed, 0 failed, 15,315 assertions | 442 passed, 0 failed, 15,315 assertions | — |
| Playwright, 390×844 and 1440×900 | 128 passed, 2 skipped | — | — |
| Hooks-off HTTP smoke, cold and warm each | — | — | 5 allowed, 14 denied, 126 assertions |
| Startup with test hooks set | — | — | Refused |

**Verified.** The production HTTP smokes ignored injected test headers. Pint, Larastan, Vue type checking, ESLint, Composer validation, platform checks, Composer and pnpm audits, and the publication scan passed. The license audit evaluated 140 Composer and 398 pnpm entries with zero disallowed or unknown licenses. The production image passed the check for exclusion of build and test packages. [Gate script](../scripts/m-gate.sh), [production smoke](../prototypes/shared/src/p3a/p3b_production.py), [production image check](docker/verify-production-files).

The wall times below are from the M4R worker gates at `2f052f5`. Root's final gates took 4,452 s (dev), 2,339 s (production-test) and 461 s (production) in total, with cold builds of 383, 240 and 243 s.

| Verified launcher wall time (s) | Dev | Production-test | Production |
| --- | ---: | ---: | ---: |
| Cold build | 285.68 | 262.97 | 224.93 |
| Warm build | 5.05 | 4.97 | 4.78 |
| Stack startup | 12.56 | 11.41 | 13.10 |
| Cold Pest | 976.64 | 667.10 | — |
| Warm Pest | 974.86 | 610.02 | — |
| Independent runner | 1,084.71 | 589.41 | — |
| Playwright | 753.26 | — | — |
| Cold / warm HTTP smoke | — | — | 4.37 / 1.65 |

## Acceptance coverage

**Verified.** Each Pest pass ran 95 M4 cases and 347 earlier cases. All 20 original independent S0 HTTP cases passed, along with eight M4R export authorization cases, 30 export cases, 13 media cases, 12 notification cases and nine report cases. The XLSX and CSV parity case checks the visible Chinese column order, filtered and grouped rows, and per-unit totals across page boundaries. Format cases cover seven CSV formula triggers, explicit XLSX text and numeric cells, and Excel's 15-digit bound. The local push service received encrypted test deliveries. A grant loss, disabled account or revoked preference before dispatch suppressed the applicable delivery. [Independent cases](tests/Feature/M4Blackbox), [export format tests](tests/Feature/M4Exports/ArtifactTest.php), [mock push tests](tests/Feature/M4Notifications/PushTest.php).

**Verified.** Each cold or warm Pest run executes one forced schedule for each M4 concurrency case. Each schedule ran four times across the completed gate runs, twice in each test profile. These cover a report racing a stock commit, revoked report scope before publication, a superseded export lease, a stage published during cleanup, native and intake decoder exhaustion, release of the decoder before the deadline, and account disablement before push dispatch. M4R adds custody loss during guarded publication, both lock orders for cover supersession and ZIP publication, both lock orders for archive pinning and cleanup, and a race between two digest schedulers. [Report snapshot](tests/Feature/M4Reports/ReportsTest.php), [publication revocation](tests/Feature/M4Blackbox/ExportsTest.php), [export lease](tests/Feature/M4Exports/ExportHttpTest.php), [dispatch race](tests/Feature/M4Notifications/PushTest.php), [M4R export authorization](tests/Feature/M4Blackbox/ExportAuthorizationTest.php), [media races](tests/Feature/M4Media/MediaTest.php), [digest scheduling](tests/Feature/M4Notifications/InboxTest.php).

| Verified Chromium viewport | Existing passed | M4 passed | Skipped | Failed | M4 axe captures |
| --- | ---: | ---: | ---: | ---: | ---: |
| Desktop 1440 × 900 | 55 | 9 | 0 | 0 | 16 |
| Phone 390 × 844 | 55 | 7 | 2 | 0 | 14 |

**Verified.** The dev suite produced 328 PNG artifacts. Thirty direct M4 screenshots followed axe checks with zero serious or critical violations. The phone export skips follow D-012. [Browser configuration](playwright.config.ts), [M4 browser suites](tests/browser), [D-012](../docs/project/DECISIONS.md#d-012-owner-answers--first-release-scope-2026-12-04).

**Verified.** The D-071 capacity run used the integrated production worker image. Each fixture used one group per item and 32,767-character notes, with one note near the 16 MiB request ceiling. Both attempts returned `LIMIT` during retrieval. The download and summary routes returned 404, no export files remained, and neither run recorded an OOM kill. The 12 MiB retrieval budget charges projected data and bookkeeping before materialization. The 120-second deadline applies across retrieval, rendering and packaging. [Capacity fixture](tests/bench/m4-export-resources.sh), [retrieval budget](app/Domain/Reports/ReportExportBudget.php), [export deadline](app/Domain/Exports/ExportDeadline.php), [worker resources](deploy/compose.staging.yml).

| Verified capacity fixture at 160 MiB | Worker wall time | Process peak RSS | Cgroup peak | Outcome |
| --- | ---: | ---: | ---: | --- |
| CSV, 50,000 rows | 1.34 s | 75.57 MiB | 81.29 MiB | `LIMIT` |
| XLSX, 5,000 rows | 1.25 s | 75.39 MiB | 80.85 MiB | `LIMIT` |

## Source size

**Verified.** The following source deltas come from `git diff --numstat f124f88..2f052f5`. The backend includes bootstrap, configuration, routes and migrations. Frontend includes the service worker. The totals include dependency files and deployment tooling.

| Area | Changed files | Added lines | Removed lines |
| --- | ---: | ---: | ---: |
| Backend and schema | 69 | 7,368 | 95 |
| Frontend and service worker | 33 | 2,243 | 12 |
| Pest fixtures, harnesses and benchmark | 26 | 3,848 | 4 |
| Browser specs and fixtures | 4 | 527 | 0 |
| Dependency manifests and lockfiles | 4 | 1,419 | 111 |
| Runtime, deployment and documentation | 13 | 551 | 15 |
| Total | 149 | 15,956 | 237 |

## Staging upgrade

**Verified.** The standard deployment applies five migrations for exports, media, notifications, saved views and shared worker reads. The media migration assigns existing gallery order by attachment UUID within each item and place and retains superseded cover history. The scheduler queues existing image previews in batches of up to 100 unique digests and evaluates opted-in expiry digests after 08:00 America/New_York. The dedicated worker processes outbox jobs, including preview generation, exports and optional push. [Deployment flow](deploy/deploy.sh), [media migration](database/migrations/0001_01_01_000010_m4_media.php), [preview backfill](app/Domain/Media/MediaWork.php), [scheduler](routes/console.php).

**Recommendation.** Provision the persistent VAPID pair and provider allowlist when enabling push. Leave `KUFANG_MEDIA_RETENTION_SECONDS` unset until M6 defines the backup and media horizon. Capture the matched pre-M4 image, database and media before upgrading. [Staging upgrade and Web Push](deploy/README.md#m4-upgrade-and-web-push), [matched backup](deploy/README.md#capture-the-matched-pre-m4-release), [D-069](../docs/project/DECISIONS.md#L588).

**Verified.** The rollback guard passed six checks against disposable PostgreSQL. A local Compose restore recovered the matched M3 image, database and private media. [Rollback verification](deploy/verify-m4-rollback.sh), [matched restore](deploy/README.md#restore-the-matched-pre-m4-release).

## Outside this verification

**Verified scope.** The skipped non-R1 rows are REP-07 (ERPNext reporting join keys) and NOT-02 (Frappe Notification Log and Desk). Both are Rejected. M4 reused the MED-03 intake associations from M5. The browser gate used Chromium emulation and the push tests used a local mock service. Physical iPhone photo picking, actual closed-app Web Push and the staging upgrade remain root staging checks. [Requirements](../docs/project/REQUIREMENTS.md), [M4 brief](../docs/project/briefs/M4-orchestrator.md), [M4 acceptance](../docs/project/contracts/M4.md#g--allowed-and-denied-cases).

# M6 · Release readiness

## D-056 Mago re-check

**Verified in S4.** Mago 1.63.2 (Linux x86-64 asset SHA-256 `c02ea1e632cf77c6cd2eb46258b48a97dbf4f595d7a88c2d348a4a4d4fb55dc3`) scanned the 191 PHP files in `app/` and `tests/` at the S4 starting commit `2ab91da` with its locked development vendor dependencies. The offline Docker run used one CPU, 512 MiB, PHP 8.5 as the analysis target, one Mago thread, and the Laravel formatter and linter settings from the earlier experiment. These timings cover the starting tree. [D-056](../docs/project/DECISIONS.md#L416) · [Mago configuration and earlier benchmark](../docs/investigation/T-php-tooling.md#kufang-benchmark)

| Command | First run | Immediate repeat | Result |
| --- | ---: | ---: | --- |
| `mago --config /bench/mago.toml --colors never fmt --check` | 0.222 s | 0.230 s | 178 files would reformat |
| `mago --config /bench/mago.toml --colors never analyze --reporting-format=json` | 2.375 s | 1.942 s | 7,183 diagnostics |
| `mago --config /bench/mago.toml --colors never lint --reporting-format=json` | 0.153 s | 0.164 s | 5,973 diagnostics |

**Verified in S4.** Each command exited 1 in both runs. The check left source files untouched. D-056 retains Pint, Larastan and Pest in the production toolchain. [D-056](../docs/project/DECISIONS.md#L416)

## Staging and uploads client

**Verified.** On the integration branch, `KUFANG_UPLOADS_TEST_PORT=8349 uv run --offline --directory tools/uploads-v2 --locked pytest -q` passed 102 cases. The latest run took 6.64 s. The tests cover exact-key evidence retry, room and shelf rollups, split basis reads, bounded BZIP2 extraction, iterative descriptor matching, and the serialized plan size bound. [Uploads client tests](../tools/uploads-v2/tests)

**Verified in S4.** `bash kufang/deploy/verify-local.sh --ingress-only kufang-v2:76fb40e8df89` passed 15 local checks in 65.663 s against the starting app image. A synthetic sibling route stayed available while trusted HTTPS was exercised from two Traefik addresses. The native intake decoder returned `503 RETRYABLE` after 1.155 s with neither a staging record nor a receipt, then accepted one stage on exact retry. The export rollback guard refused a pre-M6 image with a generated export before stopping web. POSIX and S3 Compose topology checks passed and the local POSIX repository process started with its paired sockets and networking disabled. These results precede integrated M6 readiness and physical recovery verification. [Staging fixture](deploy/verify-local.sh) · [Export generation guard](deploy/m6-rollback.sql)

**Verified in S4.** The locked audit covered 140 Composer packages, 460 pnpm package versions and seven Python versions, with zero reported advisories or disallowed licenses. The frontend lock has no PrimeVue or PrimeUIX. The CSP fix adds a direct dependency on the existing `@vueuse/core` 14.4.0 resolution. The package version inventory is unchanged. [Support policy and audit evidence](../docs/ops/support-policy.md) · [Frontend lock](pnpm-lock.yaml)

**Verified in the staging recovery follow-up.** The deployment CLI exposes POSIX scratch restore, expiry and recovery holds against the configured repository. The worker's Docker command fixture passed 40 cases and 166 assertions, including 31 denial cases. Shell syntax checks passed for five scripts. Scratch verification uses fresh volumes and a read-only repository mount with networking disabled. Staging acceptance remains root's run. [Staging recovery commands](../docs/ops/backup-recovery.md#verify-and-restore) · [Launcher](deploy/deploy.sh)

## Drill harness checks

**Verified.** The integration tree passed the three Python suites independently on WSL2.

| Command | Passed |
| --- | ---: |
| `PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s scripts/m6/load` | 12 |
| `PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s scripts/m6/release` | 5 |
| `PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s kufang/ops/backup` | 8 |

**Verified in S2.** The focused fixture smoke on V1 `29e16b6` exercised 12 offer classes, seven controls and six query-plan classes in 24.49 s. The independent check reconciled 1,749 holding keys, 15 receipts, 11 events, 1,095 stock legs and 89 loan legs. Omitting a signed stock leg failed reconciliation. The smoke used one representative request per class. [Fixture smoke](../scripts/m6/load/check_fixture.py) · [Load and release commands](../scripts/m6/load/README.md)

**Verified on M6 at `d3129c5`.** The same fixture smoke passed all 12 offer classes, seven controls and six plan classes in 26.87 s. It reconciled 1,749 holding keys including 78 retained zeros, 15 receipts, 11 events, 1,095 stock legs, 89 loan legs and 87 open allocations. The deliberately missing signed leg made the oracle fail on the M6 build. [Candidate fixture command](../scripts/m6/load/README.md) · [Oracle](../scripts/m6/load/workload.py)

**Verified in the connection-budget follow-up.** The original polling fixture reproduced 10 worker-role and two draft-worker connection refusals in a 57.51 s control. Four native one-second pollers and role limits totaling 32 application slots covered the worker, heartbeat and scheduler sessions. The fixed fixture peaked at 19 application and 21 total connections at both memory caps, published six synthetic CSVs on their first attempt in each check and recorded the scheduler heartbeat. The 3 GiB check took 47.65 s and the 1.5 GiB check took 49.11 s. The timed offer schedule and acceptance bounds stayed fixed. [Connection budget and verification](../scripts/m6/load/README.md)

## Focused backup recovery

**Verified in S1.** The local POSIX fixture used image `sha256:3d96318dd4c8228f920aab3a8c77957a07d28890cd4f73e36d3d1c9d3f322e69` with PostgreSQL 18.7, pgBackRest 2.60.1 and rclone 1.60.1. It passed encrypted full and differential backup, contiguous WAL readback, encrypted media manifest readback, and a SHA-256 check on the original recovered at an explicit UTC target. [Backup image](ops/backup/Dockerfile) · [POSIX recovery commands](../docs/ops/backup-recovery.md)

| S1 focused POSIX check | Result | Wall time |
| --- | --- | ---: |
| Named physical restore | Passed | 30.498 s |
| Explicit UTC restore | Passed | 19.137 s |
| Interior WAL segment removed | Recovery rejected at archive verification | 16.085 s |
| Exact WAL segment restored in the same copy | Passed | 18.124 s |
| Required original removed | Recovery rejected at media verification | 19.158 s |
| Exact original restored in the same copy | Passed | 17.911 s |
| Verify oldest retained point during expiry | Passed | 20.166 s |

**Verified in S1.** An active restore hold blocked expiry admission. The fresh expiry fixture removed zero objects and the subsequent checkpoint verified six WAL segments and one original. These are focused smoke timings. The measured application RPO/RTO drill includes the recovery and authorization checks in the frozen contract. POSIX and S3 staging Compose both rendered with no host ports and separate backup state and repository mounts. The S3 reader and expiry recipe awaits an isolated endpoint exercise. [Recovery and expiry](../docs/ops/backup-recovery.md) · [Frozen measurement](../docs/project/contracts/M6.md#g--test-list-and-frozen-contract-self-check)

## Decisive release transition and physical restore

**Verified on WSL2 · INV-18, ADV-17, ADV-02, ADV-15, ADV-16.** `python3 scripts/m6/recovery/run.py --revision d3129c5 --output "$M6_OUTPUT/physical-recovery.json"` passed on the isolated production-test app and a local POSIX repository with no other drill or browser suite running. RPO was **21.094 s** against 900 s. RTO was **26.168 s** against 7,200 s, including application readiness, reconciliation, authorization, replay and reissue. The whole command took 350.93 s including builds, fixture setup, the two faults and repairs, and cleanup. The backup DB image config digest was `sha256:630d48eb021e7c2b99a7bb0d4582a07b7dc1f52b9fe2b6e507bd616e4ffbc97b`. [Recovery driver](../scripts/m6/recovery/run.py) · [Contract](../docs/project/contracts/M6.md#g--test-list-and-frozen-contract-self-check)

| Verified fault in a disposable repository copy | Phase that rejected recovery | Rejection time | Verified after repair |
| --- | --- | ---: | ---: |
| Interior WAL segment omitted | Archive | 15.214 s | 18.877 s |
| Required original omitted | Media | 18.185 s | 18.582 s |

**Verified.** The equivalent checkpoint capture held writers for 0 ms. The higher event ID committed before the cutoff and survived. The lower ID committed after the cutoff and was absent until it was explicitly reissued. Three retained events, one lost acknowledgement and one reissued event reconciled. The app verified authorized SHA-256 downloads of an original, a thumbnail, an archived export and its summary, with denied requests for the same four resources. [Application drill and oracles](../scripts/m6/recovery/drill.py) · [Checkpoint capture](ops/backup/backup.py)

**Verified on WSL2.** `KUFANG_M6_PORT_BLOCK=8340 python3 scripts/m6/release/run.py --revision d3129c5 --slot orchestrator --output "$M6_OUTPUT/release-transition.json"` passed in 113.69 s using revision-checked local images. V1 `29e16b6` has the same application tree as `3cd6210`. The V2 readiness checks returned 503 before migration and 200 after migration, and forward repair returned 200. Both HTTP acknowledgement-loss controls passed. The worker faults exercised death after durable derivative bytes but before DB publication, and death after PostgreSQL committed but before the worker saw the acknowledgement. The native schema-version-one payload survived activation and V2 reclaimed the expired lease. The stale V1 publisher was blocked, and the isolated fence mutation made the stale-publication assertion fail. The oracle verified 6 receipts, 6 signed legs, 15 holding keys, 12 durable effects across 13 intents and one retained unsupported intent. The shipping image refused test hooks. [Release driver](../scripts/m6/release/run.py) · [PostgreSQL fault relay](../scripts/m6/release/pg_fault.py)

| Verified release image | Image ID |
| --- | --- |
| V1 production | `sha256:1e322e28b6d48640fd4fa9a869cf75045e99fb482419ccc036a317fc2afa06de` |
| V2 production | `sha256:b46b2fb20600486acd97b0ea713afd46e9e66ff185523e67c6fcc6df5e21d0b6` |
| V1 production-test | `sha256:f131fc73f2a7a46e9fe70112264aeff5dc0340adbfca279fa4131a07874696c9` |
| V2 production-test | `sha256:c72978018cf117f755703221d6c73e192adecbf54f93151a2fbbcd69e81333a4` |

## Export capacity and hardening

**Verified in S3 at `bef9bba`.** The short-note worker runs used the 160 MiB container cap. Each completed at the frozen row ceiling with no OOM and a cgroup peak below 120 MiB. [Capacity fixture](tests/bench/m4-export-resources.sh) · [Frozen criteria](../docs/project/contracts/M6.md#f--hardening-and-app-regression-acceptance)

| Format | Rows | Worker wall time | Cgroup peak |
| --- | ---: | ---: | ---: |
| Grouped CSV | 50,000 | 34.73 s | 116.71 MiB |
| Ungrouped CSV | 50,000 | 19.10 s | 94.26 MiB |
| Grouped XLSX | 5,000 | 9.82 s | 90.91 MiB |
| Ungrouped XLSX | 5,000 | 5.30 s | 81.48 MiB |

**Verified in S3.** Both maximum-note fixtures and the one-past row, cell and byte limits returned `LIMIT`. A stalled write, publication rehash and fsync each returned `LIMIT` with zero published artifacts, followed by a successful explicit retry. A targeted Pest run passed 109 cases and 1,963 assertions in 121.43 s. The PostgreSQL log regression passed one case and 29 assertions and observed operational WARNING and ERROR output with the private value suppressed. [Export work and budget](app/Domain/Exports/ExportWork.php) · [Feature tests](tests/Feature) · [Role log settings](docker/postgres/roles.sql)

## Accessibility and CSP

**Verified on WSL2.** `KUFANG_A11Y_REQUIRE_CSP=1 ./kufang/run browser tests/browser/m6-accessibility.spec.ts` ran against the production-test image at `d3129c5`. Chromium passed six desktop and six mobile cases in 167.43 s, with zero failures or skips and 16 attached screenshots. Normal navigation produced zero CSP violations. The separate denial probes blocked inline style, inline script and framing on both viewports. [Browser matrix and probes](tests/browser/m6-accessibility.spec.ts) · [Reproduction](../docs/ops/accessibility-validation.md)

**Verified.** Axe reported zero violations. The mobile scans returned incomplete automatic contrast results for clipped table content in seven states. The delivered styles give report text 13.93:1 and link text 7.01:1 against the light report header. On white the ratios are 14.59:1 and 7.33:1. The test also checked keyboard focus, touch size, language and cancellation behavior on the exercised controls. [Table styles](resources/js/components/reports/ReportTable.vue) · [Colors and focus styles](resources/css/app.css) · [Static palette](resources/css/nuxt-palette.css)

**Verified.** The first run caught style elements inserted by the Nuxt UI palette, VueUse color transition and Inertia progress indicator. The candidate delivers the palette and progress styles as same-origin CSS and applies the color preference without the transition stylesheet. The catalog unit conversion controls now use a grouped legend after axe flagged their heading order. [Vite integration](vite.config.ts) · [Application entry](resources/js/app.ts) · [Catalog form](resources/js/components/ItemForm.vue)

## Security self-review

**Verified source checks.** The table covers the OWASP ASVS L2 areas selected by the brief. Worker and integration test results are recorded with their respective runs. Root owns the independent security review. [M6 brief](../docs/project/briefs/M6-orchestrator.md#scope)

| Area | Evidence checked |
| --- | --- |
| Authentication and sessions | Argon2id uses a matching dummy hash for absent logins. Login and network throttles use distinct guarded buckets. Session tokens are random and stored by digest, login retires the prior session, and cookie settings include `Secure`, `HttpOnly` and `SameSite=Lax`. Browser device retirement requires enrollment proof. [Sessions](app/Domain/Access/Session.php) · [Device enrollment](app/Domain/Notifications/PushDevices.php) |
| CSRF | Login checks the configured origin and request scheme/host. API writes verify the session-bound CSRF digest. Logout token recovery and use require the same origin. [Login and logout](app/Domain/Access/Session.php) · [Write authorization](app/Domain/Access/Access.php) |
| Access control | Reads require the current principal's scope. Media downloads check the associated record before returning bytes. The detailed ops route is denied at the public listener and requires the internal listener and a file-provisioned bearer. [Scope resolution](app/Domain/Access/Access.php) · [Media authorization](app/Domain/Media/Media.php) · [Ops controller](app/Http/Controllers/OpsController.php) · [Listener](docker/nginx.conf) |
| File handling | Nginx bounds request bodies and slow upload admission. The app checks media signatures, sizes and decoded dimensions. Native original and preview responses use private, non-cacheable delivery. [Ingress limits](docker/nginx.conf) · [Upload deadline](docker/upload-deadline.lua) · [Media validation and delivery](app/Domain/Media/Media.php) |
| Headers and edge | HSTS depends on the resolved HTTPS scheme. Nginx emits CSP for production HTML and worker scripts, refuses framing and omits its version. Only the validated edge subnet can supply forwarded scheme and client address. [Header configuration](docker/security-headers.conf) · [Forwarded trust](docker/nginx.conf) · [Edge validation](deploy/validate-edge.py) |
| Secrets and test hooks | Staging requires owner-only deployment configuration. The pgBackRest repository server reachable from the DB container can return any repository option, including the cipher pass and, with an S3 target, the S3 access key and secret, and permits repository writes and removals. The optional ops bearer mounts inside web, where application code can read it. The production entrypoint rejects the test-hook variable and the production image check requires test sources and build tools to be absent. [Deployment launcher](deploy/deploy.sh) · [Backup mounts](deploy/compose.backup.yml) · [Repository broker](ops/backup/repository.py) · [pgBackRest 2.60.1 option protocol](https://github.com/pgbackrest/pgbackrest/blob/release/2.60.1/src/config/protocol.c) · [Ops bearer mount](deploy/compose.ops-token.yml) · [Production entrypoint](docker/start) · [Production files check](docker/verify-production-files) |
| Logging | API failures emit a route template and correlation ID. Database failures add a validated SQLSTATE. The login-role settings and regression test cover PostgreSQL statement and diagnostic redaction. [API error logging](app/Http/ApiFailure.php) · [DB error logging](app/Domain/Shared/DatabaseFailure.php) · [Database roles](docker/postgres/roles.sql) |
| Dependencies | The locked Composer, pnpm and Python inventories, advisories and licenses appear in the support policy. The production build verifies the delivered frontend file hashes. [Support and audit evidence](../docs/ops/support-policy.md) · [Production files check](docker/verify-production-files) |

**Verified.** The integrated license check processed 140 Composer and 398 installed pnpm versions plus the platform-specific lock entries, with zero disallowed or unknown licenses. The V2 shipping image passed the frontend file hash and build/test artifact check. The archived integration tree at `c9b515d` passed the Gitleaks publication scan with zero findings. [License checker](docker/licenses.py) · [Production files check](docker/verify-production-files) · [Publication gate](../scripts/m-gate.sh)

## Load measurements

**Verified baseline · CONTRACT ISSUE M6-01.** On WSL2, the `b7c6f61` 10× no-backup control for `timed-peak-with-backup` (ADV-14/20/30) ran with the backup services provisioned in the 2 vCPU / 3 GiB envelope. It completed 2,160/2,160 main offers in the 180 s window at 12.000/s, above the 11.4/s floor. The warmup and timed drain both left queued work. The timed drain reached 120.061 s. Both 1,000-line posts timed out at 30 s against the 20 s limit. Ten image uploads received HTTP 503 `RETRYABLE` in 1–2 ms. The receipt identity check found ten expected keys absent and the separate full-key holding comparison matched. Durable publication checks could not complete after the receipt mismatch. Peak sampled aggregate memory was 793.81 MiB, maximum database usage was 21 application and 22 total connections, and at most three locks waited concurrently. The observer recorded zero service OOM events, restarts, swap use, database deadlocks or sampling errors. The sample took 663.52 s including setup, both offer windows, drains, and teardown. No other gate or browser suite ran during the measurement. [Method and reproduction](../scripts/m6/load/README.md) · [Frozen thresholds](../docs/project/contracts/M6.md#d--load-method-and-contract-issue-m6-01)

| Verified no-backup control class | Completed samples | p50 / p95 / p99 offer-to-response (s) | M6-01 p95 / p99 (s) |
| --- | ---: | ---: | ---: |
| Current holdings and balances | 1,188 | 0.034 / **1.031** / 1.295 | 1 / 2 |
| Historical reads | 214 | 0.035 / 1.046 / 1.238 | 2 / 4 |
| Ordinary mutations, count pairs and successful evidence posts | 768 | 0.063 / 1.596 / 1.985 | 2 / 4 |
| Successful evidence uploads | 10 | 0.720 / 1.523 / 1.523 | 3 / 6 |
| CSV enqueue | 2 | 0.234 / 0.239 / 0.239 | 3 / 6 |

**Verified baseline · CONTRACT ISSUE M6-01.** The matched `b7c6f61` peak with backup also completed 2,160/2,160 main offers at 12.000/s. Both 1,000-line posts timed out after 30 s, 13 image uploads returned 503 `RETRYABLE`, and queued work persisted at the 120.379 s drain. The receipt check found 13 expected identities absent and the separate full-key holding comparison matched. The differential completed in 19.896 s. The overall backup command ran for 54.307 s in the peak and the combined checkpoint failed before WAL and media verification. It reported the equivalent capture method and a 0 ms writer hold. Peak combined memory was 803.38 MiB, maximum database usage was 21 application and 23 total connections, and up to six locks waited. The observer recorded zero OOM events, restarts, swap use, database deadlocks or sampling errors. The sample took 652.25 s and the full pair took 1,793.81 s including app and database image builds. [Measurement driver](../scripts/m6/load/run.py) · [Backup proof check](../scripts/m6/load/measure.py)

| Verified backup-overlap class | Completed samples | p50 / p95 / p99 offer-to-response (s) | M6-01 p95 / p99 (s) |
| --- | ---: | ---: | ---: |
| Current holdings and balances | 1,188 | 0.035 / **5.666** / **6.269** | 1 / 2 |
| Historical reads | 214 | 0.036 / **5.725** / **6.181** | 2 / 4 |
| Ordinary mutations, count pairs and successful evidence posts | 765 | 0.080 / **6.408** / **12.584** | 2 / 4 |
| Successful evidence uploads | 7 | 1.110 / 2.442 / 2.442 | 3 / 6 |
| CSV enqueue | 2 | 0.229 / 0.233 / 0.233 | 3 / 6 |

**Verified source.** The original worker starts a fresh Laravel process for each poll and notification preparation also launches a PHP heartbeat process. The load generator sends its four authorized sessions through one Docker ingress identity, and nginx allows one concurrent upload per client address. A timed-run reconciliation diagnostic compared DB receipt rows with oracle expectation objects when reporting the missing identities. That difference count cannot establish a payload mismatch. [Worker entry point](docker/worker) · [Notification preparation](app/Domain/Notifications/NotificationWork.php) · [Upload admission](docker/nginx.conf) · [Receipt reconciliation](../scripts/m6/load/workload.py)

**Verified follow-up checks.** On `b32aef7`, the capped fixture passed 12 offer classes, seven controls, six query-plan classes and the signed-leg mutation. It reconciled 1,749 holdings, 15 receipts, 11 events, 1,095 stock legs, 89 loan legs and 87 open allocations. The four synthetic ingress identities held concurrent upload slots. Each same-identity overlap was denied even with a different submitted forwarding header. The command took 201.07 s including the app build. The focused Pest rerun at `5518766` passed eight cases and 181 assertions in 30.55 s. It covered a 251-line batch rollback, all successful signed legs, idempotent replay, two native worker loop cases and earlier lease and attempt-budget tests. [Focused fixture](../scripts/m6/load/check_fixture.py) · [Ingress configuration](../scripts/m6/load/ingress.conf) · [Worker loop tests](tests/Feature/M4Notifications/WorkerLoopTest.php) · [Posting tests](tests/Feature/InventoryTest.php)

## Exact-cap rerun

**Verified · CONTRACT ISSUE M6-01.** The `61fbe28` 10× no-backup control ran on WSL2 with the S1 overlay provisioned and exact CPU quotas totaling 2 vCPU. All 2,160 main offers completed during the peak at 12/s, and the two 1,000-line posts committed in 6.59 s and 6.77 s. The timed queue drained in 59.98 s and the warmup queue in 17.99 s. The combined memory peak was 774.63 MiB. The observer recorded at most 20 application and 21 total DB connections, five lock waiters and zero OOMs, restarts, deadlocks or observation errors. Six uploads received 503 `RETRYABLE` while a preceding request from the same synthetic identity was still in flight. Five of these failures took 1–2 ms. The independent full-key holding comparison matched. The oracle found six expected receipt identities absent and stopped before verifying the remaining terminal effects. The run took 493.57 s including setup and teardown. [Measurement driver](../scripts/m6/load/run.py) · [Native upload admission](docker/nginx.conf) · [D-073 thresholds](../docs/project/contracts/M6.md)

| Verified no-backup class | Successful samples | p50 / p95 / p99 offer-to-response (s) | M6-01 p95 / p99 (s) |
| --- | ---: | ---: | ---: |
| Current holdings and balances | 1,188 | 0.035 / **2.064** / **3.378** | 1 / 2 |
| Historical reads | 214 | 0.034 / **2.112** / 3.573 | 2 / 4 |
| Ordinary mutations, count pairs and successful evidence posts | 772 | 0.069 / **3.243** / **4.540** | 2 / 4 |
| Successful evidence uploads | 14 | 1.961 / **3.781** / 3.781 | 3 / 6 |
| CSV enqueue | 2 | 0.352 / 0.352 / 0.352 | 3 / 6 |

**Verified prior control.** The interrupted exact-cap rerun used the same runtime source at `b32aef7` with the `61fbe28` harness. Its no-backup sample had current p95/p99 of 0.814/1.514 s and a maximum bulk post time of 5.600 s. It reconciled 9,346 holdings, 849 receipts, 783 events, 2,997 stock legs, 260 loan legs, 86 open loan allocations and 805 worker intents. CSV and derivative maxima were 11.924 s and 37.682 s. It recorded zero unplanned HTTP responses. The report revocation control did fail because the explicit test worker used its fixed clock, earlier than the newly enqueued job's run time. The follow-up sets the real clock for these explicit claims and tests the successful download, the denied publication and download, and access after regrant. [Revocation control](../scripts/m6/load/run.py) · [Test clock](app/Testing/TestExecutionContext.php)

**Verified backup overlap · CONTRACT ISSUE M6-01.** The matched sample completed all 2,160 main offers at 12/s. The two bulk posts completed in 8.23 s and 8.74 s. Warmup and timed queues drained in 15.88 s and 66.90 s. Eight image uploads received 503 `RETRYABLE` and eight expected receipt identities were absent. The independent holding comparison matched. The observer recorded a combined memory peak of 855.26 MiB, at most 20 application and 22 total database connections, five lock waiters and zero OOMs, restarts, deadlocks or observation errors. The sample took 493.88 s. The full pair took 1,022.41 s including the app and backup image builds. No other gate, browser suite or drill ran during either sample. [Timing and reconciliation](../scripts/m6/load/run.py) · [Observer](../scripts/m6/load/measure.py)

| Verified backup-overlap class | Successful samples | p50 / p95 / p99 offer-to-response (s) | M6-01 p95 / p99 (s) |
| --- | ---: | ---: | ---: |
| Current holdings and balances | 1,188 | 0.037 / **3.406** / **3.804** | 1 / 2 |
| Historical reads | 214 | 0.038 / **3.470** / 3.739 | 2 / 4 |
| Ordinary mutations, count pairs and successful evidence posts | 770 | 0.089 / **4.744** / **6.857** | 2 / 4 |
| Successful evidence uploads | 12 | 1.330 / **3.830** / 3.830 | 3 / 6 |
| CSV enqueue | 2 | 0.932 / 0.939 / 0.939 | 3 / 6 |

**Verified recovery proof.** The differential took 20.40 s. The combined command took 127.73 s and finished at second 132.73 of the 180 s peak. The equivalent capture took 19.20 s and held writers for 0 ms. It verified three contiguous 16 MiB WAL segments and a 31-entry encrypted media inventory with 25 copied objects. The matched sample's current, historical and ordinary p95 rose by 1.342 s, 1.358 s and 1.501 s respectively. The writer-hold latency recorded by the barrier comparison is zero. [Capture and readback](ops/backup/backup.py) · [Overlap checks](../scripts/m6/load/measure.py)

**Verified contention.** An additional host cgroup sample from seconds 5–40 of the backup peak measured 25.52 CPU-seconds for PostgreSQL over 34.02 s, with quota throttling in all 340 reported CPU periods. PHP/nginx used 12.62 CPU-seconds with throttling in 45 of 340 periods. PostgreSQL accumulated 124.45 CPU-seconds during the run versus 114.48 in the control. The backup repository accumulated 22.79 versus 3.18 CPU-seconds. Both samples reached five concurrent lock waiters and four leased jobs. They drained within the frozen bound. No-backup reads above 1 s clustered from seconds 5–30, during and after the bulk and image offers. [Service limits](../scripts/m6/load/stack.py) · [Offer schedule](../scripts/m6/load/workload.py)

**Verified focused revocation check.** On the same `61fbe28` runtime with the follow-up harness, the fixture passed 12 offer classes, eight controls, six plan classes and the signed-leg mutation in 34.95 s. The worker claimed a queued report once and denied publication after the grant was revoked. An existing report's original bytes were available before revocation, denied while revoked, and identical after regrant. The oracle reconciled 1,749 holdings, 15 receipts, 11 events, 1,095 stock legs, 89 loan legs and 87 open loan allocations. The load harness unit suite passed 15 cases. [Focused fixture](../scripts/m6/load/check_fixture.py) · [Revocation control](../scripts/m6/load/run.py) · [Harness tests](../scripts/m6/load/test_harness.py)

**Recommendation · CONTRACT ISSUE M6-01.** Keep the D-073 limits pending root review. The 2 vCPU / 3 GiB run remains blocked on unplanned upload denials as well as latency. Test 3 vCPU / 3 GiB with 1.25 vCPU for PostgreSQL, 0.875 for app and ingress together, 0.375 each for the worker and backup repository, and 0.125 for the scheduler. Retain the same timed schedule, role budgets, ingress limits and reconciliation checks. [D-073 ruling](../docs/project/contracts/M6.md) · [Current caps and connection limits](../scripts/m6/load/stack.py)

## Paired capped load

**Verified on WSL2 · INV-06, INV-10, INV-11, INV-15, INV-20, INV-24.** `paired-capped-load` used the `61fbe28` app and `d4e19f5` harness. Each of the three 10× primary mixed peaks completed 2,160/2,160 main offers during the window at 12.000/s. No other gate, browser suite or drill ran during the measurements. [Paired matrix](../scripts/m6/load/run.py) · [Frozen thresholds](../docs/project/contracts/M6.md)

| Verified 10× mixed peak | Current p95 / p99 (s) | Historical p95 / p99 (s) | Ordinary p95 / p99 (s) | Bulk max (s) | Drain (s) | Result |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| 1 | 0.917 / 1.351 | 0.757 / 1.324 | 1.607 / 2.424 | 5.489 | 62.475 | Pass |
| 2 | 0.876 / 1.406 | 0.989 / 1.424 | 1.762 / 2.317 | 5.977 | 58.214 | Two unplanned upload 503s |
| 3 | **1.004** / 1.310 | 1.051 / 1.298 | 1.666 / 2.335 | 5.183 | 62.066 | Current-read p95 miss |

**Verified correctness evidence.** Runs 1 and 3 independently reconciled 9,346 holdings, 849 receipts, 783 events, 2,997 stock legs, 260 loan legs, 86 open loan allocations and 805 worker intents each. Their CSV maxima were 17.958 s and 9.295 s, and image derivative maxima were 40.795 s and 40.199 s. Run 2 matched the full-key holding projection and found two expected upload receipt identities absent. All three passed the separate scope revocation challenge. Peak aggregate memory across the three was 707.79 MiB, total DB sessions peaked at 20 and lock waiters at six. The samples recorded zero OOMs, restarts or observation errors. [Reconciliation](../scripts/m6/load/workload.py) · [Durable worker verification](../scripts/m6/load/measure.py)

**Verified 1× observer repeat.** The original 1× mixed sample passed the application, latency and reconciliation checks. Its resource check failed when a process exited during a procfs status read. The regression test covers both exit exceptions and verifies that permission errors still fail sampling. With the corrected observer, the repeated steady and mixed samples both passed and recorded no observer or HTTP errors. The steady sample completed 720/720 offers at 4/s and reconciled 748 holdings. The mixed sample completed 2,160/2,160 offers at 12/s, reconciled 2,749 holdings and 805 worker intents, and drained in 55.437 s. Current-read p95/p99 was 0.326/0.752 s. Bulk, CSV and derivative maxima were 6.654 s, 7.040 s and 36.898 s. Both runs together took 683.55 s. [Observer fix](../scripts/m6/load/measure.py) · [Regression test](../scripts/m6/load/test_harness.py)

**Verified 10× steady.** The sample completed 720/720 main offers in-window at 4/s and reconciled 7,345 holdings. Current-read p95/p99 was 0.049/0.107 s and drain 0.135 s. It recorded zero lock waiters, OOMs, observation errors or unplanned outcomes. [Paired matrix](../scripts/m6/load/run.py)

**Verified 100× primary · CONTRACT ISSUE M6-01.** The steady sample completed 720/720 main offers at 4/s and reconciled 73,315 holdings. Its current-read p95/p99 was 0.126/0.192 s, drain 0.899 s and aggregate memory peak 870.54 MiB. The mixed peak completed 1,626/2,160 main offers in-window (75.28%, 9.033/s) against the 95% floor. All main offers eventually returned. Twelve image uploads received 503 `RETRYABLE` and their expected receipts were absent. The independent holding comparison matched and the separate report scope challenge passed. The queue still held work at the 120.078 s drain. Both 1,000-line requests committed, with a maximum of 11.371 s. The mixed sample took 769.22 s and recorded no OOMs or observer errors. [Timing driver](../scripts/m6/load/run.py) · [Outcome and durability checks](../scripts/m6/load/measure.py)

| Verified 100× primary peak class | Successful samples | p50 / p95 / p99 offer-to-response (s) |
| --- | ---: | ---: |
| Current holdings and balances | 1,188 | 32.200 / 50.982 / 53.552 |
| Historical reads | 214 | 32.245 / 51.008 / 53.406 |
| Ordinary mutations, count pairs and successful evidence posts | 766 | 33.356 / 54.324 / 106.333 |
| Successful evidence uploads | 8 | 8.308 / 11.254 / 11.254 |
| CSV enqueue | 2 | 4.461 / 5.764 / 5.764 |

**Verified 100× primary contention.** Holdings p95 was 50.992 s from planned offer and 5.950 s for the HTTP exchange. PostgreSQL throttled in 2,422/2,994 observed CPU periods, app/nginx in 1,390/2,461, and the worker in 2,466/2,958. The sample reached 467 eligible jobs, four leased jobs, 21 app/23 total database connections and four concurrent lock waiters. Peak aggregate memory was 1,222.09 MiB. The app container became unhealthy during the timed window when repeated local `/up` probes exceeded their two-second timeout. DB and ingress health probes stayed healthy at that observation. [Observer](../scripts/m6/load/measure.py) · [Local health probes](compose.yml)

**Verified 100× stress · CONTRACT ISSUE M6-01.** At 2 vCPU / 1.5 GiB the mixed peak completed 1,335/2,160 main offers in-window (61.81%, 7.417/s). Current-read p50/p95/p99 was 56.394/95.941/99.360 s, historical 56.615/95.901/98.483 s and ordinary mutations 58.660/99.393/149.380 s. Both bulk posts committed, with a maximum of 13.415 s. The independent holding comparison matched and the scope challenge passed. Twelve unplanned upload 503s left twelve receipt identities absent and the queue still held work at the 120.004 s drain. The worker's cgroup recorded 79 OOM events and 12 kills under its 320 MiB limit. Other services recorded zero OOM kills. The observer recorded up to 235 ready jobs, eight leases, four expired leases, four lock waiters and 25 app/26 total DB connections. Aggregate memory peaked at 1,099.96 MiB. The sample took 734.13 s and the full matrix took 4,403.04 s. The stress run records a correctness failure. [Stress caps](../scripts/m6/load/stack.py) · [Observed resource fields](../scripts/m6/load/measure.py)

## D-074 capped reruns

**Verified on WSL2.** The runtime for the mixed-peak reruns is `cbdd1ea`. Docker inspection verified the hard quotas for every measured service, including ingress. All samples used exactly 2 vCPU and zero configured swap. The 3,072 MiB envelope permits the existing 2,944 MiB no-backup allocation with 128 MiB reserved for the repository. The configured checkpoint and differential allocation is 3,072 MiB with the repository. The configured stress allocation is 1,536 MiB. The timed window remained 180 s after a separate 60 s warmup and reset. The harness counts upload retries separately and measures the logical upload from its first attempt. [D-074](../docs/project/contracts/M6.md) · [Commands and cases](../scripts/m6/load/README.md) · [Caps and observer](../scripts/m6/load/stack.py)

| Verified peak | Current p95 / p99 (s) | Historical p95 / p99 (s) | Ordinary p95 / p99 (s) | Upload p95 / p99 (s) | CSV enqueue p95 / p99 (s) |
| --- | ---: | ---: | ---: | ---: | ---: |
| 1× mixed peak | 0.300 / 0.852 | 0.291 / 0.892 | 1.001 / 1.696 | 1.167 / 1.253 | 0.300 / 0.300 |
| 10× mixed peak 1 | 1.160 / 1.482 | 1.236 / 1.566 | 1.978 / 2.460 | 2.394 / 3.308 | 0.311 / 0.311 |
| 10× mixed peak 2 | 0.959 / 1.228 | 0.936 / 1.189 | 1.674 / 2.098 | 1.391 / 1.482 | 0.123 / 0.123 |
| 10× mixed peak 3 | 0.974 / 1.279 | 1.007 / 1.321 | 1.690 / 2.233 | 1.427 / 1.427 | 0.188 / 0.188 |
| **10× median** | 0.974 / 1.279 | 1.007 / 1.321 | 1.690 / 2.233 | 1.427 / 1.482 | 0.188 / 0.188 |
| D-074 gating limits | 1 / 2 | 2 / 4 | 2 / 4 | 3 / 6 | 3 / 6 |

**Verified evaluation.** The 1× and checkpoint-only peaks use their own percentiles. The three 10× mixed repetitions use the median of each class's p95 and p99. The differential pair and 100× peaks report latency as characterization. [D-074](../docs/project/contracts/M6.md)

| Verified peak | Main offers in-window | Uploads / retries | Bulk max (s) | CSV durable max (s) | Image durable max (s) | Drain (s) | Result |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| 1× mixed peak | 2,160/2,160 (100.00%) | 20 / 0 | 5.748 | 6.259 | 35.202 | 53.771 | Pass |
| 10× mixed peak 1 | 2,160/2,160 (100.00%) | 20 / 14 | 6.300 | 7.204 | 41.956 | 64.427 | Per-run checks passed |
| 10× mixed peak 2 | 2,160/2,160 (100.00%) | 20 / 0 | 5.718 | 9.881 | 36.392 | 64.107 | Per-run checks passed |
| 10× mixed peak 3 | 2,159/2,160 (99.95%) | 20 / 0 | 5.544 | 9.135 | 36.509 | 63.520 | Per-run checks passed |
| D-074 gating limits | ≥95% | Every offer succeeds within budget | ≤20 | ≤120 | ≤120 | ≤120 | |

| Verified peak | Holding keys | Receipts / durable intents | Cgroup memory peak (MiB) | DB app / total / lock waiters | DB CPU throttled / periods | Worker OOM events / kills | Wall (s) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1× mixed peak | 2749 | 849 / 805 | 549.45 | 18 / 19 / 4 | 440 / 2327 | 0 / 0 | 372.86 |
| 10× mixed peak 1 | 9346 | 849 / 805 | 698.21 | 17 / 18 / 5 | 595 / 2420 | 0 / 0 | 455.82 |
| 10× mixed peak 2 | 9346 | 849 / 805 | 692.73 | 18 / 19 / 4 | 616 / 2418 | 0 / 0 | 402.92 |
| 10× mixed peak 3 | 9346 | 849 / 805 | 717.04 | 18 / 19 / 4 | 613 / 2414 | 0 / 0 | 404.89 |

## Root reruns on a shared CPU set

**Verified on WSL2 · method change.** Per-service CPU quotas without a shared CPU set throttled PostgreSQL in short bursts while other services sat idle, which a 2 vCPU host does not do. From `c441b3e` every measured service, the backup repository and the load ingress share one 2-CPU set (`KUFANG_M6_CPUSET`, default `4,5`). The hard quotas and the 3,072 MiB envelope stay in place: database 384 MiB / 0.75, app 1,312 MiB / 0.875, worker 992 MiB / 0.25, scheduler 256 MiB / 0.125 and backup repository 128 MiB / 0.25. The observer fails a sample whose inspected CPU set differs. Results from this method are not directly comparable with the quota-only rows above, which remain the gating 10× medians. [Caps and CPU set](../scripts/m6/load/stack.py) · [Observer check](../scripts/m6/load/measure.py)

| Verified root peak at `c441b3e` | Current p95 / p99 (s) | Historical p95 / p99 (s) | Ordinary p95 / p99 (s) | Upload p95 / p99 (s) | CSV enqueue p95 / p99 (s) |
| --- | ---: | ---: | ---: | ---: | ---: |
| 10× checkpoint-only peak (gating) | 0.160 / 0.312 | 0.161 / 0.225 | 0.368 / 0.946 | 0.451 / 0.451 | 0.151 / 0.151 |
| 10× differential pair, control | 0.114 / 0.181 | 0.115 / 0.165 | 0.166 / 0.280 | 0.320 / 0.321 | 0.235 / 0.235 |
| 10× differential pair, with backup | 0.141 / 0.195 | 0.116 / 0.252 | 0.199 / 0.390 | 0.336 / 0.405 | 0.554 / 0.554 |

**Verified correctness and recovery proof.** Each of the three samples completed 2,160/2,160 main offers in the window with zero upload retries, zero machine or unplanned errors and a drained queue (51.1–53.6 s). Each reconciled 9,346 holdings, 849 receipts, 783 events, 2,997 stock legs, 260 loan legs, 86 open loan allocations and 805 worker intents, and passed the revoked-scope challenge. Bulk maxima were 4.045, 2.267 and 3.609 s. CSV durable maxima were 7.99, 12.01 and 7.20 s, and image maxima 33.31, 34.89 and 28.42 s. The checkpoint held writers for 0 ms and verified three WAL segments and 14 encrypted media entries. The differential `20261207-065239F_20261207-065323D` verified inside the peak with two WAL segments and 29 media entries and a 0 ms writer hold. Memory peaked at 808.29, 794.51 and 822.82 MiB with zero OOM events, deadlocks or observation errors. [Backup proof check](../scripts/m6/load/measure.py)

**Verified worker OOM proof at `45eff9d`.** The release drill killed the worker under a 320 MiB limit with zero swap after the derivative became durable and before the first blob write. The worker exited with signal 9 and one OOM kill. The lease expired, a replacement token claimed the job on try 2, and exactly one durable effect and one published derivative resulted. The drill took 78.00 s. [Release drill](../scripts/m6/release/run.py)

**Verified 100× characterization at `45eff9d` (quota-only method, 3,072 MiB).** The mixed peak completed 1,585/2,160 main offers in the window. Current p95/p99 was 58.389/60.056 s, historical 58.614/59.429 s and ordinary 60.396/111.413 s. PostgreSQL throttled in 2,173/2,996 CPU periods and the worker in 2,561/2,951. Uploads made 44 retries after 55 `RETRYABLE` responses. Eleven uploads exhausted the four-attempt budget and were refused with no partial effect: eleven receipt identities were absent and none extra. The queue still held work at the 120.196 s drain. Memory peaked at 1,224.21 MiB with zero OOM events. D-075 classifies these refusals. [D-075](../docs/project/DECISIONS.md) · [Upload retry](resources/js/upload.ts)

**Verified focused checks.** At `c441b3e` the production-test browser run of `m4-media.spec.ts` passed 12 cases. Static analysis then found 14 errors in two files. After the fix, Pint passed 240 files, Larastan level 6 reported no errors in two runs, and the ops status and worker loop tests passed 5 cases with 99 assertions. With an empty analysis cache, Larastan crashed at its 512 MiB PHP limit in two of two runs and passed at 640 MiB and 1 GiB. `kufang/run check` now uses a 1 GiB limit in a 1,280 MiB tool container and passed from an empty cache and again warm. [Worker command](app/Console/Commands/WorkerOnceCommand.php) · [Ops status tests](tests/Feature/OpsStatusTest.php)

## Final root measurements after the reviews

**Verified on WSL2 at `30536a1`.** Root ran these samples after the review fixes, with nothing else running. All load samples shared one 2-CPU set with the per-service quotas (D-075). The paired samples ran without the backup repository, so their service memory caps summed to 2,944 MiB. The checkpoint sample added the 128 MiB repository to reach 3,072 MiB. The paired samples used the `30536a1` harness, which gated deadlocks over the timed window only. The checkpoint sample used the `62494e3` harness, which also gated the post-drain delta. Both deltas were zero. The harness timed uploads from the scheduled offer (M6R-02) and gated on observer coverage, failed jobs in every topic, deadlock deltas and every latency class (M6R-06/07). Steady runs carried the D-076 CSV and image offers. `paired-capped-load --scale 1 --scale 10` took 2,381.80 s, `checkpoint-only-peak` 502.18 s and the recovery drill 179.41 s. [Commands](../scripts/m6/load/README.md) · [D-076](../docs/project/DECISIONS.md)

| Verified sample | Current p95 / p99 (s) | Historical p95 / p99 (s) | Ordinary p95 / p99 (s) | Upload p95 / p99 (s) | CSV enqueue p95 / p99 (s) | Main offers in window | Drain (s) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1× steady | 0.426 / 0.894 | 0.293 / 0.665 | 0.597 / 0.966 | 0.950 / 1.244 | 0.068 / 0.068 | 720/720 | 0.317 |
| 1× mixed peak | 0.114 / 0.177 | 0.121 / 0.192 | 0.160 / 0.277 | 0.204 / 0.315 | 0.197 / 0.197 | 2,160/2,160 | 46.580 |
| 10× steady | 0.115 / 0.188 | 0.073 / 0.188 | 0.137 / 0.237 | 0.086 / 0.164 | 0.139 / 0.139 | 720/720 | 0.279 |
| 10× mixed peak 1 | 0.118 / 0.183 | 0.165 / 0.242 | 0.182 / 0.485 | 0.290 / 0.449 | 0.181 / 0.181 | 2,160/2,160 | 51.356 |
| 10× mixed peak 2 | 0.215 / **2.136** | 0.234 / 1.972 | 0.454 / 3.109 | 0.389 / 0.389 | 0.224 / 0.224 | 2,158/2,160 | 57.413 |
| 10× mixed peak 3 | 0.127 / 0.184 | 0.149 / 0.223 | 0.183 / 0.359 | 0.368 / 0.552 | 0.237 / 0.237 | 2,159/2,160 | 53.798 |
| **10× median (gating)** | 0.127 / 0.184 | 0.165 / 0.242 | 0.183 / 0.485 | 0.368 / 0.449 | 0.224 / 0.224 | | |
| 10× checkpoint-only peak (gating) | 0.167 / 0.394 | 0.164 / 0.303 | 0.508 / 0.890 | 0.574 / 0.667 | 0.232 / 0.232 | 2,160/2,160 | 52.769 |
| D-073 limits | 1 / 2 | 2 / 4 | 2 / 4 | 3 / 6 | 3 / 6 | ≥95% | ≤120 |

**Verified evaluation.** Every sample passed its gate. 10× peak 2 had a current-read p99 of 2.136 s, above the 2 s single-run limit. D-074 judges 10× on the median of three, which is 0.184 s. Every sample had zero upload retries, zero machine or unplanned errors, zero failed jobs, zero deadlocks and zero OOM events, and every sample met the 90% observer coverage gate. The 1× steady sample recorded 175 of 181 expected samples and 10× peak 2 recorded 236 of 238. Bulk maxima at the peaks were 1.98–3.96 s, against the 20 s limit. CSV and image durable maxima were at most 10.23 s and 33.06 s, against 120 s. [Gate rules](../scripts/m6/load/measure.py)

**Verified correctness.** The 1× steady sample reconciled 749 holdings and 306 worker intents. The 10× steady sample reconciled 7,346 holdings and 306 intents. Each mixed and checkpoint peak reconciled 2,749 (1×) or 9,346 (10×) holdings, 849 receipts, 783 events, 2,997 stock legs, 260 loan legs, 86 open loan allocations and 811 worker intents, and passed the revoked-scope challenge. The checkpoint held writers for 0 ms and verified three contiguous WAL segments and 12 encrypted media entries inside the peak. Memory peaked at 798.27 MiB, in the checkpoint run. [Reconciliation](../scripts/m6/load/workload.py)

**Verified recovery drill.** `decisive-release-transition-and-physical-restore` passed with the exact-tuple reconciliation (M6R-05). The checkpoint used equivalent capture with a 0 ms barrier. The archive and media gap controls each failed and then recovered after repair: archive at 14.31 s and 20.26 s, media at 17.25 s and 17.80 s. The physical restore reconciled three retained events, one lost acknowledgement and one reissued event, and verified four private downloads. Measured RPO was 16.08 s and RTO 20.47 s, against 15 min and 2 h. [Drill](../scripts/m6/recovery/drill.py)

## R4-1 query plans

**Verified on WSL2 · INV-06, INV-10, INV-11, INV-15, INV-20, INV-24.** The first `paired-capped-load` 10× mixed peak used the `61fbe28` app and the `d4e19f5` harness at 2 vCPU / 3 GiB. Plan setup added 200,000 synthetic effective events and 400,000 signed legs with all holding keys and quantities unchanged. The collector ran the application queries under the runtime role. These are individual PostgreSQL execution times after load, excluding planning and HTTP, with warmed buffers. [Plan runner](../scripts/m6/load/run.py) · [Application queries](../scripts/m6/load/explain.php) · [R4-1 requirement](../docs/project/REVIEW_FINDINGS.md#L118)

| Verified plan | Actual root rows | Execution (ms) | Shared buffers hit / read |
| --- | ---: | ---: | ---: |
| Later-event existence check | 1 | 0.014 | 3 / 0 |
| Current holdings page | 51 | 0.366 | 369 / 0 |
| Selective lot expiry | 1 | 0.093 | 9 / 0 |
| Selective text mid-page | 51 | 0.548 | 423 / 0 |
| Scoped historical | 14 | 4.247 | 542 / 0 |
| Full-area historical | 51 | 0.655 | 657 / 0 |
| Loan allocation delta sums | 87 | 1.424 | 968 / 0 |

## Fresh-clone exit gate

**Verified on WSL2.** The exact `scripts/m-gate.sh all` invocation at `da09a8b`, with registry access disabled for this local exercise, exited 1. All three cold builds stopped at Debian package resolution. The offline layer-cache repeat at `6aa001c` reached the same missing dependency layer and also exited 1. The strict run completed offline shared-test discovery with 45 tests and ten database-only skips. Full cold-build and live advisory evidence remain open. [Gate script](../scripts/m-gate.sh)

## Source size

**Verified.** The starting integration candidate changed 158 files from the M4 staging baseline. Line deltas come from `git diff --numstat 76fb40e..b7c6f61`. The application tree at `d3129c5`, used for the physical restore, release transition and CSP runs, matches this candidate apart from `RESULTS.md`. The main contract, canonical schema and probes, and the prototypes have no diff against the M4 baseline. [M6 freeze](../docs/project/contracts/M6.md)

| Area | Changed files | Added lines | Removed lines |
| --- | ---: | ---: | ---: |
| Backend, schema and configuration | 35 | 1,507 | 347 |
| Frontend | 13 | 270 | 36 |
| Feature tests, fixtures and export benchmark | 12 | 485 | 55 |
| Browser specs and fixtures | 8 | 618 | 35 |
| Recovery tooling and release drills | 40 | 5,793 | 0 |
| Uploads client and tests | 11 | 548 | 64 |
| Runtime, deployment and dependency locks | 23 | 699 | 98 |
| Documentation and milestone records | 16 | 932 | 6 |
| Total | 158 | 10,852 | 641 |

## Outside this verification

**Verified scope.** Recovery used synthetic data and a local POSIX repository. The S3-compatible configuration was checked through Compose, with no endpoint exercise. The owner-selected off-host repository and host-loss recovery under REQ-OPS-03 remain open. The M6 upgrade, backup bootstrap, scratch restore and shared ingress routing on staging belong to root. The one-day cutover runbook is a draft with no live rehearsal in this milestone. [D-072](../docs/project/DECISIONS.md#L610) · [Staging deployment](../docs/ops/staging-deployment.md) · [Cutover draft](../docs/ops/cutover-runbook.md)

**Verified scope.** The accessibility run used Chromium with desktop and mobile viewports. The iPhone photo picker and closed-app Web Push on a physical phone remain outside the local run. Root owns the independent milestone and security reviews. [Accessibility procedure](../docs/ops/accessibility-validation.md) · [Project state](../docs/project/PROJECT_STATE.md) · [M6 brief](../docs/project/briefs/M6-orchestrator.md)

# Kufang M7 verification

**Verified scope.** M7 adds the operator shell, shared Nuxt UI tables and toolbars, authorized inventory and document lenses, detail pages, native workflow pickers and the dashboard. Browse extensions require the explicit operator profile. The four superseded browser lists redirect to the canonical operator lenses using the D-081 parameter allowlist. [M7 contract](../docs/project/contracts/M7.md) · [Browser routes](routes/web.php) · [Phase 4 integration](../docs/project/reports/M7-Phase-4.md)

## Gate timing and regression counts

**Verified for the gate implementation.** The old fresh-clone sequential gate at `fcd0af8` passed in 7,676.70 s. The parallel milestone gate passed in 1,385.44 s at `4537522`, 1,695.51 s and 1,672.14 s at `fb8a21e`, and 1,755.96 s at `4b8bc19`. Each parallel run recorded 474 hooks-on Pest tests with 15,816 assertions, three production tests with 20 assertions, 150 Playwright passes and four existing skips, 87 of 87 SQL probes and 45 of 45 shared database tests. The independent runner recorded 84 passes, zero failures and three deferred, with 5,146 allowed, 1,073 denied, 39,747 assertions, 14 retries and zero reconciliation failures. [Phase 0 gate measurements and commands](../docs/project/reports/M7-G.md)

**Verified for the operator implementation.** The Phase 3 PostgreSQL worker gate passed 60 selected cases with 2,854 assertions. The Phase 4 cutover and export worker gate passed 22 cases with 1,091 assertions. The cutover recheck plus the native document, scope, history and serial reads passed 36 cases with 2,345 assertions. The final M7 suite at `57d0be7` passed 53 PostgreSQL cases with 2,392 assertions. Pint, Larastan, Vue type checking and ESLint passed. The 16 focused browser cases passed across the initial run and the fixture-label recheck at `d510c05`. These suites overlap and their counts are reported separately. [Phase 3 verification](../docs/project/reports/M7-Phase-3.md#verification-on-wsl2) · [Final Phase 4 verification](../docs/project/reports/M7-Phase-4.md#m7ux4-polish)

**Verified pre-review regression rerun.** A fresh detached clone at `600212d` passed the full milestone gate in 1,644.34 seconds. Pest passed 528 native tests with 18,249 assertions and three production tests with 20 assertions. Playwright passed 178 with the same four skips, zero failures and zero flakes. All 87 SQL probes and 45 shared database tests passed. Independent runner parity was exact at 84 passed, zero failed and three deferred, with 5,146 allowed, 1,073 denied, 39,747 assertions, 14 retries and zero reconciliation failures. The report explains the count increases and records the three native shards and repaired browser cases. [Fresh-clone verification](../docs/project/reports/M7-Phase-4.md#pre-review-full-suite-regression-gate)

**Pending.** D-086 orders the cumulative author-independent review and its fixes before the final milestone gate. [D-086](../docs/project/DECISIONS.md#L844)

## Thumbnail performance

**Verified Phase 1 smoke.** The batched one-repeat run passed 560 total samples, including warmups, at `6c0447d`. At 1440×900 the median data request measured 127.5 ms for movements and 62.1 ms for loans, down from 1,291.8 ms and 369.3 ms respectively. The cover batch added exactly three SQL statements across all 18 view and page-size comparisons. [Smoke timings and fixture proof](../docs/project/reports/M7-Phase-1.md#one-repeat-performance-smoke) · [Performance contract](../docs/project/contracts/M7.md#thumbnail-performance-gate)

**Verified final protocol after M7UX4 at `4b1cf29`.** The production-test run completed three repeats, each with five warmups and 30 measured samples for all 16 viewport and scenario combinations. It recorded 1,440 timed samples and 240 warmups in **1,861.16 s** including fixture setup and cleanup. All timing distributions and hard checks passed, with zero failed samples and zero latency outliers. The table reports the median of the three nearest-rank p50s and p95s. [Fixture, command and controls](../docs/project/reports/M7-Phase-4.md#final-thumbnail-performance)

| Viewport | Scenario | Data p50 / p95 (ms) | View p50 / p95 (ms) | Thumbnail p50 / p95 (ms) |
| --- | --- | ---: | ---: | ---: |
| 1440×900 | stock | 61.1 / 64.2 | 396.8 / 412.9 | 579.3 / 645.8 |
| 1440×900 | locations | 69.4 / 73.5 | 514.3 / 547.0 | 594.7 / 645.0 |
| 1440×900 | expiry | 48.7 / 54.4 | 580.0 / 613.6 | 678.2 / 790.7 |
| 1440×900 | damage | 49.0 / 53.4 | 343.5 / 364.3 | 545.3 / 607.2 |
| 1440×900 | movements | 146.9 / 174.4 | 514.3 / 536.6 | 711.2 / 793.6 |
| 1440×900 | loans | 70.6 / 78.6 | 444.6 / 461.4 | 628.6 / 693.8 |
| 1440×900 | stock-search | 43.1 / 46.0 | 443.3 / 459.7 | 476.6 / 493.1 |
| 1440×900 | stock-page-two | 53.0 / 55.1 | 278.6 / 295.1 | 495.3 / 562.1 |
| 390×844 | stock | 61.0 / 65.0 | 389.8 / 404.9 | 495.5 / 562.0 |
| 390×844 | locations | 69.2 / 77.4 | 478.2 / 529.9 | 511.6 / 578.8 |
| 390×844 | expiry | 48.7 / 55.9 | 479.5 / 563.0 | 559.9 / 612.1 |
| 390×844 | damage | 48.5 / 52.6 | 333.2 / 376.4 | 461.7 / 494.1 |
| 390×844 | movements | 151.8 / 168.4 | 493.0 / 512.0 | 610.1 / 642.8 |
| 390×844 | loans | 70.1 / 75.4 | 410.3 / 428.9 | 511.6 / 558.7 |
| 390×844 | stock-search | 41.7 / 43.5 | 409.0 / 409.8 | 442.3 / 443.1 |
| 390×844 | stock-page-two | 63.5 / 118.1 | 263.1 / 313.1 | 295.0 / 345.6 |

**Verified resource and access checks.** Maximum raw result JSON was 49,078 bytes, maximum transferred thumbnail bytes per sample were 56,755, and maximum CLS was 0.03792 rounded up. All 18 view and limit comparisons added three cover statements. The same-digest hidden association and revoked URL returned 404, pending returned 409, and failed returned 404. [Accepted budgets](../docs/project/contracts/M7.md#thumbnail-performance-gate)

## Browser layout and accessibility

**Verified.** The final production-test matrix at `d510c05` indexed 157 PNGs at 1440×900 and 390×844 alongside 16 original references. It covered the rebuilt dashboard, editors and open pickers, administration and detail pages, movement and loan create actions, and the four stock densities in table, list and card. The indexed states recorded zero serious or critical axe findings, page overflows, JavaScript errors, unexpected request origins and interaction failures. [Capture evidence](../docs/project/reports/M7-Phase-4.md#m7ux4-polish)

## Source size

**Verified.** Physical changed lines from `git diff --numstat fcd0af8..d510c05 -- kufang scripts`, grouped by path and excluding this report. The main contract, M1–M6 contract addenda, frozen SQL probes and prototypes have no diff across that range. [Implementation and tooling](../docs/project/reports/M7-Phase-4.md)

| Area | Changed files | Added lines | Removed lines |
| --- | ---: | ---: | ---: |
| Application, routes and additive migrations | 61 | 3,699 | 310 |
| Frontend, styles and public assets | 122 | 7,705 | 1,739 |
| Pest cases and fixtures | 20 | 2,103 | 10 |
| Browser specs and fixtures | 20 | 1,410 | 228 |
| Verification and runtime tooling | 13 | 1,548 | 125 |
| Total | 236 | 16,465 | 2,412 |

# Kufang M8 verification

**Verified scope.** M8 integrates live navigation and historical cutoffs, account settings and date defaults, category management and uploads normalization, the warehouse hub, shared image viewing and overlay layering, dashboard full lists, and document captions. The frozen implementation baseline is `6176c8050b950f8d9ce2f51578984b572acfb2bf`. [M8 contracts](../docs/project/contracts/M8.md) · [Phase 0 freeze](../docs/project/DECISIONS.md#L963)

## Fresh-clone milestone gate

**Verified.** The clean clone of `integration/m8` at `98bf407a9d91aab722afc054ca3a2ca7cb6609c4` passed in 1,979.65 seconds on Ubuntu 24.04.4 LTS under WSL2 with Docker 29.8.1. Development, production-test and production used disposable loopback services. All owned containers, volumes, networks and image tags were removed. [Milestone gate and baseline checks](../scripts/m-gate.sh)

```sh
KUFANG_STACK=kufang2-m8-milestone-98bf407 flock /tmp/kufang2-m8-browser-suite.lock scripts/m-gate.sh milestone
```

| Check | Result | Wall time |
| --- | --- | ---: |
| Clean builds | Development, production-test and production passed | 303, 266 and 260 s |
| Pint, Larastan, Vue type checking and ESLint | Passed | 159 s |
| Dependency audit and license check | Passed | 12 s |
| Publication scan | Passed | 21 s |
| Pest development shard 1 | 221 tests, 6,271 assertions | 514 s |
| Pest development shard 2 | 183 tests, 8,128 assertions | 625 s |
| Pest development shard 3 | 257 tests, 7,753 assertions | 642 s |
| Pest native total | 661 tests, 22,152 assertions | Parallel |
| Production smoke and Pest | 3 tests, 20 assertions | 2 and 5 s |
| Production-test SQL probes | 87 of 87 passed | 17 s |
| Shared database tests | 45 of 45 passed | 3 s |
| Independent contract runner | 84 passed, 0 failed, 3 deferred | 848 s |
| Chromium Playwright | 248 passed, 4 existing skips, 0 failed, 0 flaky | 928 s |

**Verified.** Runner parity was exact with 5,146 allowed cases, 1,073 denied cases, 39,747 assertions, 14 retries and zero reconciliation failures. The prior gate at `6673593` stopped before its final browser report and exposed an unscoped saved-view status locator. On the fixed revision the saved-view case passed in both viewports. [Exact runner expectations](../scripts/m-gate.sh) · [Saved-view case](tests/browser/m7-saved-views.spec.ts)

## Gate after independent review fixes

**Verified.** The first independent review found two Major and three Minor issues. The fixes preserve unbounded item and activity drill-downs, retain the first sampled instant for dashboard date pagination, recognize the uncategorized scope after returning or refreshing, and prevent clipping of the selected Settings values at 200%. The regression cases reproduced both Major issues before the fixes. The focused rerun passed 11 PostgreSQL tests with 1,149 assertions and six Chromium cases covering both viewports. [Live navigation](tests/Feature/M8/LiveNavigationTest.php) · [Dashboard pagination](tests/Feature/M8/DashboardListsTest.php) · [Dashboard browser coverage](tests/browser/m8-dashboard-lists.spec.ts) · [Settings layout](tests/browser/m8-settings.spec.ts)

**Verified.** The clean clone at `5b49187321d49d299a0620b427f0614440b5d3d7` passed the full milestone gate in 1,906.97 seconds. The owner screenshot index was regenerated from this run. [Milestone gate](../scripts/m-gate.sh)

```sh
KUFANG_STACK=kufang2-m8-release-5b49187 flock /tmp/kufang2-m8-browser-suite.lock scripts/m-gate.sh milestone
```

| Check | Result | Wall time |
| --- | --- | ---: |
| Clean builds | Development, production-test and production passed | 299, 259 and 255 s |
| Pint, Larastan, Vue type checking and ESLint | Passed | 154 s |
| Dependency audit and license check | Passed | 10 s |
| Publication scan | Passed | 20 s |
| Pest development shard 1 | 221 tests, 6,269 assertions | 508 s |
| Pest development shard 2 | 184 tests, 8,153 assertions | 619 s |
| Pest development shard 3 | 257 tests, 7,766 assertions | 636 s |
| Pest native total | 662 tests, 22,188 assertions | Parallel |
| Production smoke and Pest | 3 tests, 20 assertions | 2 and 4 s |
| Production-test SQL probes | 87 of 87 passed | 9 s |
| Shared database tests | 45 of 45 passed | 3 s |
| Independent contract runner | Exact parity, 84 passed, 0 failed, 3 deferred | 716 s |
| Chromium Playwright | 248 passed, 4 existing skips, 0 failed, 0 flaky | 903 s |

**Verified by a fresh independent recheck.** Both Major findings were closed, as were the uncategorized scope and Settings clipping findings. The reviewer passed 59 targeted Pest cases with 1,932 assertions and 16 Chromium cases across the two viewports. Zero Blocker or Major findings remain.

**Verified Minor findings.** Bounded activity drill-down links retain their date bounds and suppress account defaults. Their URLs omit the explicit period marker specified by M8-02. Single-item document and dashboard loan viewers can fall back to 物品图片. The proposed item-name projection awaits root’s contract ruling. [Activity links](app/Domain/Reports/OperatorActivityDetail.php) · [Viewer captions](resources/js/components/reports/DashboardPreview.vue) · [M8 contract](../docs/project/contracts/M8.md)

**Verified.** The uploads-v2 suite passed 115 tests in 17.45 seconds with Ruff lint and format checks. A fresh PostgreSQL intake produced 15 categories including 14 top-level categories, three items, three rooms, two positive stock pairs and totals of 3 ea and 1.25 lb. The ERPNext root was absent. Reconciliation reported zero gaps and zero skips. Two exact envelope replays left 30 checked tables unchanged. [Rehearsal and command](../tools/uploads-v2/tests/test_m8_rehearsal.py)

**Verified.** The owner index contains 128 synthetic screenshots, 64 each at 1440 × 900 and 390 × 844. The matrix includes stock, item editor and catalog category pickers, both warehouse modes, all five text scales, date presets and both custom date modes. The named browser captures and accessibility matrix passed their serious and critical axe checks. [Category states](tests/browser/m8-categories.spec.ts) · [Warehouse states](tests/browser/m8-warehouse.spec.ts) · [Settings states](tests/browser/m8-settings.spec.ts) · [Accessibility matrix](tests/browser/m6-accessibility.spec.ts)

**Verification scope.** Chromium and simulated browser-install states were exercised locally. Physical-device installation and the staging reseed remain for the release process under D-098 and D-099. [Installation checks](tests/browser/m8-settings.spec.ts) · [Staging decisions](../docs/project/DECISIONS.md#L963)

## Existing test changes

- **Verified.** Dashboard and report assertions exercise live links without a sampled cutoff and compare totals on the same read. The former future-period rejection test now permits a full quarter and proves the read excludes events after the selected cutoff. [Native dashboard coverage](tests/Feature/M4Reports/ReportsTest.php) · [Operator dashboard coverage](tests/Feature/M7/OperatorDashboardTest.php)
- **Verified.** Settings and period tests cover percentage scales and shared account defaults across lenses, including separate accounts, explicit changes, and explicit clears. Navigation exercises the former Operations fragment leading to Settings. [Display preferences](tests/Feature/M7/DisplayPreferencesTest.php) · [Period presets](tests/browser/m7-period-presets.spec.ts) · [Navigation](tests/browser/m3-navigation.spec.ts)
- **Verified.** Category browser tests follow the shared picker and archive confirmation. PostgreSQL tests cover native deletion and reference guards. The saved-view browser test targets the save confirmation while the category rail announces an empty forest. [Administration](tests/browser/admin.spec.ts) · [Keyboard and accessibility](tests/browser/m6-accessibility.spec.ts) · [Saved views](tests/browser/m7-saved-views.spec.ts) · [Archive](tests/Feature/M8/CategoryArchiveTest.php)
- **Verified.** Warehouse tests follow the hub and check both room stock and subtree totals, scoped place structure, and commissioning discovery. [Warehouse test](tests/Feature/M8/WarehouseTest.php) · [Warehouse browser](tests/browser/m8-warehouse.spec.ts)
- **Verified.** Cover fixtures compare authorized association identifiers for each derivative state. Editor tests use the picker result buttons and retain selection, cancellation, and exact-item checks. Browser assertions use frozen captions and preserve the same interactions. PostgreSQL print tests check authorization, queued labels, and immutable canonical input. [Covers](tests/Feature/M7/OperatorCoversTest.php) · [Draft overlays](tests/browser/m7-draft-overlays.spec.ts) · [Print publishing](tests/Feature/M3DraftAuditPrint/PublishingTest.php) · [Wording](tests/browser/m8-wording.spec.ts)
- **Verified.** The snapshot test shares its synthetic fixture builder with the PostgreSQL rehearsal and uses a PNG accepted by the engine decoder. The browser endpoint validator accepts M8 disposable namespaces under the existing loopback and port checks. [Snapshot fixtures](../tools/uploads-v2/tests/test_snapshot.py) · [Browser endpoints](tests/browser/endpoints.ts)
