# AGENTS.md — rules for every agent working in this repository

Kufang v2: a planned clean-slate rewrite of Kufang (temple inventory, asset management and equipment
lending), currently built on ERPNext/Frappe as the `temple_inventory` app. This repository holds the
**investigation package** (research, audits, disposable prototypes, benchmarks, architecture decisions).
Private repository. **No production application code is written here until the owner approves the
architecture and implementation plan** (see `docs/project/DECISIONS.md`).

## Sources of truth (read before changing anything)
1. `docs/project/PROJECT_STATE.md` and `docs/investigation/PLAN.md`: current phase and workstreams.
2. `docs/project/DECISIONS.md` (D-001…). Don't contradict a decision. If one seems wrong, stop and report.
3. `docs/project/CONTRACTS.md` once it exists. **CONTRACTS.md is frozen.** Never change it without root
   approval. If it's wrong or missing something, stop and report a `CONTRACT ISSUE`.
4. `docs/project/ORCHESTRATION.md`: roles, branches, briefs and reports for orchestrators and workers.

If these are ambiguous for your task, **ask in your report instead of guessing**.

## Reference systems (read-only for every agent)
- Existing app: `/home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory`
  (its `AGENTS.md` explains layout). Upstream sources: `.../frappe-bench/apps/frappe` (v16.51.0),
  `.../frappe-bench/apps/erpnext` (v16.50.0).
- Kufang Capture: `/home/ruoshui/code/kufang-capture`.
- **Never** edit, commit, migrate, reset, restart or rebuild anything in those repos or in the running
  `temple_inventory_wsl-*` Docker stack. Read-only SQL (`SELECT`) against `development.localhost` is allowed.
- **Never** contact staging, production, the VPS, DNS, GitHub settings, or backup storage.

## Evidence standard
- Every claim cites evidence: `path:line` in a repo, an upstream source path, a command with its output,
  or an official URL with the version it applies to. Version-specific official docs beat blog posts.
- Label every statement as **Verified** (you checked it), **Assumption**, **Hypothesis** or
  **Recommendation**. Never present an unverified claim as fact.

## Publication rules
- Never commit secrets, `.env` files, keys, tokens, passwords from the reference repos, or real personal
  data (donor/borrower names, phone numbers, emails). Aggregate counts are fine.
- No host-specific values (IPs, hostnames of production, T3 environment/project IDs) in committed docs;
  put them in git-ignored `*.local.md`.

## Environment
- WSL2 Ubuntu, 8 CPUs, ~6 GB RAM shared with the running ERPNext dev stack. No host PHP/Rust/Go/psql:
  run toolchains and PostgreSQL in Docker containers you name `kufang2-<task>-*` and remove when done.
- **Reserved ports:** 8000, 8080 (ERPNext dev), 3774, 5173. Each worker uses its own block
  `8300 + 10 × n`, bound to 127.0.0.1.
- **Resources:** at most one browser suite and one benchmark at a time; stop every container and
  server you start; cap containers with `--memory`/`--cpus` when benchmarking alongside other work.

## Git workflow
- Research delegates in the shared checkout write only their owned files and **do not commit**; root commits.
- Worktree workers commit on their own `t3/*` branch. No force pushes or history rewrites.

## Quality bar
- Prototypes: every invariant and policy has tests for allowed **and** denied cases, run against real
  PostgreSQL. Benchmarks are reproducible from a committed script.
- Report honestly: what you ran, counts, what you did not verify, and open questions.
