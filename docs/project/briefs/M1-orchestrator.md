# Orchestrator brief: M1 — Foundation and engine port (production app `kufang/`)

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) verifies, reviews and merges your result.

**Start from:** latest `main` in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m1`, and push it and the worker branches to `origin`. The repo is **public**, so the publication rules in `AGENTS.md` apply to every commit.

## Goal
This milestone starts the **production application**, authorized by D-045, D-046 and D-048. Read `docs/investigation/16-implementation-plan.md` first.

M1 creates `kufang/`, a Laravel 13 / PHP 8.5 modular monolith on PostgreSQL 18 with Vue 3 + TypeScript + Inertia 3 + **Nuxt UI 4**. It ports the proven inventory engine from `prototypes/laravel-php` into a maintainable module structure. When M1 is done:
- every operation of CONTRACTS.md **v1.0.21** works through `/api/v1`;
- the independent P3 black-box runner passes against it;
- an operator can log in and use the P3b page set, rebuilt with Nuxt UI, on desktop and phone.

This is production code: prefer clarity, explicit types and small cohesive classes over the prototype's large flat files. Keep the prototype's tested semantics exactly.

## Scope
- **Normative:**
  - `CONTRACTS.md` v1.0.21, including D-047's block;
  - `docs/project/contract/schema.sql` and `probes.sql`;
  - decisions D-001…D-048;
  - requirements ACL-04, AUD-03, AUD-06 and TIME-01, plus the P3-covered parts of the stock, loan, count and commissioning requirements in `docs/project/REQUIREMENTS.md`;
  - `docs/investigation/16-implementation-plan.md` (architecture);
  - `H-infrastructure.md` and `F-frontend-research.md`.
- **Port sources:** read these freely; they are disposable, so don't modify them except as allowed under S3 below.
  - `prototypes/laravel-php/`: engine, auth, worker, media, reports, Pest tests, Dockerfile, nginx/FPM config and launcher `run`;
  - `prototypes/client/`: the Inertia page set, page props and Playwright suite;
  - `prototypes/shared/`: the independent runner;
  - `prototypes/p3b-gate.sh`: the gate pattern.
- **Phase 0 (you or one worker, before parallel slices):**
  1. **Skeleton.** Create the Laravel 13 skeleton in `kufang/` inside a container, with no host PHP.
     - Install Inertia 3 server and client, Vue 3, TS, Vite and Nuxt UI 4, plus Pest, Larastan, Pint, ESLint, `vue-tsc` and Playwright, with pinned lockfiles.
     - Set up `app/Domain/<Module>` directories and a minimal passing test. Commit.
  2. **Addendum.** Write the contract addendum **`docs/project/contracts/M1.md`**. It covers:
     - the module map;
     - the route table: Inertia page routes and names/props (keep the P3b client's page props unless you justify a change), plus the `/api/v1` JSON surface, which is the CONTRACTS §3 paths under that prefix;
     - DB roles and grants: runtime app, migration, operator and backup roles, SCRAM authentication and no `trust`. `UPDATE(enabled)` moves from the app role to the operator role (R3-01/02);
     - the migration strategy from `schema.sql`;
     - the profiles `dev`, `production-test` (hooks on) and `production` (hooks refused, D-040);
     - trusted-proxy client identity for upload admission (R3-03);
     - how the runner targets `/api/v1`;
     - the M1 test list.
  3. **Stop for the freeze.** Report `M1 ADDENDUM READY` with the commit SHA and **wait for root to freeze it** before starting the parallel slices. Root replies in your thread.
- **Suggested slices after the freeze** (adjust if you find a better split, and explain why; slices must not share files):
  - **S1 · backend.** Owns `kufang/app`, `bootstrap`, `config`, `database`, `routes` and `tests/` (PHP).
    - Migrations and roles.
    - Port the engine into modules: Catalog, Places, People, Stock, Loans, Counts, Commissioning, Drafts, Approvals, Media, Reports, Access. Use command actions with one transaction, an idempotency receipt and an outbox intent, plus query classes.
    - Auth: Argon2id, sessions, CSRF, throttling, revocation.
    - **Operator CLI:** a separate non-root process and image entry, with an immutable bootstrap and no web-writable paths (R3-01).
    - Outbox worker and scheduler.
    - Test hooks only in a test service provider that `production` refuses.
    - Apply D-047.
    - Port the prototype's Pest tests and add allowed and denied tests for every D-047 rule.
  - **S2 · frontend.** Owns `kufang/resources/`, `package.json`, `pnpm-lock.yaml`, the Vite and TS config, and `kufang/tests/browser/`.
    - **Shell:** the Inertia + Nuxt UI app shell with Chinese UI text, a token set (density, text size, 44 px touch targets) and an installable PWA manifest with a minimal service worker that never caches private responses.
    - **Pages:** login and the P3b page set rebuilt in Nuxt UI: holdings, draft review (receipt/transfer), count review, loan settlement, printable record, report.
    - **Hard screens:**
      - the holdings table with server-side sorting, filtering and pagination;
      - a phone-width receipt editor with item search, a location tree picker and unit/quantity input.
    - **Playwright** at 390×844 and 1440×900:
      - the P3b scenarios: initial visit, partial reload, validation return, version mismatch, revocation during a write and browser-back;
      - axe accessibility checks.
    - **Go/no-go note:** record any Nuxt UI friction for root's go/no-go. The fallback is Element Plus 2.
  - **S3 · runtime and gate.** Owns `kufang/docker/`, `kufang/compose*.yml`, the `kufang/run` launcher and `scripts/m-gate.sh`.
    - Images: FPM + Nginx app, worker, scheduler and operator. Compose for dev and the production profiles, with `--memory`/`--cpus` caps.
    - Launcher verbs `up|test|check|audit|probes|reset|contract|browser|down`.
    - A full gate script modeled on `p3b-gate.sh`.
    - Runner retargeting: a base-path option (`/api/v1`) in `prototypes/shared/` is the **only** change allowed there. It must not change any case logic, and the runner's offline tests must stay green.
- **Out of scope:** M2–M6 features, deployment of any kind, GitHub Actions, the import/intake API (M5), and Laravel Rust and Django.

## Constraints
- **Frozen:**
  - `CONTRACTS.md` v1.0.21, `contract/*.sql` and decisions D-001…D-048.
  - After root freezes it, `contracts/M1.md` too.
  - Escalate any gap as a `CONTRACT ISSUE`; don't decide it yourself.
- **Accounts and models:**
  - You run on `codex_ws2`.
  - Workers use `codex_ws3`, `codex_ws4`, `codex_ws1` and `codex_ws5`, spread across accounts, with `gpt-6.2-sol` (reasoningEffort high). `gpt-6-luna` is fine for bounded fixes. Always set `serviceTier: "priority"`.
  - Leave the personal `codex` account for root's reviews.
  - On a usage-limit failure, re-delegate on another account and note it. Commit work in progress often.
- **Resources (hard):**
  - **Host:** WSL2 with 8 CPUs and about 6 GiB RAM, shared with the ERPNext dev stack, which you must not touch.
  - **Concurrency:** at most 3 heavy workers at once, and at most one browser suite at a time.
  - **Containers:** cap every one, name them `kufang2-m1-*`, and stop and remove every container, volume and network you create.
- **Ports** (bind 127.0.0.1 only):

  | Owner | Ports |
  |---|---|
  | S1 | 8300–8309 |
  | S2 | 8310–8319 |
  | S3 | 8320–8329 |
  | Orchestrator | 8340–8349 |

  Never use 8000, 8080, 3774 or 5173 (pick a non-default Vite port).
- **Don't touch:**
  - the ERPNext dev stack, `kufang2-proddata-*` and `/home/ruoshui/code/kufang2-data/`;
  - the reference repos (`kufang-uploads` and `kufang-capture` are read-only);
  - staging and production servers, DNS, GitHub settings and backup storage;
  - `prototypes/laravel-rust/` and `prototypes/django/`.
- **Fixtures:** synthetic only. No production data and no real names. Test passwords are generated at runtime. No secrets or `.env` files are committed; provide `.env.example` only.
- **Toolchains:** nothing on the host beyond node, pnpm, uv and python. PHP, Composer and PostgreSQL run in containers.

## Exit gate
On `integration/m1`, all of these hold:
- `scripts/m-gate.sh` passes from a clean checkout. It runs Composer validate and audit, Pint, Larastan (level ≥ 6), Pest, `vue-tsc`, ESLint, the pnpm audit and the license check.
- `contract/probes.sql` passes 87/87 on the migrated database.
- **The black-box runner** (`--phase p3b`) reports **84 pass / 0 fail / 3 deferred** against `kufang/` `/api/v1` in `dev` and `production-test`. It reports exactly the same allowed, denied, assertion, retry and reconciliation counts as the P3b root gate: 5,146 / 1,073 / 39,747 / 14 / 0. The same 45 shared tests pass.
- **`production` profile:**
  - It refuses test hooks with the documented diagnostic.
  - The hooks-off HTTP smoke passes.
  - The operator CLI works as a non-root process with SCRAM authentication.
- **Playwright** passes at both viewports, with traces and screenshots for each page using synthetic data, and axe reports no serious or critical violations.
- **`kufang/RESULTS.md`** records:
  - counts;
  - lines of code, application vs tests;
  - cold and warm build and test times;
  - peak RSS per profile;
  - the Nuxt UI go/no-go note;
  - framework-provided vs application-owned work;
  - the dependency, license and audit summary;
  - everything not verified.
- Every server and container is stopped. Leave worktrees for root.

## Report
Use the format in `ORCHESTRATION.md`. Include:
- every worker's task ID, account and model, branch and head SHA;
- the exact commands root should run to reproduce the gate per profile;
- each worker's wall time.
