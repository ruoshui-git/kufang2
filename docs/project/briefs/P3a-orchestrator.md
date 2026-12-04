# Orchestrator brief: P3a — inventory engine in three stacks + independent oracle

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) verifies, reviews and merges your result.

**Start from:** `main@32cba95` (or later `main`) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on branch `integration/p3a`. Push `integration/p3a` and worker branches to `origin` (public repo — publication rules in AGENTS.md apply to every commit).

## Goal
Three disposable prototype engines — **Laravel PHP 13**, **Laravel Rust 0.2.0**, **Django 5.2 LTS** — each implement the **P3a scope of `docs/project/CONTRACTS.md` v1.0 (frozen)** against the same PostgreSQL 18.7 schema, and each passes the **same independent black-box contract runner** plus its own stack-level tests. Root must be able to rerun everything from committed scripts and compare the stacks on correctness evidence, implementation effort and dev-loop cost. These are investigation prototypes (D-002), not the product.

## Scope
- **Normative:** `docs/project/CONTRACTS.md` §1–§5 (P3a rows), `docs/project/contract/schema.sql`, `contract/probes.sql`, `docs/investigation/G-invariants.md`, `G-testing-strategy.md`, `G-adversarial-catalogue.md` (ADV IDs), decisions D-010, D-016–D-020.
- **P3a gate (from CONTRACTS §5):** INV-01–15, 18, 20, 22, room and legacy-comparator parts of INV-21; ADV-01/03–14/18/22–28/31/32 plus ledger-only parts of ADV-02/15/30; exact decimal/date/instant bindings, wire goldens and digest vectors, cross-table denials, two-writer concurrency on real PostgreSQL, forced rollback, independent projection rebuild.
- **Suggested slices** (adjust if you find a better split; explain it):
  - **S0 · shared oracle and runner** → `prototypes/shared/` only. Deterministic seed generator (§4, 1×/10×/100×), reference model fold (pure, in-memory) used as the oracle, black-box HTTP contract runner that executes every P3a gate scenario against a stack given its base URL and a read-only DB DSN for reconciliation queries, wire/digest golden vectors from the contract, concurrency driver (two or more clients with deterministic barriers as the contract specifies), report output (JSON + Markdown with allowed/denied/assertion counts). Pick one language for the runner (Python with uv, or TypeScript) and justify it. **Independence rule:** the S0 worker never reads S1–S3 code; it works only from the contract and G-docs.
  - **S1 · Laravel PHP 13** → `prototypes/laravel-php/` only. PHP ≥8.4 (8.5.13), Composer clean solve (Pest 5.3.7 + PHPUnit 13.4.7 baseline), Larastan, Pint.
  - **S2 · Laravel Rust 0.2.0** → `prototypes/laravel-rust/` only. Rust 1.100.1, `laravel-rust = "=0.2.0"`, clippy + rustfmt. Shared `CARGO_TARGET_DIR`/sccache inside its container volume.
  - **S3 · Django 5.2 LTS** → `prototypes/django/` only. Django 5.2.20, psycopg 3, uv-managed, ruff + mypy/pyright.
  - Each engine: Dockerfile/compose for app + PostgreSQL 18.7 with the canonical schema applied as-is (framework migrations may wrap the SQL but must not change it), a `make`/script entry for `up`, `test`, `contract` (runs S0 runner against itself), `down`; stack-level tests for allowed AND denied cases; a `RESULTS.md` with counts, LOC (app vs tests), build/test wall times (cold and warm), peak RSS during build and test.
- **Out of scope:** P3b (auth flows beyond seeded identities, approvals UI, files, outbox, Inertia client), P3c (benchmarks, recovery experiment), agent import API (D-016), 2FA/passkeys (D-018), any deployment.

## Constraints
- **Frozen:** `CONTRACTS.md` v1.0, `contract/*.sql`, decisions D-001…D-020. Any mismatch or gap → stop that thread and report a `CONTRACT ISSUE` to root via your report or thread; don't decide it.
- **Accounts:** you may spawn workers on `codex_ws1`, `codex_ws3`, `codex_ws4`, `codex_ws5`, `codex` with `gpt-6.2-sol` (reasoningEffort high) or `gpt-6-luna` for bounded fixes, always `serviceTier: "priority"`. Use `isolation: "worktree"` for every worker. Spread workers across accounts. On a usage-limit failure, re-delegate on another account and note it.
- **Resources (hard):** WSL2 host, 8 CPUs, ~5 GiB free RAM shared with a running ERPNext dev stack you must not touch. At most **3 heavy workers at once**; at most **one Rust compile at a time** (it needs ~2–3 GiB; a 1 GiB cap was OOM-killed, RN-05); cap every container with `--memory`/`--cpus`; one browser suite at a time (none expected in P3a). Stop and remove every container/volume you create (`kufang2-p3a-*` names).
- **Ports:** S0 8300–8309, S1 8310–8319, S2 8320–8329, S3 8330–8339, orchestrator 8340–8349; bind 127.0.0.1 only. Never use 8000, 8080, 3774, 5173.
- **Don't touch:** the ERPNext dev stack, `kufang2-proddata-mariadb`, `/home/ruoshui/code/kufang2-data/`, reference repos, staging/production servers, GitHub settings. No production data in fixtures (synthetic only, per contract §4).
- No host toolchains beyond node/pnpm/uv/python already present; PHP, Rust and PostgreSQL run in containers.

## Exit gate
- On `integration/p3a`: for each of the three stacks, `contract` run of the S0 runner reports every P3a gate scenario passing (list counts by INV/ADV, allowed/denied, assertions; zero unexplained skips), plus the stack's own test suite and lint/static analysis passing.
- `contract/probes.sql` still 87/87 on the schema each stack actually runs.
- Projection rebuild from the ledger matches live projections after the full runner on each stack.
- A top-level `prototypes/P3A-RESULTS.md` comparing the stacks: gate results, LOC, cold/warm build and test times, peak memory, number of CONTRACT ISSUEs raised, notable framework friction (with evidence), and anything not verified.
- Every server/container stopped; worktrees left for root.

## Report
Use the format in `ORCHESTRATION.md`. Include every worker's task ID, account/model, branch and head SHA, and the exact commands root should run to reproduce the gate for each stack.
