# AGENTS.md — rules for every agent working in this repository

Kufang v2: a planned clean-slate rewrite of Kufang (temple inventory, asset management and equipment
lending), currently built on ERPNext/Frappe as the `temple_inventory` app. This repository holds the
**investigation package** (research, audits, disposable prototypes, benchmarks, architecture decisions).
**Production application code is now authorized (D-046) on Laravel PHP (D-045). Prototypes stay disposable; see the
implementation plan in `docs/investigation/16-implementation-plan.md`** and `docs/project/DECISIONS.md`.

**This repository is PUBLIC on GitHub** (D-004). Everything committed is world-readable.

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
- Data-entry workspace (private repo): `/home/ruoshui/code/kufang-uploads` — how real data was collected
  and imported (Capture → batches → importer → production), the master register, reconciliations.
  Read its `AGENTS.md` and `docs/`. Never run its tools (`tools/remote.sh`, importer); never read
  `credentials/` or `backups/`.
- Production data copies (D-005) live **outside this repo** under `/home/ruoshui/code/kufang2-data/`
  and in the `kufang2-proddata-*` container. Only root restores or refreshes them. Delegates may run
  read-only aggregate SQL when their brief says so.
- **Never** edit, commit, migrate, reset, restart or rebuild anything in those repos or in the running
  `temple_inventory_wsl-*` Docker stack. Read-only SQL (`SELECT`) against `development.localhost` is allowed.
- **Never** contact staging, production, the VPS, DNS, GitHub settings, or backup storage. Only root deploys to the
  staging/sample server (D-055).
- **Exception (D-055):** an M5 worker whose brief says so may add the parallel v2 path to `kufang-uploads` on its
  own branch, in new files only, leaving the ERPNext importer and workflow unchanged. Kufang Capture stays unchanged.

## Evidence standard
- Every claim cites evidence: `path:line` in a repo, an upstream source path, a command with its output,
  or an official URL with the version it applies to. Version-specific official docs beat blog posts.
- Label every statement as **Verified** (you checked it), **Assumption**, **Hypothesis** or
  **Recommendation**. Never present an unverified claim as fact.

## Publication rules
- Never commit secrets, `.env` files, keys, tokens, passwords from the reference repos, or real personal
  data (donor/borrower/user names, phone numbers, emails, addresses). Never commit production dumps,
  extracts, photos or row-level production data. Aggregate counts and item-category statistics are fine;
  generic item names (e.g. a costume type) are fine.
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
