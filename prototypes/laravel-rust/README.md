# Laravel Rust inventory prototype

**Verified.** The Laravel Rust 0.2.0 application serves the P3a JSON API and uses SQLx for explicit PostgreSQL transactions. The application connects as the restricted runtime login. Compose loads the frozen schema and creates separate fixture and reconciliation identities. See [application entry point](src/main.rs), [transaction entry point](src/http.rs), [connection setup](src/db.rs) and [Compose](compose.yaml).

## Run on a disposable database

**Recommendation.** From this directory, start the stack and run its tests and canonical schema probes. The stack test seeds synthetic data into the disposable database. It resets that database's previous fixture state. See [command script](scripts/run.sh), [seed](tests/seed.sql) and [probes](../../docs/project/contract/probes.sql).

```sh
./scripts/run.sh up
./scripts/run.sh test
./scripts/run.sh probes
./scripts/run.sh lint
./scripts/run.sh audit
./scripts/run.sh timings
./scripts/run.sh down
```

**Recommendation.** For the shared contract, start with a fresh database on an integration checkout containing `prototypes/shared`. Pass runner flags, including report destinations, after `contract`. The equivalent Make target accepts them in `REPORT_ARGS`. `BASE_URL`, `READ_DSN`, `SEED_DSN` and `UV` are configurable. See [shared harness](../P3A-HARNESS.md) and [command script](scripts/run.sh).

```sh
./scripts/run.sh up
./scripts/run.sh contract --report-dir /tmp/kufang-p3a-rust-report --engine "Laravel Rust 0.2.0"
./scripts/run.sh down
```

**Verified.** Compose exposes HTTP and PostgreSQL on loopback ports 8320 and 8321. It enables the disposable harness clock and checkpoints by default. Set `KUFANG_P3A_TEST_HOOKS=0` for a server-clock run. See [Compose](compose.yaml) and [harness controls](src/db.rs).
