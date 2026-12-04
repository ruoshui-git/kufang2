# P3b · Laravel PHP and Laravel Rust

**Verified.** The integration branch starts from P3a and D-037 at `dcca71c` and incorporates root's D-038 amendment at `8758460`. Contract v1.0.15 resolves P3B-01–04 for drafts, approvals, grant replacement, report access and upload failures. The canonical schema and probes have the same contents at both revisions. [Contract](../docs/project/CONTRACTS.md), [D-038](../docs/project/DECISIONS.md#d-038-p3b-contract-gaps-p3b-0104-contract-1015-2026-12-04).

## Reproduce

**Verified.** The gate driver accepts `php` or `rust` and `dev` or `production`. With no arguments it runs the four combinations sequentially. It builds the shared client once, uses a fresh disposable database and media volume for each integrated suite, and writes its logs, contract results and browser traces under the run directory it prints. `P3B_GATE_REPORTS` sets the parent directory. [Gate driver](p3b-gate.sh).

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

## Framework evidence

**Verified.** Laravel PHP 13 provides configurable Argon2id hashing. Laravel Rust 0.2.0 documents bcrypt in `laravel::hash` and provides an Inertia adapter through the default `inertia` feature. Worker results will identify which framework paths meet the contract and which require application-owned logic. [Laravel PHP 13 hashing](https://laravel.com/php/docs/13.x/hashing), [Laravel Rust 0.2.0 crate features](https://docs.rs/laravel-rust/0.2.0/laravel/).

## P3c deferrals

**Verified.** The paired capped-load runs, timed mixed peak, ERPNext comparator, UI library comparison and full release/recovery experiment are P3c work. This report records local functional-runner wall times for reproducibility and includes a P3b recovery smoke. [P3b brief](../docs/project/briefs/P3b-orchestrator.md), [Contract §5–6](../docs/project/CONTRACTS.md#5-p3-phase-gates-and-deliverables), [D-037](../docs/project/DECISIONS.md#d-037-lean-laravel-php-p3b-on-both-laravel-stacks-p3c-benchmarks-in-production-mode-2026-12-04).
