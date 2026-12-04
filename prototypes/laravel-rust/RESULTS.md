# P3a Laravel Rust results

**Verified.** S2 implements the inventory prototype under `prototypes/laravel-rust/`. The application uses Laravel Rust **0.2.0**, Rust **1.100.1**, SQLx **0.9.0** and PostgreSQL **18.7**. The committed dependency graph is in [Cargo.lock](Cargo.lock). Builds ran on x86-64 WSL2 with Clippy 0.1.100, rustfmt 1.11.0 and sccache 0.4.0-pre.6. The compile container was capped at 2 CPUs and 2,800 MiB. The app and database were capped at 192 MiB and 384 MiB. [Cargo.toml](Cargo.toml), [Dockerfile](Dockerfile), [compose.yaml](compose.yaml).

**Verified.** The frozen SQL was mounted directly into PostgreSQL. Its SHA-256 is `32fbe095c2113f67017bf2ebf3df7561d400700bedbcab589bb5d5d449b5070b`, identical at the harness base and at the contract v1.0.10 amendment. The app sets the canonical runtime role on each connection. Test setup and reconciliation have separate logins. [Canonical schema](../../docs/project/contract/schema.sql), [roles](scripts/roles.sh), [connection setup](src/db.rs).

## Coverage

- **Verified.** INV-01–07, 10, 12–14, 20 and 22. Atomic receipt, issue, transfer, checkout, settlement, damage, repair, correction and recovery writes retain individual signed legs. Guarded validation checks gross stock, effective prefixes, damage portions, loan obligations, and tagged custody. SQL rebuilds the serial presence spans from effective order. [Posting service](src/ledger.rs), [corrections and recovery](src/corrections.rs).
- **Verified.** INV-08–11 and the commissioning portion of INV-21. Count preview retains effective zero rows, preserves submitted error pointers and produces the D-021 review digest. Count confirmation rechecks the retained scope, revisions and serial custody. Commissioning retains positive before and target rows and supports versioned go-live. [Count and room workflows](src/workflows.rs), [stack checks](tests/stack.py).
- **Verified.** INV-06, 11, 15, 18 and 20. The API resolves submitted and stored receipt targets independently, enforces scoped document reads, filters scan candidates before ambiguity, and provides authenticated cursor pagination, history and loss reads. Test hooks cover advisory barriers, a lost acknowledgement, rollback and retry. [HTTP transaction](src/http.rs), [authorization and hooks](src/db.rs), [reads](src/reads.rs).
- **Verified.** The stack tests cover the root amendments through D-031, including room-phase and stale-version precedence, literal site-date cutoff, no serial relocation by count, current-custody scan visibility, deactivated borrowers, and exact settlement and damaged-source denial fields. [Wire normalization](src/wire.rs), [stack cases](tests/stack.py).

## Checks on WSL2

| Command | Result |
| --- | --- |
| `./scripts/run.sh unit` | **Verified.** 5 passed, 0 failed. 93 explicit assertions across 26 request digests, date and instant validation, decimal syntax and cursor goldens. |
| `./scripts/run.sh stack` | **Verified.** 15 groups, 439 assertions, 126 allowed HTTP outcomes, 86 denied, and 6 independent SQL assertions. |
| `./scripts/run.sh probes` | **Verified.** 87/87 canonical SQL probes passed. 24 allowed, 56 denied and 7 assertions. |
| Shared `uv run --locked --project prototypes/shared python -m p3a contract` | **Verified.** 40 passed, 0 failed, 3 phase skips. 1,201 allowed, 735 denied, 15,965 assertions, 1 retry and 0 reconciliation failures. |
| `./scripts/run.sh lint` | **Verified.** Clippy with warnings denied and rustfmt passed. ShellCheck 0.10.0, Ruff 0.14.10 check and format check, and Gitleaks 8.24.3 also passed. |
| `./scripts/run.sh audit` | **Verified.** Cargo Audit 0.22.1 returned 1 vulnerability and 3 warnings across 417 locked dependencies. See below. |

**Verified.** The engine verification used commit `ba659fa3d354a719499b8cdb3a8fea0a75d6a2b2`. The shared runner used a fresh database and commit `0a217800244d8dc901e6fa8f2186b09fd475f211` from `integration/p3a`. The `./scripts/run.sh contract` wrapper invoked the shared CLI using loopback DSNs. The three declared skips cover media and WAL recovery, draft/report/private-file branches, and the approval/upload/draft/report HTTP vectors. These belong to P3b or P3c. The P3a gate hashes the relevant frozen vectors offline. [Shared harness](../P3A-HARNESS.md), [command wrapper](scripts/run.sh).

