# Orchestrator brief: P3b — security and operational seam + shared Inertia client (Laravel PHP vs Laravel Rust)

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) verifies, reviews and merges your result.

**Start from:** latest `main` (P3a merged at `b5ab201`, D-037 after it) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on branch `integration/p3b`. Push `integration/p3b` and worker branches to `origin`. The repo is **public**; the publication rules in `AGENTS.md` apply to every commit.

## Goal
The two P3a engines, **Laravel PHP 13** (`prototypes/laravel-php/`) and **Laravel Rust 0.2.0** (`prototypes/laravel-rust/`), each implement the **P3b scope of `docs/project/CONTRACTS.md` v1.0.14 (frozen)** on top of their P3a engine. Both pass the same independent black-box runner, extended for P3b, and serve **one shared Vue 3 + TypeScript Inertia client**. Each engine also gains a **production-mode run profile** (D-037), and the P3a gate is rerun green under it.

Root must be able to rerun everything from committed scripts and compare the two stacks on correctness, implementation effort, framework-provided versus application-owned work, and dev-loop cost. These are disposable investigation prototypes (D-002), not the product. Django stops after P3a (D-036): don't touch `prototypes/django/`.

## Scope
- **Normative:** `CONTRACTS.md` §1–§5 (P3b rows, §3 "Authentication and authorizers", "Drafts, approval and background work", the shared-client paragraph at §3), `contract/schema.sql`, `contract/probes.sql`, `docs/investigation/G-invariants.md`, `G-testing-strategy.md`, `G-adversarial-catalogue.md`, decisions D-017, D-018, D-021, D-034, D-036, D-037.
- **P3b gate (CONTRACTS §5):**
  - INV-06/15–20/23–26, with P3a kept green.
  - ADV-02/15/16/18–21/23/29/30 for security, saved report snapshots, media and the operational seams.
  - Tests for session vs logout/reset in both lock orders, grant changes, signed adjustment/disposal approval and the matching-count bypass, a lost HTTP response, current-scope private delivery, and worker fencing.
  - Any P3a cases deferred to P3b must now run and pass.
  - The P3c-only parts (capped load, the timed peak, the full §6 decisive experiment) stay deferred, and each is listed with its reason.
- **Suggested slices** (adjust if you find a better split, and explain it):
  - **S0 · runner extension** → `prototypes/shared/` only. Add P3b black-box cases, the concurrency barriers, the reconciliation checks and a browser driver, if you choose one, for the shared client's traces.
    - **Independence rule (as in P3a):** the S0 worker never reads engine code and works only from the contract and the G-docs. Don't write S0 cases yourself after reading engine code. If a case needs changing after you have read engine code, send it back to the S0 worker with the contract citation.
  - **S1 · Laravel PHP** → `prototypes/laravel-php/` only. Use framework-provided auth, session, CSRF, throttling, queue and storage where they meet the contract, and record where they don't.
  - **S2 · Laravel Rust** → `prototypes/laravel-rust/` only. Same scope, plus the framework-provided vs application-owned inventory.
  - **S4 · shared Inertia client** → `prototypes/client/` (new). Vue 3 + TS + Inertia, built once and served by both engines. The §3 page set: password login, holdings browse, receipt/transfer review, loan settlement, count review, an authorized printable record and a report read. Include desktop and mobile traces, and tests for the initial visit, partial reload, validation return, version mismatch, revocation during a write and during browser-back. Use plain, unstyled components; the Nuxt UI vs Element Plus choice is P3c, so don't adopt either library here.
    - **Open question for you:** Laravel Rust 0.2.0's Inertia server support. Check what it provides. If it's missing, the Rust engine implements the Inertia protocol itself (record that as application-owned work). Don't fork the client per engine.
  - **Production-mode profiles (D-037):** each engine slice adds this to its own directory.
    - PHP: OPcache enabled behind a production server (PHP-FPM with a web server, or Octane/FrankenPHP); record the choice and the reason.
    - Rust: a `--release` build.
    - Keep the dev profile for the dev loop. Rerun the full P3a + P3b gate under both profiles.
  - Each engine keeps its `up`, `test`, `contract` and `down` entry points. Update its `RESULTS.md` with counts, LOC (app vs tests, P3b delta), cold/warm build and test times per profile, and peak RSS.
