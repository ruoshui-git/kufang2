# Laravel Rust inventory prototype

**Verified.** The prototype uses Laravel Rust 0.2.0 for HTTP routing and the Inertia adapter, with explicit SQLx transactions on PostgreSQL 18.7. Compose loads the frozen schema and provisions separate application, worker, queued-posting, operator, fixture and reconciliation logins. [Application entry point](src/main.rs), [database setup](src/db.rs), [roles](scripts/roles.sh).

## Run a disposable profile

**Recommendation.** From this directory, choose `P3B_PROFILE=dev` for the debug executable, `P3B_PROFILE=production-test` for the release executable with test hooks, or `P3B_PROFILE=production` for the same release executable with test hooks off. The default ports are HTTP 8320 and PostgreSQL 8321, bound to loopback. Set `P3A_HTTP_PORT` and `P3A_DB_PORT` to override them. Set `P3B_CLIENT_DIST` to the shared client's built directory to serve `/build/p3b.js` and `/build/p3b.css`. Its `version.txt` supplies the Inertia asset version. [Compose](compose.yaml), [client mount](compose.client.yaml), [page adapter](src/pages.rs), [command wrapper](scripts/run.sh).

```sh
export P3B_PROFILE=dev
export KUFANG_P3A_TEST_HOOKS=1
./scripts/run.sh up
./scripts/run.sh test
./scripts/run.sh probes
./scripts/run.sh check
./scripts/run.sh reset
./scripts/run.sh contract --phase p3b --report-dir /tmp/kufang-p3b-rust-report --engine "Laravel Rust 0.2.0"
./scripts/run.sh down
```

**Verified.** The native stack seeds a synthetic fixture and resets the previous fixture data. The shared runner expects a fresh schema. `reset` replaces the PostgreSQL and media volumes and starts the selected profile using its cached executable. `down` removes the disposable volumes, containers and capped builder. The shared P3b command requires an integration checkout with the P3b runner. `BASE_URL`, `READ_DSN`, `SEED_DSN`, `P3B_ENGINE_RUN` and `UV` are configurable. [Command wrapper](scripts/run.sh), [seed](tests/seed.sql), [shared harness](../shared/README.md).

**Verified.** Dev test clocks, checkpoints, faults and the login source override require `KUFANG_P3A_TEST_HOOKS=1`. Production startup requires that `KUFANG_P3A_TEST_HOOKS` be absent from the environment. With hooks off, the server generates a cursor signing key at startup unless `KUFANG_CURSOR_KEY_HEX` supplies a nonzero 32-byte key as lowercase hex. Inject the same key across restarts when issued cursors need to remain valid. Run the deterministic contract suite on dev with hooks enabled or on production-test. Set `KUFANG_PUBLIC_ORIGIN` to the exact origin accepted by login when using an origin other than the default loopback URL. An opaque scope denial on a protected page returns 404. Guest page navigation goes to `/login`. The API returns JSON 401 for a guest. [Hooks](src/db.rs), [login](src/auth.rs), [page policy](src/pages.rs).

## Operational controls and evidence

**Verified.** `./scripts/run.sh password-reset --account <ID> --reason <text>` uses a hidden terminal prompt and the operator login. `./scripts/run.sh account-disable --account <ID> --reason <text>` revokes every session for the account. `./scripts/run.sh account-enable --account <ID> --reason <text>` lets the account sign in again. Both commands increment the authorization revision and record the reason in the audit trail. `./scripts/run.sh worker-once <job-id>` attempts that job once through normal claim and fence transactions. With test hooks enabled, set `P3B_RESET_GATE_BEFORE_COMMIT`, `P3B_WORKER_CLOCK`, `P3B_WORKER_GATE_BEFORE_PUBLISH`, `P3B_WORKER_GATE_AFTER_COMMIT` or `P3B_WORKER_FAULT=transient-before-publish` for deterministic schedules. Gate keys use the existing two-integer PostgreSQL advisory lock namespace. The before-publication worker gate follows durable bytes for artifacts and the committed lease for drafts. `test-media read|remove|restore <sha256>` operates on the synthetic media volume. It requires the test opt-in and takes raw bytes on stdin for restore. [Command wrapper](scripts/run.sh), [worker](src/worker.rs), [password reset](src/auth.rs).

**Verified.** `./scripts/run.sh timings` measures cold and warm Cargo builds and first and subsequent Rust unit-test invocations for the selected profile. It uses an independent empty target directory, downloaded dependencies, GNU `time -v` and no compiler-result cache. `./scripts/run.sh licenses` summarizes the locked x86-64 Linux normal/build dependency graph, and `./scripts/run.sh audit` adds the RustSec advisory check. [Timing script](scripts/timings.sh), [license summary](scripts/licenses.py), [results](RESULTS.md).
