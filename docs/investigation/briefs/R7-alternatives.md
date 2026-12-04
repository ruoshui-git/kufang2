# R7: Is there better technology than Laravel for Kufang v2? (fair head-to-head)

Follow `_common.md` in this folder first. **Owned output:** `docs/investigation/D2-stack-alternatives.md`. Disposable containers `kufang2-r7-*` (≤1 GiB, removed after) and scratch `scratch/r7/` allowed.

## Why
The owner asks whether anything beats Laravel PHP / Laravel Rust for this project. D (`D-backend-tech.md`) screened alternatives in one short table; P1R-2 kept Django 5.2 LTS as a credible fallback. Do a fair, evidence-based comparison. "Laravel is preferred" must not bias the evaluation; equally, don't recommend novelty.

## Fixed context (binding)
- Decisions D-001…D-016 in `docs/project/DECISIONS.md` (esp. D-007 login with optional TOTP + optional passkeys; D-009 multi-user; D-010 PostgreSQL 18.7, transactional outbox, timestamptz; D-013 production needs a published stable support policy; MIT/free libraries; D-014/D-015 small self-hosted VPS with Docker Compose + Traefik).
- Domain: `G-domain-model.md` (append-only ledger + projections, heavy reliance on PostgreSQL constraints and explicit row locking), `G-invariants.md`, `docs/project/REQUIREMENTS.md`.
- Frontend direction: Vue 3 + Inertia (or equivalent server-driven SPA), Chinese UI, mobile-first.
- Owner context: sole developer today, building with AI coding agents (Claude/Codex); existing codebase is Python (Frappe) + Vue/TypeScript.
- Priorities: correctness > maintainability > UX > dev productivity > performance > extensibility.

## Candidates (stable lines only for production eligibility; verify current versions from registries)
Laravel PHP 13 (baseline); Django 5.2 LTS (+ django-allauth MFA, Inertia/Vue adapter or django-vite); Rails 8.1 (+ Inertia Rails); a TypeScript full-stack option (AdonisJS current major with official Inertia + Lucid/Kysely, and one alternative such as NestJS/Hono + Drizzle/Kysely if materially different); ASP.NET Core 10 LTS (+ EF Core); Phoenix/Elixir (LiveView instead of Inertia). Include Laravel Rust/Go only as non-production references.

## Compare on (evidence per cell; mark Verified/Assumption)
1. Correctness tooling for *our* engine: transactions + savepoints, `SELECT … FOR UPDATE` / `SKIP LOCKED`, deadlock/serialization retry, exact decimals end to end (DB → language → JSON), timestamptz handling, PostgreSQL constraint/exclusion/partial-index support in migrations, raw SQL escape hatches.
2. Type safety and static analysis; end-to-end type generation to the Vue frontend.
3. Auth meeting D-007 out of the box (password, TOTP, recovery, passkeys), authorization policies, CSRF/session security.
4. Background jobs on PostgreSQL without Redis, scheduler, outbox fit.
5. Inertia/Vue integration quality (official vs community adapter, v3 support) or equivalent.
6. Ecosystem for our needs: image processing/thumbnails, XLSX import/export with formula-injection safety, file storage, audit log, backups.
7. Testing: real-PostgreSQL integration tests, parallel test DBs, property-based testing library, concurrency testing.
8. Support policy, release cadence, upgrade pain history, security track record.
9. Runtime footprint on a 2 vCPU / ~3.5 GiB VPS (measured data where available; you may measure hello-world + one DB transaction RSS in capped containers for 2–3 candidates if cheap).
10. AI-agent productivity: training-data prevalence, official agent docs/MCP/llms.txt, how often agents produce correct idiomatic code (cite evidence; mark opinion as Hypothesis).
11. Fit with owner's existing skills (Python/Frappe, Vue/TS) and maintainability by one person.

## Output
A scored matrix (weights from the priority order, weights stated), a narrative per candidate (strongest argument for, decisive weakness), and a verdict: does any candidate **clearly** beat Laravel PHP for us? If a candidate is close, recommend whether it deserves a slot in the P3 prototype comparison (cost: one more implementation of the frozen contract) and what single experiment would decide it. Final message: verdict + top reasons + open questions for the owner.