- **Effort evidence (D-037):** for every worker and fix round, record the account/model, wall time, number of review/fix rounds and, where the provider reports it, token usage. Put it in `prototypes/P3B-RESULTS.md`. Estimates must be labelled as estimates.
- **Out of scope:**
  - P3c: capped benchmarks, the full §6 recovery experiment and the Nuxt UI / Element Plus comparison. P3b does include the **recovery smoke** listed in its deliverables.
  - 2FA and passkeys (D-018), the agent import API (D-016), deployment of any kind, and Django.

## Constraints
- **Frozen:** `CONTRACTS.md` v1.0.14, `contract/*.sql`, and decisions D-001…D-037. For any mismatch or gap, stop that thread and report a `CONTRACT ISSUE` to root in your thread; don't decide it yourself.
- **Accounts:**
  - Use `codex_ws1` and `codex_ws4` first, and `codex` (personal) if it's past its usage limit, with `gpt-6.2-sol` (reasoningEffort high) or `gpt-6-luna` for bounded fixes. Always use `serviceTier: "priority"`.
  - `codex_ws2`, `codex_ws3` and `codex_ws5` were out of credits at last check. Try them only if the others fail, and note the result.
  - Use `isolation: "worktree"` for every worker, and spread workers across accounts.
  - On a usage-limit failure, re-delegate on another account and note it. Commit work in progress often, so an out-of-credits stop loses little.
- **Resources (hard):**
  - WSL2 host: 8 CPUs and ~5 GiB free RAM, shared with a running ERPNext dev stack you must not touch.
  - At most **3 heavy workers at once**.
  - At most **one Rust compile at a time**. A release build needs more memory than debug; cap it and record the peak.
  - At most **one browser suite at a time**.
  - Cap every container with `--memory`/`--cpus`. Stop and remove every container and volume you create (names `kufang2-p3b-*`).
- **Ports** (bind 127.0.0.1 only):

  | Owner | Ports |
  |---|---|
  | S0 | 8300–8309 |
  | S1 | 8310–8319 |
  | S2 | 8320–8329 |
  | S4 | 8350–8359 |
  | Orchestrator | 8340–8349 |

  Never use 8000, 8080, 3774 or 5173 (Vite's default; pick another).
- **Don't touch:** the ERPNext dev stack, `kufang2-proddata-*`, `/home/ruoshui/code/kufang2-data/`, the reference repos, staging/production servers, GitHub settings and `prototypes/django/`.
- **Fixtures:** synthetic only (§4). No production data, and no real names in fixtures or screenshots. Test passwords are generated at runtime or are obviously synthetic, and are never committed as real-looking secrets.
- **Toolchains:** nothing on the host beyond node/pnpm/uv/python, which are already present. PHP, Rust and PostgreSQL run in containers.

## Exit gate
- On `integration/p3b`, for **both** engines and **both** profiles (dev and production):
  - The S0 runner reports every P3a + P3b gate case passing: counts by INV/ADV, allowed/denied, assertions, retries and reconciliation failures, with zero unexplained skips and every remaining deferral named with its P3c reason.
  - The stack's own tests and lint/static analysis pass.
  - `contract/probes.sql` is still 87/87.
- One top-level script, extended from `prototypes/p3a-gate.sh` or a new `p3b-gate.sh`, reproduces each engine's gate per profile.
- Shared-client evidence: desktop and mobile traces (screenshots or Playwright traces) for each engine with synthetic data, plus the authorization traces.
- The report/thumbnail fixtures, the recovery smoke result, and the framework-provided vs application-owned work inventory with locked dependency evidence (Composer lock, Cargo lock, pnpm lock, plus a license and audit summary).
- A top-level `prototypes/P3B-RESULTS.md` covering:
  - gate results per engine and profile;
  - LOC delta;
  - build/test times and peak memory per profile;
  - the per-case shared-runner wall times, labelled as functional-runner timings, not benchmarks;
  - effort evidence;
  - CONTRACT ISSUEs raised;
  - framework friction, with evidence;
  - everything not verified.
- Every server and container is stopped, and worktrees are left for root.

## Report
Use the format in `ORCHESTRATION.md`. Include every worker's task ID, account/model, branch and head SHA, and the exact commands root should run to reproduce each engine's gate per profile.
