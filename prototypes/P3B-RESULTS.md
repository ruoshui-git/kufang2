# P3b · Laravel PHP and Laravel Rust

**Verified.** The integration branch starts from P3a and D-037 at `dcca71c` and incorporates root's amendments at `8758460` and `392236a`. Contract v1.0.15 resolves P3B-01–04 for drafts, approvals, grant replacement, report access and upload failures. Contract v1.0.16 resolves P3B-05–06 for queued draft receipts and a failed thumbnail request. Both amendments preserve the canonical schema and probes. [Contract](../docs/project/CONTRACTS.md), [D-038](../docs/project/DECISIONS.md#d-038-p3b-contract-gaps-p3b-0104-contract-1015-2026-12-04), [D-039](../docs/project/DECISIONS.md#d-039-p3b-contract-gaps-p3b-0506-contract-1016-2026-12-04).

## Reproduce

**Verified.** The gate driver accepts `php` or `rust` and `dev` or `production`. With no arguments it runs the four combinations sequentially. It builds the shared client once, uses a fresh disposable database and media volume for each integrated suite, and runs the standalone physical recovery smoke once. It writes logs, contract results and browser traces under the run directory it prints. `P3B_GATE_REPORTS` sets the parent directory. [Gate driver](p3b-gate.sh).

```bash
prototypes/p3b-gate.sh
prototypes/p3b-gate.sh php dev
prototypes/p3b-gate.sh php production
prototypes/p3b-gate.sh rust dev
prototypes/p3b-gate.sh rust production
```

**Verified.** `bash -n prototypes/p3b-gate.sh` passed. A synthetic shell harness with command doubles exercised all four engine/profile selections, loopback fixture settings, failure propagation, continued independent checks, and cleanup. The four real engine/profile runs await worker branch integration.

## Canonical database baseline

**Verified.** PostgreSQL `18.7 (Debian 18.7-1.pgdg12+5)` on WSL2 loaded `schema.sql` and ran `probes.sql` using migration-owner `psql -X -v ON_ERROR_STOP=1`. The result was **87 passed, 0 failed** with 24 allow probes, 56 deny probes and 7 assertion probes. `uv run --locked --project prototypes/shared python -m unittest discover -s prototypes/shared/tests -v` with the disposable owner and read-only DSNs passed **32 tests, 0 skipped**, in 1.981 s at `8758460`. These baseline commands ran before integrating the P3b engine and runner changes. [Schema](../docs/project/contract/schema.sql), [probes](../docs/project/contract/probes.sql), [shared tests](shared/tests/).

## Independent runner and recovery smoke

**Verified.** Runner checkpoint `37a35c8` registers 53 P3a cases, 17 P3b cases and three named P3c deferrals. The S0 worker reported 39/39 shared tests in 2.405 s and 87/87 SQL probes on PostgreSQL 18.7. Integration commit `e52fa88` reproduced 39/39 in 2.060 s and 87/87. The worker's `prototypes/shared/p3b-pitr-smoke.sh` passed in 10.403 s at named WAL cutoff `0/408AC70`. It restored an earlier receipt and its exact stock, excluded the later receipt, and detected and repaired a missing original. [Runner registry](shared/src/p3a/__main__.py), [shared instructions](shared/README.md), [PITR smoke](shared/p3b-pitr-smoke.sh).

**Verified.** At `47b713e`, S0 added D-039 checks for a stable queued draft payload across leases, exactly one internal receipt and post, client receipt isolation and opaque thumbnail denial after worker failure. The worker reported 41/41 shared tests in 2.450 s and 87/87 probes. Integration reproduced 41/41 in 2.443 s and 87/87, and reran the physical recovery smoke in 12.31 s at the same synthetic WAL cutoff. [Queued-draft checks](shared/src/p3a/p3b_workflows.py), [thumbnail and recovery checks](shared/src/p3a/p3b_delivery.py).

**Verified.** The first Rust dev run exposed two fixture setup errors. Runner commit `084c3c3` seeds the unsupported ready job through the canonical insert guard and gives the transfer item a distinct ID and code in the 1,000-item overlap fixture. Integration reproduced 42/42 shared tests in 2.047 s and 87/87 probes on PostgreSQL 18.7. [Delivery fixtures](shared/src/p3a/p3b_delivery.py), [PostgreSQL tests](shared/tests/test_postgres.py).

**Assumption.** S0 initial implementation took approximately 15 minutes, the D-039 follow-up took approximately 2 minutes 45 seconds, and the fixture correction took approximately 1 minute 35 seconds, from the worker's handoffs. S0 used `codex_ws1 / gpt-6.2-sol` with high reasoning effort and priority service. The provider supplied no measured token count.

## Framework evidence

**Verified.** Laravel PHP 13 provides configurable Argon2id hashing. Laravel Rust 0.2.0 documents bcrypt in `laravel::hash` and provides an Inertia adapter through the default `inertia` feature. Worker results will identify which framework paths meet the contract and which require application-owned logic. [Laravel PHP 13 hashing](https://laravel.com/php/docs/13.x/hashing), [Laravel Rust 0.2.0 crate features](https://docs.rs/laravel-rust/0.2.0/laravel/).

**Verified.** Against the PHP dev checkpoint `1e259fb`, S4 reported HTTP 500 on login with Laravel's bootstrap cache owned by root, JSON 401 on guest document navigation after correcting cache ownership in the disposable container, a 404 for the mounted client script, and a report worker permission error on `account`. Its PHP dev run at `ff97420` verified the fixes. [PHP checkpoint](https://github.com/ruoshui-git/kufang2/commit/1e259fb9bb8df2a452b2317f158a135f4b53f570).

## Shared browser checkpoint

**Verified.** Client commit `94abadd` covers seven pages and has desktop and narrow mobile Chromium coverage. On PHP dev `ff97420`, S4 reported six cases passed, zero failed or skipped, 418 assertion calls and 13.5 s wall time. Integration retained the six traces and 18 screenshots locally. The separate protocol fixture passed six cases with 416 assertion calls in 14.7 s. [Client instructions](client/README.md), [browser cases](client/tests/browser.spec.ts).

**Verified.** S4 reported that `pnpm install --frozen-lockfile`, `pnpm run check`, two `pnpm run build` invocations, `pnpm run audit`, `pnpm run licenses --json` and `pnpm licenses list --prod --json` passed. Integration reproduced the locked install, types, audit, license inventory and two builds on Node 26.13.0 and pnpm 12.18.0. Both builds produced asset version `b1fccd44c53a24754be90f305df1be3edf1f984e8602b5aa5f0e21a8415074bb`. The first integration build took 2.08 s and peaked at 240,832 KiB RSS. The audit reported zero known vulnerabilities. [Client scripts](client/package.json), [pnpm lock](client/pnpm-lock.yaml).

**Assumption.** S4 took approximately 16 minutes, from the worker's handoff. S4 used `codex_ws4 / gpt-6.2-sol`, high reasoning effort and priority service, and reported two local browser-driven fixes and zero independent review rounds. The provider supplied no measured token count.

## P3c deferrals

**Verified.** The paired capped-load runs, timed mixed peak, ERPNext comparator, UI library comparison and full release/recovery experiment are P3c work. This report records local functional-runner wall times for reproducibility and includes a P3b recovery smoke. [P3b brief](../docs/project/briefs/P3b-orchestrator.md), [Contract §5–6](../docs/project/CONTRACTS.md#5-p3-phase-gates-and-deliverables), [D-037](../docs/project/DECISIONS.md#d-037-lean-laravel-php-p3b-on-both-laravel-stacks-p3c-benchmarks-in-production-mode-2026-12-04).
