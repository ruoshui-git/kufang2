# P3a Django inventory prototype

**Verified.** This slice contains the Django HTTP engine and its disposable Compose setup. Django handles URL routing, HTTP and database transaction management. Parameterized SQL writes the shared PostgreSQL schema directly, including its generated fields, column privileges and immutable ledger. The Compose setup mounts the canonical SQL from the integration checkout. [HTTP entry point](p3a_django/http.py), [database settings](p3a_django/settings.py), [Compose](compose.yaml), [frozen schema](../../docs/project/contract/schema.sql).

**Verified.** The slice includes seeded session authentication, scoped grants, inventory posting, holdings, historical balances, FEFO, loss and loan reads, catalog changes and lifecycle operations. It implements the D-021 count digest and D-022 wire rules. Full authentication, approval workflows and private-file publication belong to P3b. P3a returns `APPROVAL_REQUIRED` when a grant requires that workflow and rolls back a receipt whose evidence cannot be published. [Contract gates](../../docs/project/CONTRACTS.md#5-p3-phase-gates-and-deliverables), [D-021 and D-022](https://github.com/ruoshui-git/kufang2/blob/4b15718/docs/project/DECISIONS.md), [commands](p3a_django/commands.py).

## Reproduce

**Recommendation.** Run the host checks from `prototypes/django/` with Python 3.12 and uv. Shell equivalents for stack targets are provided because the initial host did not have `make`. [Makefile](Makefile), [stack entry point](scripts/stack.sh), [initial results](RESULTS.md).

```sh
uv lock --check
uv run --locked ruff check p3a_django scripts tests
uv run --locked ruff format --check p3a_django scripts tests
uv run --locked mypy p3a_django scripts tests
uv run --locked python -m unittest -v tests.test_wire
./scripts/audit.sh
```

**Recommendation.** Once a heavy-worker slot is available, run the following from the same directory. Keep the stack volume disposable. Run the shared gate on its own fresh stack once its source is integrated. Run `down` after the suite and after the shared gate. [P3a harness](../P3A-HARNESS.md#fixture-setup-and-runner), [stack commands](scripts/stack.sh).

```sh
./scripts/stack.sh up
./scripts/stack.sh versions
./scripts/stack.sh probes
./scripts/stack.sh test
./scripts/stack.sh reconcile
./scripts/stack.sh down

./scripts/stack.sh up
./scripts/stack.sh contract
./scripts/stack.sh reconcile
./scripts/stack.sh down
```

**Verified.** The launcher creates local, git-ignored database credentials and gives the application only the runtime login. The test/probe seeder uses the disposable owner. Reconciliation uses a separate read-only login and checks the signed ledger against physical, borrower and serial projections in a single snapshot. The stack publishes only loopback ports 8330 and 8331 and sets CPU and memory caps. [Role initialization](scripts/init-roles.sh), [reconciliation SQL](scripts/reconcile.sql), [Compose](compose.yaml).

**Recommendation.** Run `./scripts/stack.sh measure` from a stopped stack to record cold and warm BuildKit builds and two stack-test runs. The first build starts with an empty private builder cache. The second uses the same builder cache. The first stack test starts after service readiness against a fresh database. The repeat uses the same services and database with isolated fixtures. The script records elapsed wall seconds and the maximum sampled sum of process RSS per named container. Shared resident pages can be counted in multiple processes, and peaks between samples can be missed. Local reports go to git-ignored `results/`. [Measurement script](scripts/measure.py), [builder](scripts/build.sh), [Docker remote driver](https://docs.docker.com/build/builders/drivers/remote/).
