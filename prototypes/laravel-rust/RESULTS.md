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
