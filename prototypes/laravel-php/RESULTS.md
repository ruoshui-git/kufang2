# P3a S1 Laravel PHP results

## Reproduction

**Verified.** Run from `prototypes/laravel-php/` in a disposable checkout. The application binds host loopback port 8310 and PostgreSQL binds loopback port 8311. `./run probes` loads the same schema into a temporary database on the capped PostgreSQL service. The stack runs the exact [canonical schema](../../docs/project/contract/schema.sql) at initialization. The stack tests reset the stack's fixture rows. The shared verifier requires the fresh database created by the second Compose start. [Compose](compose.yml), [launcher](run), [fixtures](tests/InventoryTest.php).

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
./run contract
./run down
```

**Verified.** The launcher also supports `./run up`, which builds the image and starts Compose. GNU Make targets forward to the launcher. `BASE_URL`, `READ_DSN`, and `SEED_DSN` override the local shared-runner connections. Additional arguments pass through `./run contract` or `make contract CONTRACT_ARGS=...`. [Launcher](run), [Makefile](Makefile), [shared harness specification](../P3A-HARNESS.md).

## Stack and implementation

**Verified.** The worktree is based on harness commit `111a7aa` and implements the contract amendments through D-031 (`38a2ab6`, contract 1.0.10). Runtime uses PHP 8.5.13 with PDO PostgreSQL, Composer 2.11.3, Laravel 13.45.0, Brick Math 1.0.0 and PostgreSQL 18.7. The clean dependency solve installed 121 locked packages, including Pest 5.3.7, PHPUnit 13.4.7, Larastan 3.15.0, PHPStan 2.4.0 and Pint 1.32.3. The locked minimum is PHP 8.4.1. [Dockerfile](Dockerfile), [Composer manifest](composer.json), [Composer lock](composer.lock).

**Verified.** PHP runs four CLI server workers for the disposable HTTP tests. Writes use the restricted canonical application role and real PostgreSQL transactions. The fixture owner and reconciliation reader are separate logins. The application and build are capped at 768 MiB and one CPU. PostgreSQL is capped at 384 MiB and 0.75 CPU. [Compose](compose.yml), [roles](docker/roles.sql), [store](app/Store.php), [launcher](run).

**Verified.** Application PHP contains 3,087 physical lines across application, bootstrap, configuration, router and public entry files. The stack tests contain 899 physical lines. Counts include comments and blank lines and exclude SQL, Composer files, tooling and dependencies. Count with `wc -l app/*.php bootstrap/*.php config/*.php public/*.php routes/*.php` and `wc -l tests/*.php`.

## Verification

| Check | Result |
| --- | --- |
| Stack tests, WSL2 Linux x86-64 | **Verified.** 28 passed and 411 assertions on each of the cold and warm runs. The hooks-disabled HTTP smoke also passed 3 assertions. |
| Canonical PostgreSQL role and constraint probes | **Verified.** 87 passed, zero failed, comprising 24 allowed cases, 56 denials and 7 invariant assertions. |
| Dependency, formatting and static gates | **Verified.** 20 PHP syntax checks passed, including two Laravel-generated cache files. Pint passed on 18 PHP files. Larastan at PHPStan level 5 reported zero errors. Composer validation and platform checks passed. The audit reported zero known advisories. Gitleaks 8.24.3 found zero leaks in the staged changes. |
| Shared black-box oracle | **Verified.** Engine `11dfadb`, verifier `0a21780`. 40 passed, 0 failed, 3 planned later-phase skips, 1,201 allowed, 735 denied, 15,965 assertions, 1 injected retry and 0 reconciliation failures. |

**Verified.** Stack controls exercise D-021's actual count preview digest `30ca1e34774c376007778ec590efb48ba49a63b5a0e8774605e8193ecaf642ec`, the zero-delta boundary across two places, D-022's ordered validation and allowed same-place condition movement, D-023’s New York site-date floor and D-025’s exact opening evidence. Tests cover D-026 revision precedence, D-027 serial previews and rechecks, D-028 scan custody, D-029 active parties, D-030 submitted count indices, and D-031 settlement, damage and recovery outcomes. The fixtures also cover scoped reads and receipt replay, lot evidence and conversion, loan settlement and custody recovery, damaged-source inverses, commissioning, forced rollback, a genuine SQLSTATE 40001 retry, a 1,000-line write and deterministic PostgreSQL writer waits. The independent read-only SQL test compares physical and borrower projections, current serial positions and interval bounds. [Tests](tests/InventoryTest.php), [hooks](app/Harness.php), [ledger](app/Ledger.php), [wire parsing](app/Wire.php).

## Dev-loop measurements

| Measurement | Wall time | Max process RSS |
| --- | ---: | ---: |
| **Verified.** Cold Docker build, cached base images only | 53.16 s | 74,596 KiB across the two timed build commands |
| **Verified.** Warm Docker build, cached layers | 1.07 s | No build subprocesses ran |
| **Verified.** Cold Pest run, fresh volume | 10.78 s | 43,292 KiB |
| **Verified.** Warm Pest run, same volume | 11.58 s | 43,464 KiB |

**Verified.** The cold PDO extension command took 9.55 s and peaked at 66,704 KiB process RSS. Composer install took 6.92 s and peaked at 74,596 KiB. The build cgroup peaks were 419,000,320 bytes for the toolchain layer and 286,085,120 bytes for the dependency layer. The app and DB cgroup peaks across the stack tests and local validation gates were 413,077,504 bytes and 137,297,920 bytes respectively.

**Verified.** The cold build used `5464362` with `--no-cache` and already-local base images. The cached build and both test measurements used `11dfadb`. Warm build uses Docker's layer cache. GNU `time` times the client for build wall time, compilation and Composer inside the build container for their per-process peak RSS, and Pest in the application container for test wall time and peak RSS. Build cgroup `memory.peak` includes the process group and page cache. The cold test starts on a newly initialized volume. The warm test uses the same running stack and resets fixtures before execution. [Dockerfile](Dockerfile), [launcher](run), [tests](tests/InventoryTest.php).

## Unverified

- **Verified gap.** Benchmarks and query plans at the shared scale/depth fixtures, and runtime compatibility on PHP 8.4.1, have no local measurements here. The locked dependencies require PHP 8.4.1 or later. [P3a brief](../../docs/project/briefs/P3a-orchestrator.md), [Composer lock](composer.lock).
- **Verified scope.** Seeded sessions and direct grants drive P3a. Approval-mode requests return `APPROVAL_REQUIRED`. Password login, approval publication, private evidence bytes and background effects belong to P3b. WAL/media recovery and timed scale workloads belong to P3c. [P3a brief](../../docs/project/briefs/P3a-orchestrator.md), [posting](app/Posting.php), [access](app/Access.php).

# P3b S1 Laravel PHP results

**Verified.** S1 implements password login and operator reset, current-grant authorization, drafts and approvals, queued posting and CSV exports, private media and thumbnail delivery, and the shared Inertia pages. The prototype runs on PHP 8.5.13, Laravel 13.45.0 and PostgreSQL 18.7. All three profiles use nginx and PHP-FPM so upload admission applies to every run. Dev disables OPcache. Both production profiles use the same artifact with OPcache enabled and timestamp validation disabled. The optional shared client build is mounted the same way in each profile. [Contract v1.0.18](../../docs/project/CONTRACTS.md#L369), [D-040](../../docs/project/DECISIONS.md#L256), [Compose](compose.yml), [Dockerfile](Dockerfile), [nginx](docker/nginx.conf), [OPcache configuration](docker/fpm-opcache.ini).

## Framework and application work

| Area | Verified implementation |
| --- | --- |
| HTTP and database | Laravel supplies routing, request and response handling, the PostgreSQL query builder, parameter binding, transactions and row-lock helpers. The engine controls the canonical roles, transaction isolation, advisory guards, wire error order and whole-command retry semantics. [API routes](routes/api.php), [API](app/Api.php), [store](app/Store.php). |
| Authentication and write authorization | Laravel's Argon2id hasher supplies PHC encoding and password verification. Symfony's cookie class supplies serialization. The application owns the canonical SQL session digests, cookie rotation, CSRF and origin rules, the two locked attempt buckets, operator reset and the account/session guards kept through commit. [Session](app/Session.php), [access](app/Access.php), [operator entry](docker/console.php). |
| Draft and approval workflows | The application owns version checks, stored draft scope, approval basis, role decisions and receipts. Direct, approved and queued commands reuse the posting implementation and the canonical ledger. [Drafts](app/Drafts.php), [approvals](app/Approvals.php), [posting](app/Posting.php), [worker](app/Worker.php). |
| Jobs and media | The application uses the canonical outbox tables for claims, lease tokens, backoff and atomic effect publication. PHP GD supplies image decode, resize and encode. The application owns private file paths, durability order, content verification, scoped delivery and the CSV manifest. [Worker](app/Worker.php), [media](app/Media.php), [reports](app/Reports.php). |
| Inertia | Laravel supplies the page routes and response types. The application builds the Inertia v2 page object and escaped shell, checks asset versions, filters partial props and checks scope before returning private no-store responses. The same scoped read handles API and page data. [Page routes](routes/api.php), [page adapter](app/Pages.php), [API reads](app/Api.php). |

## Locked dependencies and size

**Verified.** Composer's lock contains 74 runtime packages and 47 dev packages. The runtime graph has 67 MIT-only packages, four BSD-3-Clause-only packages, one Apache-2.0 package and two packages with BSD-3-Clause and GPL license options (nette/schema and nette/utils). The dev graph adds 23 MIT and 24 BSD-3-Clause packages. Laravel, Brick Math, Pest, PHPUnit, Larastan and Pint are pinned by the unchanged P3a lock. `./run audit` validates the manifest and installed platform requirements, scans the locked graph and prints the license summary. [Composer manifest](composer.json), [lockfile](composer.lock), [launcher](run).

**Verified.** Physical application PHP grew from 3,186 lines at `dcca71c` to 4,852 (+1,666). Pest tests grew from 1,149 to 1,371 (+222). These counts include comments and blanks across tracked PHP source under app, bootstrap, config, docker, public and routes, and tracked PHP tests under tests. SQL, shell and dependencies are excluded. [Application](app/), [CLI entry](docker/console.php), [tests](tests/InventoryTest.php).

## Reproduce

**Verified.** On WSL2 x86-64, the engine wrapper uses capped disposable containers and loopback bindings. Run one profile at a time. Use `dev` with `KUFANG_P3A_TEST_HOOKS=1` and `production-test` for deterministic tests. Reset recreates the database and media before the independent runner. Unset `KUFANG_P3A_TEST_HOOKS` before running the `production` profile. The integrated launcher also mounts the shared build, runs Chromium and records separate browser artifacts. [Engine wrapper](run), [integrated gate](../p3b-gate.sh).

```sh
export P3B_PROFILE=dev KUFANG_P3A_TEST_HOOKS=1
./run build --no-cache
./run build
./run up
./run test
./run test
./run check
./run audit
./run probes
./run reset
./run contract --phase p3b --engine 'Laravel PHP 13.45.0' --report-dir ../../scratch/php-contract
./run down
```

## P3B-R1 changes

**Verified.** The R1 changes add 155 physical PHP application lines (4,852 → 5,007) and 465 physical PHP test lines (1,371 → 1,836), measured against `57952e6` with the same file selection as above. The original engine dependencies are locked at the same versions. The independent runner is from S0 at `af796eb`. [Application](app/), [Pest cases](tests/InventoryTest.php#L1410), [production cases](tests/ProductionProfileTest.php).

| Finding | Verified behavior |
| --- | --- |
| R1-01 and D-040 addendum | The shared optimized image starts as `production-test` with hooks. Production requires the flag to be absent and uses the real clock and ingress address. The test profile accepts valid IPv4 and IPv6 overrides and falls back on malformed values. [Launcher](run), [image entry point](docker/start), [login throttling](app/Session.php#L43). |
| R1-02 and R1-03 | Evidence requires direct `attach` on every affected place at direct posting, draft confirmation and queue execution. Draft updates check the existing draft's visibility before validating the new input against its kind. [Posting](app/Posting.php#L99), [update](app/Api.php#L88). |
| R1-04 | nginx admits one upload at a time with a 16 MiB limit and a five-second body-read inactivity timeout. PHP rejects oversized image dimensions from the header and permits one full GD decode across the web and worker processes. [Ingress](docker/nginx.conf#L21), [decoder](app/Media.php#L32). |
| R1-05 and R1-07 | Operator disable locks the account and sessions, advances the revision, removes sessions and audits the decision in one transaction. Enable advances the revision and audits. Duplicate evidence digests are rejected before required-byte validation using the submitted index. [Operator commands](docker/console.php#L27), [evidence](app/Media.php#L176). |
| R1-08 and CI-2 | Approval proposal shape checks run before scope lookup. Normal posting validation determines the applied time after place phase validation. Stage 5 recomputes the basis inside a rolled-back savepoint and rejects confirmed or superseded counts as stale. [Wire checks](app/Api.php#L139), [approval flow](app/Approvals.php#L58). |
| R1-10 | A child process uses a separate PostgreSQL connection to renew report and thumbnail leases during preparation. Renewal checks the lease token and publication keeps its own fence. Tests use a three-second lease, hold preparation beyond it and verify that a replacement token prevents publication. [Worker](app/Worker.php#L138), [lease tests](tests/InventoryTest.php#L1697). |
| D-041 | Count review uses the same principal-bound read on the API and Inertia routes. Preview and confirm receipts retain the creator identity, and approval reviewers continue using the approval route. [Routes](app/Api.php#L15), [scope](app/WriteScope.php#L128), [count tests](tests/InventoryTest.php#L1753). |

## R1 verification on WSL2 x86-64

**Verified.** The final runs used the independent S0 runner at `ab5475b`, contract 1.0.18, synthetic fixtures, and separate fresh PostgreSQL volumes. Both deterministic profiles passed Larastan, Pint, Composer validation and audit, and 87 of 87 canonical probes. Composer reported zero security advisories. [Launcher](run), [probe source](../../docs/project/contract/probes.sql).

| Profile | Stack up | Pest tests and wall time | Shared result and wall time |
| --- | ---: | --- | --- |
| `dev` | 18.14 s | 57 passed, 874 assertions, 78.01 s | 80 passed, 0 failed, 3 deferred, 39,283 assertions, 896.86 s |
| `production-test` | 40.97 s | 57 passed, 874 assertions, 54.61 s | 80 passed, 0 failed, 3 deferred, 39,283 assertions, 548.57 s |
| `production` | 9.94 s cached for shared smoke, 32.71 s rebuilt for final Pest | 2 passed, 17 assertions, 0.40 s | Startup refusal and HTTP smoke passed. HTTP recorded 126 assertions in 1.08 s. |

**Verified.** Each deterministic oracle run recorded 5,100 allowed and 1,050 denied checks, 14 retries, and zero reconciliation failures. Production rejected hook flags set to an empty string, `0` and `1`, with status 2 and no remaining containers. The production HTTP smoke checked login and posting on the real clock, ignored fault and source-address headers, and confirmed that expired sessions stayed expired. The browser and P3c recovery suites are separate from this worker run. [Shared production smoke](../shared/src/p3a/p3b_production.py), [gate commands](../p3b-gate.sh).

**Verified.** The initial dev oracle at `af796eb` found one fixture failure when an administrator tried to confirm a count created by another principal. D-041 clarified count ownership and S0 corrected the fixture. Both final oracle runs include the corrected test and the cross-account denial. The complete worker turn took about 60 minutes. Gitleaks 8.24.3 reported zero findings on the PHP diff, and the disposable application and database containers and their volumes were removed. [D-041](../../docs/project/DECISIONS.md#L277), [count binding tests](tests/InventoryTest.php#L1753).

**Verified R1 limit at `9cdea0a`.** nginx 1.22.1 applied the five-second timeout between body reads. A client that continuously supplies bytes can occupy the single upload slot past five seconds. The ingress test verifies expiration on a stalled read. [nginx body timeout](https://nginx.org/en/docs/http/ngx_http_core_module.html#client_body_timeout), [ingress test](tests/InventoryTest.php#L1529).

## P3B-R2 changes

**Verified.** The prototype uses contract 1.0.20 and the D-042 and D-043 rulings. Relative to R1 at `9cdea0a`, the application adds 99 physical PHP lines (5,007 → 5,106) and the native suite adds 304 (1,836 → 2,140). Composer dependencies are unchanged. [D-042](../../docs/project/DECISIONS.md#L283), [contract](../../docs/project/CONTRACTS.md#L374), [Pest tests](tests/InventoryTest.php).

| Finding | Verified implementation and coverage |
| --- | --- |
| R2-01 and CI-B | nginx admits one upload per observed client address and at most eight across the server. It retains a five-second idle timeout and imposes a 12-second deadline from the start of the body read. The native nginx body reader runs on the request's entry thread. The Debian nginx Lua module 0.10.23 runs a request-scoped timer that aborts the request even when bytes keep arriving. Bodies are buffered before FPM, up to 16 MiB per upload. The timeout test keeps both fixed-length and chunked clients sending while a third address uploads. The ingress checks bare media type before size, and PHP validates the image header and pixel count before full decode. [nginx configuration](docker/nginx.conf), [body deadline](docker/upload-deadline.lua), [OpenResty request-body thread test](https://github.com/openresty/lua-nginx-module/blob/v0.10.23/t/094-uthread-exit.t), [media checks](app/Media.php#L20). |
| R2-02 and CI-A | Header syntax is checked before draft visibility. The write locks and reads its actor-scoped receipt before taking the draft guard. A removed draft with an exact owner receipt replays under the saved scope, even if it had been edited again before deletion. Pest checks the lock order at the receipt checkpoint, successful replay, changed or missing authorization, and owner opacity. [Receipt path](app/Api.php#L307), [draft visibility](app/Drafts.php#L22). |
| R2-03 | PostgreSQL generates the disposable operator password at database initialization and requires SCRAM for `php_operator`. Only the operator invocation receives that secret. The web role cannot update account enablement or password hashes or assume the operator or fixture-owner role. The host oracle retains loopback access through the bridge gateway, and the native fixture process uses a separate container with its own credentials. The lifecycle tests check the audit identity and password reset is exercised through the operator launcher by S0. [Database authentication](docker/database-auth.sh), [operator grants](docker/roles.sql), [launcher](run), [console](docker/console.php). |
| R2-04 | Report replay checks the saved query through the same explicit-filter visibility check used at submission, before comparing digests. The native test retains a visible second unit of the catalog item so the changed filter can succeed with a fresh key. The hidden serial still denies replay with the original key. [Report replay](app/Api.php#L375). |
| CI-C | Direct count confirmation distinguishes completed or superseded counts, changed scope revisions, and a mismatched digest. The allowed count confirmation and exact replay use the same original key. [Count validation](app/Workflows.php#L132). |
| CI-D | A deleted queued draft fails with `STALE_VERSION` and no effect, and the queue receipt supplies its owner's retained scope. Each successful claim increments one shared attempt counter. Handled failures schedule backoff; a reclaimed lease observes the same attempt budget, with lease duration counting toward the backoff floor. The worker marks an expired fifth claim terminal. Pest mixes handled failure and expired leases, checks the early retry denial, and verifies the absence of a published effect. [Claims](app/Worker.php#L50), [draft jobs](app/Worker.php#L365). |
| R2-08 | Both launch paths report `production refuses KUFANG_P3A_TEST_HOOKS` for a set flag. The wrapper refuses before resolving mounts or calling Docker. The refusal smoke checks the S0 diagnostic, and S0's negative-control unit test rejects a generic launcher failure. [Runner launch](run), [image entry point](docker/start), [production tests](tests/ProductionProfileTest.php). |
| D-043 | Item detail and explicit item filters accept effective global catalog read, current readable holdings or readable open loan origins. The catalog deny test distinguishes zero historical holdings from active stock and loans. The existing lot, unit and balance visibility paths keep their previous checks. [Item visibility](app/Access.php#L201), [filter dispatch](app/InventoryRead.php#L136), [native case](tests/InventoryTest.php#L2030). |

## R2 verification on WSL2 x86-64

**Verified.** Both deterministic profiles use the independent S0 runner at `7a3e984` with synthetic fixtures. Each uses a fresh PostgreSQL database for the full oracle. A focused dev rerun after D-043 passed all 10 selected S0 cases and 1,412 assertions, including the original serial-filter fixture. The S0 verifier's 10 offline tests passed. The three deferred oracle cases cover paired load, timed peak traffic with backup, and the release transition with physical restore. They belong to P3c. [R2 runner](../shared/src/p3a/__main__.py), [serial-filter fixture](../shared/src/p3a/p3b_delivery.py), [refusal checks](../shared/src/p3a/p3b_production.py).

| Profile | Stack up | Pest tests and wall time | Shared result and wall time |
| --- | ---: | --- | --- |
| `dev` | 39.41 s for native verification, 14.00 s for the final oracle stack | 65 passed, 1,010 assertions, 92.28 s | 84 passed, 0 failed, 3 deferred, 39,747 assertions, 860.89 s |
| `production-test` | 40.70 s | 65 passed, 1,010 assertions, 60.80 s | 84 passed, 0 failed, 3 deferred, 39,747 assertions, 489.78 s |
| `production` | 9.71 s | 3 passed, 19 assertions, 0.45 s | Refusal and hooks-off HTTP smoke passed, with 126 HTTP assertions in 1.04 s |

**Verified.** Larastan, Pint, Composer validation and audit, and all 87 canonical probes passed in both deterministic profiles. Composer reported zero advisories. FPM reported OPcache enabled and timestamp validation disabled in `production-test` and `production`. Gitleaks 8.24.3 reported no findings in the PHP diff. Browser automation and the separate physical recovery suite remain outside the worker verification. [Engine wrapper](run), [schema probes](../../docs/project/contract/probes.sql), [OPcache configuration](docker/fpm-opcache.ini).

**Verified.** Each full oracle recorded 5,146 allowed and 1,073 denied checks, 14 retries, and zero reconciliation failures. The first dev oracle completed its cases and wrote the same totals, then the wrapper exited with a parse error after being edited in place during the run. The launcher now replaces itself with the oracle process. The fresh dev rerun with that launcher exited successfully. The production refusal check found the required diagnostic with no running stack, and the hooks-off HTTP check recorded five allowed and 14 denied checks. The round took about 64 minutes through verification and teardown. The disposable application and database containers, their volumes, and the stack network were removed. [Engine wrapper](run), [production smoke](../shared/src/p3a/p3b_production.py).