**Verified.** Cargo Audit flagged [RUSTSEC-2026-0459](https://rustsec.org/advisories/RUSTSEC-2026-0459) for `libsqlite3-sys` 0.37.0 in the lockfile. `cargo tree --locked --target x86_64-unknown-linux-gnu -e normal,build -i libsqlite3-sys` reported no dependent package in the compiled PostgreSQL graph. The other findings were maintenance warnings for [chrono](https://rustsec.org/advisories/RUSTSEC-2026-0543) and [chrono-tz](https://rustsec.org/advisories/RUSTSEC-2026-0555), and the [Tokio AsyncFd warning](https://rustsec.org/advisories/RUSTSEC-2026-0386). [Dependency lock](Cargo.lock).

## Build and test timings

**Verified.** `./scripts/run.sh timings` used an empty Cargo target directory with downloaded dependencies. It turned off the compiler result cache for these measurements and kept that target for the warm passes. GNU `time -v` supplied wall time and maximum resident set size for each command. The first test invocation built the test executable using the dependencies built by the preceding build. The shared correctness run overlapped the cold build. The HTTP test client reports its own peak RSS with `getrusage` and measures elapsed time with a monotonic clock. This client measurement covers the scenario run after fixture setup. [Timing script](scripts/timings.sh), [stack driver](tests/stack.py).

| Operation | Wall time (s) | Peak RSS (KiB) |
| --- | ---: | ---: |
| Cold build, downloaded dependencies | 144.00 | 887,588 |
| Warm unchanged build | 0.74 | 86,988 |
| First unit test run after build | 3.62 | 601,800 |
| Warm unit test rerun | 0.29 | 87,376 |
| HTTP stack scenarios, client process | 3.969 | 32,112 |

**Verified.** Physical line counts, including blank lines and comments, are 5,307 lines of application Rust, 172 lines of Rust unit tests, 1,371 lines of Python stack tests and 103 lines of stack SQL fixture and reconciliation checks. These counts exclude the Cargo lockfile and infrastructure scripts. [Rust source](src), [stack tests](tests).

**Verified.** P3b password login, approval execution, media publication and queued work, and P3c scaled query plans, benchmarking and recovery remain outside this verification. The results here use synthetic fixtures. [Phase gates](../../docs/project/CONTRACTS.md#5-p3-phase-gates-and-deliverables).

# P3b Laravel Rust results

**Verified.** S2 uses frozen contract v1.0.16 for password login and operator reset, current-scope pages and API, optimistic drafts, signed approvals, private originals and thumbnails, and queued CSV reports. The dev executable uses the default Cargo profile. The production-mode executable uses `cargo build --release` with the same canonical SQL and PostgreSQL 18.7. Both run on the disposable loopback stack. [Frozen contract](../../docs/project/CONTRACTS.md), [profiles and commands](scripts/run.sh), [container limits](compose.yaml).

## Framework and application work

| Area | Verified implementation |
| --- | --- |
| HTTP and Inertia | Laravel Rust registers and serves routes. Its packaged `inertia` feature, enabled in the crate's defaults and selected explicitly here, supplies the page object, partial-prop filtering, version response and history controls. The application defines the page root, asset paths, version source and authorization middleware. The shared client pins Inertia v2, so the root view emits the adapter's serialized page in an escaped data-page attribute. That middleware runs before the adapter's version handling and uses the same scoped read service as the API. [Laravel Rust 0.2.0 Inertia guide](https://docs.rs/crate/laravel-rust/0.2.0/source/docs/inertia.md), [adapter protocol](https://docs.rs/crate/inertia-laravel-rust/0.1.1/source/src/protocol.rs), [page implementation](src/pages.rs). |
| Authentication and operation guards | Laravel Rust 0.2.0 supplies a bcrypt hashing API. The application uses RustCrypto Argon2id and OS-generated entropy for the required PHC format and token digests. It owns the SQL-backed minute buckets, origin and CSRF checks, account/session guards, grant revision handling and the hidden operator reset transaction. [Laravel Rust 0.2.0 hashing guide](https://docs.rs/crate/laravel-rust/0.2.0/source/docs/hashing.md), [authentication](src/auth.rs), [guards](src/db.rs). |
| Business workflows | The application uses SQLx bindings and explicit transactions against the frozen SQL. It owns the canonical workflow inputs and receipts, guarded posting plans, approval basis and draft versions. Direct, reviewed and queued posting all use the inventory posting plan. [HTTP commands](src/http.rs), [posting plan](src/ledger.rs), [drafts](src/drafts.rs), [approvals](src/approvals.rs). |
| Jobs and files | Laravel Rust 0.2.0 provides a queue worker and extensible queue drivers. The prototype's application-owned outbox performs the PostgreSQL claim, lease, fence, retry and publication so the effects can commit together. The application owns the filesystem durability order, media checksum checks, scope checks and CSV; the image crate supplies PNG/JPEG decode and encode and the resize routine. [Laravel Rust 0.2.0 queue guide](https://docs.rs/crate/laravel-rust/0.2.0/source/docs/queues.md), [worker](src/worker.rs), [private media](src/media.rs), [reports](src/reports.rs). |

## Dependency evidence

**Verified.** The locked x86-64 Linux normal/build graph comprises 369 dependencies. `./scripts/run.sh licenses` reproduces the entire license expression histogram and direct dependency list from Cargo metadata. The P3b dependencies include Laravel Rust 0.2.0 and its Inertia adapter (MIT), Argon2 0.5.3 and image 0.25.10 (MIT or Apache-2.0), and rpassword 7.5.5 (Apache-2.0). The sole CDLA-Permissive-2.0 package is webpki-roots 1.0.12. [Cargo.lock](Cargo.lock), [license summary](scripts/licenses.py).

**Verified.** Cargo Audit 0.22.1 scanned 440 locked dependencies with 1,597 advisories and returned one vulnerability and three warnings in the complete lockfile scan. `cargo tree --locked --offline --target x86_64-unknown-linux-gnu -e normal,build -i libsqlite3-sys` returned an empty tree. The lockfile finding is in the optional SQLite graph. The audit command prints the complete scan and then rechecks with that one advisory excluded only when Cargo confirms the PostgreSQL build graph excludes SQLite. Both profiles passed that recheck with three warnings. The maintenance warnings cover chrono and chrono-tz, and RustSec reports an I/O-safety warning for the locked Tokio version. [SQLite advisory](https://rustsec.org/advisories/RUSTSEC-2026-0459), [chrono advisory](https://rustsec.org/advisories/RUSTSEC-2026-0543), [chrono-tz advisory](https://rustsec.org/advisories/RUSTSEC-2026-0555), [Tokio advisory](https://rustsec.org/advisories/RUSTSEC-2026-0386).

## Developer-loop measurements

**Verified.** The same WSL2 installation ran both profiles. Physical application Rust excluding test modules grew from 5,406 to 8,615 lines (+3,209). Rust unit tests grew from 172 to 228 lines (+56), and the native Python/SQL stack fixtures and checks grew from 2,005 to 2,086 lines (+81). Counts include comments and blank lines and use the P3b base `dcca71c`. The compiler container was capped at 2 CPUs and 2,800 MiB. The app and database were capped at 640 and 384 MiB. [Source](src), [native tests](tests), [Compose](compose.yaml).

| Observed command or operation | Wall time | Peak RSS |
| --- | ---: | ---: |
| Initial dev Cargo build | 139 s | Unmeasured inside container |
| Dev rebuild of the app after source changes | 7.05 s | 744,972 KiB |
| Cold release Cargo build with downloaded dependencies and no compiler-result cache | 506.21 s | 956,996 KiB |
| Release rebuild of the app after source changes | 41.43 s | 930,208 KiB |
| Warm unchanged dev build | 0.25 s | 90,704 KiB |
| Warm unchanged release build | 0.37 s | 90,468 KiB |
| Dev unit tests with dependencies already built | 5.24 s | 698,416 KiB |
| Release unit tests with dependencies already built | 13.17 s | 776,608 KiB |
| Warm dev unit test rerun | 0.24 s | 90,648 KiB |
| Warm release unit test rerun | 0.25 s | 90,584 KiB |
| Dev native HTTP scenarios | 8.217 s | 34,184 KiB (test client) |
| Release native HTTP scenarios | 6.292 s | 34,684 KiB (test client) |

**Verified.** The reproducible timing command is `P3B_PROFILE=dev ./scripts/run.sh timings` or `P3B_PROFILE=production ./scripts/run.sh timings`. Each profile uses separate empty targets for its cold build and cold Rust test, reuses each target for the corresponding warm invocation, and records GNU `time -v` wall time and RSS. The measurements above are correctness and developer-loop observations. Rust build and unit timings were measured before the final provenance validation test was added. [Timing script](scripts/timings.sh).

## Native gates

| WSL2 command | Dev | Production |
| --- | --- | --- |
| `./scripts/run.sh test` | 8 Rust tests, 23 HTTP groups, 676 assertions, 181 allowed HTTP outcomes, 127 denied HTTP outcomes, 6 SQL reconciliation assertions | Same counts |
| `./scripts/run.sh probes` | 87 passed, 0 failed (24 allowed, 56 denied, 7 assertions) | Same counts |
| `./scripts/run.sh check` | rustfmt and Clippy passed | rustfmt and Clippy passed |
| Shared-client HTTP smoke | Initial v2 bootstrap, version, JS and CSS matched the S4 build | Same checks |

**Verified.** The S4 bundle came from `94abadd` and was built over its locked dependencies using pnpm 12.18.0. The engine served the same built files under both profiles. Production enables Laravel's host validation. Compose configures both the framework URL and the session origin from the same loopback address, and the native test client connects through the app's network namespace. The asset smoke checked HTTP responses. [Client build](../client/README.md), [upstream host middleware](https://docs.rs/crate/laravel-rust-http/0.2.0/source/src/http/middleware/hosts.rs), [Compose](compose.yaml), [native page tests](tests/stack.py).

## Independent contract verification

**Verified.** Both profiles ran S0 commit `084c3c3` against canonical PostgreSQL 18.7. The P3a and P3b case sets ran on separate fresh disposable databases.

| Profile and case set | Passed | Failed | Allowed | Denied | Assertions | Retries | Reconciliation failures | Case wall time |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Dev, retained P3a | 53 | 0 | 4,615 | 795 | 34,162 | 5 | 0 | 177.33 s |
| Dev, P3b | 17 | 0 | 370 | 184 | 3,887 | 9 | 0 | 79.57 s |
| Production, retained P3a | 53 | 0 | 4,615 | 795 | 34,162 | 5 | 0 | 142.18 s |
| Production, P3b | 17 | 0 | 370 | 184 | 3,887 | 9 | 0 | 57.06 s |

**Verified.** The P3b checks cover auth and revocation lock orders, approval and matching-count cases, queued drafts and reclaimed leases, upload validation and expiry, private originals and derivatives, report snapshot scope, concurrent exports, and precommit/after-commit recovery smoke. The final release API also rejected a provenance-only approval with 422 `INVALID_FIELD` at `/input/correction/mode`. [S0 cases at 084c3c3](https://github.com/ruoshui-git/kufang2/blob/084c3c3/prototypes/shared/src/p3a/__main__.py), [wire validation](src/wire.rs).

**Verified.** The combined invocation at S0 commit `084c3c3` still has one fixture dependency. The earlier closest-grant case leaves a global direct read grant on `a-viewer`. The later terminal-thumbnail test reuses that account as its out-of-scope reader. The synthetic database showed the global grant and no grant in the attachment's B ancestry. The API served that authorized reader bytes, and the test expected a 404 JSON envelope. The isolated P3b invocation exercised the out-of-scope denial from a fresh database. This finding was sent to the orchestrator. [Earlier grant fixture](https://github.com/ruoshui-git/kufang2/blob/084c3c3/prototypes/shared/src/p3a/domain.py#L501), [later thumbnail fixture](https://github.com/ruoshui-git/kufang2/blob/084c3c3/prototypes/shared/src/p3a/p3b_delivery.py#L579), [current parent policy](src/media.rs).

**Verified.** Three runner deferrals belong to P3c. The capped-load case measures the paired resource caps and query plans. The timed peak introduces the timed mixed workload and overlapping backup. The decisive release test covers V1/V2 handoff, a physical WAL/media watermark and measured RPO/RTO. S4 owns browser traces, and the orchestrator owns the separate physical recovery smoke in the integration gate. [Runner phase definitions](https://github.com/ruoshui-git/kufang2/blob/084c3c3/prototypes/shared/src/p3a/__main__.py#L121), [P3b brief](../../docs/project/briefs/P3b-orchestrator.md).

**Verified.** A separate release-profile check held an exclusive PostgreSQL lock on the synthetic holding table during report preparation. It observed a later lease deadline with the same token, one try and zero effects while blocked. Releasing the lock produced one done job and one committed effect. The disposable media helper returned exit 2 with hooks disabled. [Lease preparation and fencing](src/worker.rs), [test helper](scripts/run.sh).

# P3b review round R1

**Verified.** This round applies D-040 and its source-address addendum and D-041. Final verification uses frozen contract 1.0.18 and the independent S0 runner at `ab5475b`. The profiles are dev (debug), production-test (release with hooks), and production (the same release executable with hooks off). The verification used synthetic fixtures on x86-64 WSL2 and PostgreSQL 18.7. [Contract 1.0.18](../../docs/project/CONTRACTS.md#L369), [D-040](../../docs/project/DECISIONS.md#L256), [D-041](../../docs/project/DECISIONS.md#L277), [profile selection](scripts/run.sh#L10).

| Finding | Verified change and native regression test |
| --- | --- |
| R1-01 | The launcher and binary reject the presence of the hooks variable in production. Native tests cover unset, empty, `0` and `1`, and the hooks-off HTTP smoke covers a working login, ignored clock/fault/checkpoint headers and an expired session. [Profile guard](src/main.rs#L93), [native smoke](tests/p3b_r1.py#L779). |
| R1-03 | Draft updates validate the envelope, take the draft guard and check the stored draft's ownership and scope before parsing its kind-specific input. The test checks owner update and replay, identical hidden/removed/absent errors, and denial after revocation. [Draft update](src/drafts.rs#L121), [native test](tests/p3b_r1.py#L184). |
| R1-04 | An upload reserves a request slot and a byte budget before staging. The limits are four readers, 32 MiB reserved staging space, a five-second read deadline and one decoder. Stage 1 enforces 16 MiB and reads image dimensions before full decode with a 50 megapixel cap. An oversized declared body can consume at most the allowed prefix while the client is still sending. The native test covers valid media, malformed and oversize media, rejection before EOF, both admission limits, and timeout cleanup. [Upload admission and decoding](src/media.rs#L96), [native test](tests/p3b_r1.py#L272). |
| R1-05 | The operator commands advance the revision and audit both changes. Disable locks the account and its sessions before revoking them in the same transaction. The native test exercises the operator and denied DB role, old and new login sessions, and terminal failure of a queued job with the deleted session. [Operator transaction](src/auth.rs#L343), [native test](tests/p3b_r1.py#L377). |
| R1-06 | Report receipts retain the explicit filter references. Replay rechecks the recorded query and frozen leaves. The native test revokes read on the explicit room while preserving read on both frozen leaves, then checks 404 for an exact retry and for changed input under the same key. [Report scope](src/reports.rs#L72), [native test](tests/p3b_r1.py#L432). |
| R1-07 | The posting plan identifies the smallest submitted duplicate-digest index before testing file availability or inserting rows. Draft storage retains evidence submission order and draft responses and digests use canonical order. The test covers distinct bytes, multiple duplicates, duplicate precedence over expired bytes, and confirm/queue with duplicate draft evidence. [Evidence validation](src/media.rs#L382), [draft input](src/drafts.rs#L147), [native test](tests/p3b_r1.py#L329). |
| R1-09 | Report and thumbnail publication errors roll back and pass through fenced, bounded retry accounting. Queued drafts take evidence guards before the job fence. A PostgreSQL trigger fails the effect insert after publication statements to test rollback, recovery and exhaustion. A second test holds the evidence guard and proves the waiting worker has yet to lock the job row. [Publication and failure accounting](src/worker.rs#L264), [queued draft guards](src/drafts.rs#L421), [native tests](tests/p3b_r1.py#L468). |
| R1-11 and source-IP addendum | Login keys hash the normalized login. The tests advance both buckets with a long unknown login, exercise IPv4 and IPv6 source overrides, check malformed-header fallback and confirm production uses the trusted peer. [Throttle key and source](src/auth.rs#L79), [native test](tests/p3b_r1.py#L153), [production smoke](tests/p3b_r1.py#L779). |
| CI-2 and R1-08 | An unavailable pinned basis gives 409 `REVIEW_REQUIRED` with a null field. An already confirmed or superseded count gives 409 `STALE_VERSION` with a null field. The tests approve a restored basis and a pending count, exercise the failures, and check the exact 422 provenance pointer `/input/correction/mode`. [Approval stages](src/approvals.rs#L297), [native test](tests/p3b_r1.py#L695). |
| D-041 | The creator and current scope are checked before count read, confirm and replay. Preview and confirm receipts retain the count resource. The native test exercises owner access, scope revocation, fully privileged non-owner denial while the count guard is held, replay and legacy receipts. The approval test verifies that a distinct reviewer can approve without access to the direct count endpoint. [Count ownership](src/workflows.rs#L283), [direct confirmation](src/http.rs#L558), [native tests](tests/p3b_r1.py#L600). |

## Verification

**Verified.** The shared production refusal check passed with a clean Rust stack. The shared HTTP smoke passed with 5 allowed outcomes, 14 denied outcomes and 126 assertions. The additional native hooks-off smoke passed with 3 allowed outcomes, 2 denied outcomes and 12 assertions. Production and production-test mounted the identical release executable, SHA-256 `d4d5542add33d4fadd36ea8f7891fd4ee2ebcf089792746edb9999f0350da1ee`. [S0 smoke driver](../shared/src/p3a/p3b_production.py), [native hooks-off checks](tests/p3b_r1.py#L779).

**Verified.** Cargo Audit 0.22.1 checked 440 locked dependencies against 1,597 RustSec advisories. The complete lockfile scan reported the existing optional SQLite vulnerability and three warnings. The Linux x86-64 PostgreSQL normal/build graph contained no `libsqlite3-sys`. The graph-specific recheck passed with the same three warnings. [Cargo lockfile](Cargo.lock), [audit command](scripts/run.sh), [optional SQLite advisory](https://rustsec.org/advisories/RUSTSEC-2026-0459).

**Verified.** The compile container used 2 CPUs and a 2,800 MiB memory limit. The optimized D-040 build took 598.47 seconds with 933,532 KiB peak RSS from GNU `time`, 975,136 KiB maximum sampled `rustc` RSS, and a cgroup memory peak of 2,264,743,936 bytes. The D-040 debug rebuild took 13.61 seconds with 748,128 KiB peak RSS and a cgroup memory peak of 1,495,212,032 bytes. The final D-041 release rebuild took 61.83 seconds with 928,232 KiB peak RSS and a cgroup memory peak of 1,025,511,424 bytes. Rust builds ran sequentially. [Toolchain and caps](Dockerfile), [container limits](compose.yaml).

**Verified.** Dev and production-test passed the same native and PostgreSQL suites at engine revision `b8cd986`. The native Rust and HTTP tests ran through the engine wrapper. PostgreSQL probes, shared PostgreSQL tests and the full contract runner used separate fixture databases or resets. [Engine commands](scripts/run.sh), [native fixture and tests](tests), [independent case list](../shared/src/p3a/__main__.py).

| Check | Dev | Production-test |
| --- | --- | --- |
| `unit` | 10 passed, 0 failed | 10 passed, 0 failed |
| `check` | rustfmt and Clippy passed | rustfmt and Clippy passed |
| `stack`, retained HTTP suite | 23 groups, 676 assertions, 181 allowed, 127 denied | 23 groups, 676 assertions, 181 allowed, 127 denied |
| `stack`, R1 and D-041 HTTP suite | 10 groups, 207 assertions, 52 allowed, 47 denied | 10 groups, 207 assertions, 52 allowed, 47 denied |
| `stack`, PostgreSQL reconciliation | Two runs of six assertions | Two runs of six assertions |
| `probes`, canonical SQL | 87 passed, 0 failed | 87 passed, 0 failed |
| Shared PostgreSQL and offline suite | 45 passed, 0 failed | 45 passed, 0 failed |

**Verified.** The independent `contract --phase p3b` runner produced the following final results on fresh PostgreSQL databases. The three skips are the runner's P3c deferrals. [Runner and phase selection](../shared/src/p3a/__main__.py), [S0 runner revision](https://github.com/ruoshui-git/kufang2/tree/ab5475b/prototypes/shared).

| Profile | Passed | Failed | Deferred | Allowed | Denied | Assertions | Retries | Reconciliation failures | Wall time |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Dev | 80 | 0 | 3 | 5,100 | 1,050 | 39,283 | 14 | 0 | 431.47 s |
| Production-test | 80 | 0 | 3 | 5,100 | 1,050 | 39,283 | 14 | 0 | 314.14 s |

**Verified.** App cgroup memory peaked at 207,032,320 bytes in dev and 214,945,792 bytes in production-test during the independent runs. The final `down` returned zero and Docker listed no containers, volumes, or networks for the worker stack. The browser suite and physical PITR smoke were outside this worker run. [Container limits](compose.yaml), [cleanup command](scripts/run.sh).

# P3b review round R2

**Verified.** This round implements D-042 and D-043 and uses frozen contract 1.0.20 and the independent runner at `7a3e984`. The engine's release executable serves both optimized profiles. [Contract](../../docs/project/CONTRACTS.md#L374), [D-042](../../docs/project/DECISIONS.md#L283), [D-043](../../docs/project/DECISIONS.md#L288), [runner](../shared/src/p3a/__main__.py).

| Finding | Change and regression test |
| --- | --- |
| R2-05 | Ordinary, workflow and upload replays verify a live session just before returning the stored response. The hooks-off test first replays each operation successfully, then holds that request's receipt guard while the authenticated session expires and checks for 401. [Mutation replay](src/http.rs#L532), [upload replay](src/media.rs#L318), [native test](tests/p3b_r2.py#L66). |
| R2-06 | The plan rebuilds at the pinned effective instant. The actual recording time is validated after proposer authorization. The native suite covers issue, count and correction approvals before and after the pin, revoked authority, and an unconstructable conversion basis. [Approval](src/approvals.rs), [native test](tests/p3b_r2.py#L288). |
| R2-07 | Hooks-off startup uses an injected nonzero key or generates a random key. The deterministic fixture key is available only with hooks. Unit tests cover key selection and the native production test checks pagination and rejection of an injected fixture key. [Key selection](src/main.rs#L90), [native test](tests/p3b_r2.py#L133). |
| CI-A | Draft header errors precede visibility. The owner can replay a completed edit after removal while retaining the original scope. The test covers malformed key, CSRF and media headers, exact replay, foreign ownership and scope revocation. [Draft request stages](src/http.rs), [native test](tests/p3b_r2.py#L156). |
| CI-B | Uploads normalize the media type for storage and hashing. A parameter or mismatched image is denied. Media type wins over size, the image header precedes the 50 MP check, and the terminator and full decode follow it. The tests cover uppercase replay, multiple transport failures and truncated images on each side of the dimension cap. [Decoder](src/media.rs#L106), [native test](tests/p3b_r2.py#L204). |
| CI-C | Direct confirmation returns `STALE_VERSION` for a confirmed or superseded count, `REVIEW_REQUIRED` with a null field for a changed revision, and `REVIEW_REQUIRED` at `/reviewDigest` for a bad digest. The native test also covers a successful confirmation and exact replay. [Count confirmation](src/workflows.rs#L191), [native test](tests/p3b_r2.py#L247). |
| CI-D | Deletion marks the draft removed. A worker rechecks draft version under the draft guard and publishes `STALE_VERSION` through its lease fence. The queued receipt supplies retained scope for job reads. Mixed handled failures and expired leases use one attempt counter. The native tests cover ready and leased jobs, retained-scope revocation, version mismatch, mixed exhaustion and successful reclaim. [Draft worker](src/drafts.rs#L405), [retained scope](src/drafts.rs#L105), [retry budget](src/worker.rs#L54), [native tests](tests/p3b_r2.py#L393). |
| R2-08 | The launcher rejects a present hook setting before build or client path validation and emits the exact S0 diagnostic. The binary applies the same refusal, and the production smoke checks the exit, diagnostic, and container state. [Launcher](scripts/run.sh#L3), [shared smoke](../shared/src/p3a/p3b_production.py). |
| D-043 | Item reads, holdings with explicit `itemId`, and report filters share the same visibility rule. Native controls cover global catalog read, positive and zero holdings, open and closed loan allocations, and hidden stock at a different place. [Item visibility](src/catalog.rs#L71), [holdings filter](src/reads.rs#L405), [report filter](src/reports.rs#L106), [native test](tests/p3b_r2.py#L516). |

## Verification

**Verified.** Cargo Audit 0.22.1 scanned 440 dependencies against 1,597 RustSec advisories. The lockfile scan reported the optional SQLite advisory and three warnings. The PostgreSQL normal/build dependency graph excluded `libsqlite3-sys`, and the graph recheck passed with three warnings. [Lockfile](Cargo.lock), [audit command](scripts/run.sh), [SQLite advisory](https://rustsec.org/advisories/RUSTSEC-2026-0459).

**Verified.** The x86-64 WSL2 compile container used 2 CPUs and a 2,800 MiB cap. Builds ran sequentially. GNU `time` reported the build process's peak RSS. The cgroup metric also includes shared memory and cached pages. [Toolchain](Dockerfile), [Compose caps](compose.yaml).

| Build | Wall time | Peak RSS | Cgroup memory peak |
| --- | ---: | ---: | ---: |
| Initial R2 debug build | 185.90 s | 750,812 KiB | 2,670,379,008 bytes |
| Final debug rebuild after D-043 | 11.16 s | 750,456 KiB | 1,477,713,920 bytes |
| Optimized build including D-043 | 586.64 s | 948,576 KiB | 2,229,989,376 bytes |

**Verified.** Dev and production-test ran the engine checks and separate fixture resets ahead of the shared contract runner. The results below apply to both profiles. [Wrapper](scripts/run.sh), [native tests](tests), [shared tests](../shared/tests).

| Check | Result per profile |
| --- | --- |
| `unit` | 11 passed, 0 failed |
| `check` | rustfmt and Clippy passed |
| Native retained HTTP suite | 23 groups, 676 assertions, 181 allowed, 127 denied |
| Native R1 and D-041 suite | 10 groups, 207 assertions, 52 allowed, 47 denied |
| Native R2 and D-043 suite | 7 groups, 181 assertions, 52 allowed, 45 denied |
| Native PostgreSQL reconciliation | Three runs of six assertions |
| Canonical SQL probes | 87 passed, 0 failed |
| Shared PostgreSQL and offline suite | 45 passed, 0 failed |

**Verified.** The production refusal probe passed on a clean stack. The shared hooks-off HTTP smoke passed with 126 assertions, 5 allowed outcomes, and 14 denied outcomes. The native R2 production checks passed with 36 assertions, 10 allowed outcomes, and 3 denied outcomes. The three denials were session expiry during a guarded replay of an ordinary command, a draft update, and an upload. Production and production-test used the same release executable, SHA-256 `4406cb6f287c3215a0c3847a6be9d337a9dda229f45cfebb353c124fddcd6a6f`. [Shared smoke](../shared/src/p3a/p3b_production.py), [native production cases](tests/p3b_r2.py#L66).

**Verified.** The initial R2 `contract --phase p3b` runs used engine revision `5795b64`, fresh databases, and the S0 runner at `7a3e984`. The three skips are P3c deferrals. [Runner](../shared/src/p3a/__main__.py).

| Profile | Passed | Failed | Deferred | Allowed | Denied | Assertions | Retries | Reconciliation failures | Wall time |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Dev | 84 | 0 | 3 | 5,146 | 1,073 | 39,747 | 14 | 0 | 381.86 s |
| Production-test | 84 | 0 | 3 | 5,146 | 1,073 | 39,747 | 14 | 0 | 313.32 s |

**Verified.** App cgroup memory peaked at 196,263,936 bytes in dev and 219,373,568 bytes in production-test. The final `down` returned zero and the worker's containers, volumes, and network were removed. The browser suite and physical PITR smoke were outside this worker run. [Container limits](compose.yaml), [cleanup command](scripts/run.sh).

## CI-D worker fence verification

**Verified.** At `360a18b`, native tests cover deletion before and after a claim, preservation of the active lease token and deadline, a queued version mismatch, and job visibility for the owner while they hold the scope recorded at queue time. The worker publishes terminal `STALE_VERSION` through the existing lease fence. Event and draft-post receipt counts stay unchanged, and the failed jobs have no outbox effects. Schema-only PostgreSQL dumps of the runtime schema and a database loaded from the frozen schema matched after excluding ownership and grants. [Queue tests](tests/p3b_r2.py#L393), [worker version check](src/drafts.rs#L405), [failure fence](src/worker.rs#L315), [canonical schema](../../docs/project/contract/schema.sql), [role setup](scripts/roles.sh).

**Verified.** Each of `dev` and `production-test` passed 11 Rust unit tests, 23 retained HTTP groups (676 assertions), 10 R1 groups (207 assertions), 7 R2 groups (196 assertions), and three runs of six PostgreSQL reconciliation assertions. Rustfmt passed. [Verification commands](scripts/run.sh), [suites](tests).

**Verified.** The production refusal smoke exited nonzero with the required diagnostic and left no stack containers. The hooks-off HTTP smoke passed 126 assertions, and the two native hooks-off suites passed 48 assertions. The production and production-test executable checksums matched. [Production smoke](../shared/src/p3a/p3b_production.py), [native production cases](tests/p3b_r1.py), [native R2 production cases](tests/p3b_r2.py).

| Build | Wall time | Peak RSS | Cgroup memory peak |
| --- | ---: | ---: | ---: |
| Debug | 188.71 s | 747,364 KiB | 2,814,939,136 bytes |
| Optimized | 497.53 s | 946,832 KiB | 2,392,875,008 bytes |

**Verified.** The P3b runner at `7a3e984` ran against fresh PostgreSQL databases. Each profile recorded 5,146 allowed outcomes, 1,073 denied outcomes, 14 retries, and zero reconciliation failures. The three deferrals are assigned to P3c. [Runner](../shared/src/p3a/__main__.py).

| Profile | Passed | Failed | Deferred | Assertions | Wall time | App cgroup memory peak |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Dev | 84 | 0 | 3 | 39,747 | 441.17 s | 195,080,192 bytes |
| Production-test | 84 | 0 | 3 | 39,747 | 308.41 s | 193,335,296 bytes |

**Verified.** The follow-up took about 19 minutes including both builds. Stack cleanup removed the worker containers, volumes, and network. The browser suite and physical PITR smoke were outside this follow-up. [Cleanup command](scripts/run.sh).
