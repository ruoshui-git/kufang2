# Orchestrator brief: M5 — Intake API and the parallel kufang-uploads v2 path

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) freezes the addendum, verifies, reviews, merges and deploys.

**Start from:** latest `main` (M2 merged, `55d6e5d` or later) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m5`; push it and the worker branches to `origin`. This repo is **public**: the publication rules in `AGENTS.md` apply to every commit.

## Goal
v2 runs on staging beside ERPNext (D-055). M5 lets the existing data-entry workflow in `kufang-uploads` feed v2 **in parallel** with its ERPNext importer. One reviewed batch can then be applied to ERPNext as today and to v2 as well. Concretely:
- a token-authenticated agent API `/api/v1/intake` in `kufang/`: preview without writes, atomic apply of an approved versioned plan, idempotent replay, expected-baseline checks;
- an **importer client** `tools/uploads-v2/` in this repo (Python, uv) that reads the uploads package and batch format and drives that API;
- a thin **v2 path in `kufang-uploads`**, in new files on a branch, that runs the client for a batch and records the v2 run beside the ERPNext runs;
- a **local repopulation rehearsal** (INTK-09) from the current uploads data into a fresh local v2, reconciled against the uploads register. Only aggregates are committed in this repo.

## Scope
- **Requirements** (`docs/project/REQUIREMENTS.md`): IMP-01..04, INTK-01..09, MED-03, OPN-03. Transaction-mode cases that need M3 operations (INTK-06's adjustment in a live room, INTK-07's issues and transfers) are specified now and implemented with M3. Commissioning mode, which uploads uses today, is complete in M5.
- **Normative:**
  - `CONTRACTS.md` v1.0.28, especially the commissioning replacement rule (`/openings/replace`, D-011, D-016);
  - `contract/schema.sql` and `probes.sql`;
  - `contracts/M1.md` and `contracts/M2.md`;
  - decisions D-001…D-062.

  The engine semantics stay unchanged. Intake composes existing commands (catalog writes, opening replacement, go-live, media association); it does not post stock any other way.
- **The uploads side (read-only reference):**
  - Read `/home/ruoshui/code/kufang-uploads/AGENTS.md` and `docs/` (`package-format.md`, `app-model.md`, `workflow.md`, `naming.md`, `environment.md`) and the importer source in `tools/kufang_import/` to learn the package, batch, register and reconciliation formats.
  - Never run `tools/remote.sh`, the ERPNext importer, `export-catalog`, or anything that contacts a host. Never read `credentials/` or `backups/`.
  - The photos repo `/home/ruoshui/code/kufang-capture-photos` is read-only too.
- **Out of scope:**
  - M3 operator workflows, M4 reports, M6 hardening;
  - Kufang Capture (unchanged);
  - the ERPNext importer and workflow (unchanged);
  - any remote host. Root applies batches to staging.

## Phase 0 (you or one worker, before parallel slices)
1. **Addendum `docs/project/contracts/M5.md`.** It covers:
   - **Auth:** intake tokens. They are created and revoked only through the operator CLI (as for accounts in D-058 C1). Each token is bound to an account, stored as a hash, and grants nothing beyond that account's current grants. State the rate and size limits.
   - **Plan format:** a versioned, approved plan with the approval evidence, catalog changes, per-room complete targets with expected room revision or digest, observations, evidence files by content hash, and media associations.
   - **Endpoints:** preview (no writes, row warnings, explicit skips) and apply (one transaction or a recoverable outcome; identical replay writes zero; stale baseline → the existing conflict codes); status of an accepted plan after an ambiguous response; go-live per room. Published limits (IMP-04).
   - **Schema delta:** collections and observations with stable IDs, source text and revision, content hashes, observation status (imported, photo-only, excluded, deferred, pending), the plan and approval record, the evidence links (IMP-03, INTK-01/04), and media associations (MED-03: cover, gallery, reference-only).
   - **Mapping:** from the uploads package and register fields to this model (field names only, no data), including units (个 / lb per uploads rule 6), lots by expiry date, pack size in product identity, and month-only expiry (INTK-03). List the gaps.
   - **Open decision:** the open question in `REQUIREMENTS.md` on serial-tracked commissioning targets and effective times for reopened or multi-date rooms (INTK-07/08). Propose an answer as a `CONTRACT ISSUE` for root.
   - **Rules:** each rule with allowed and denied cases and error codes from CONTRACTS §3 (no new codes without a `CONTRACT ISSUE`), and which rules touch stock.
   - **Test list:** concurrency (apply vs an operator write in the same room; two applies of one plan; apply vs go-live), interruption and retry, and limits just inside and outside.
2. **Self-check:** for every new rule, cite the contract rules and runner cases it touches and show no contradiction (lesson of D-049..D-051, D-057).
3. **Stop for the freeze:** report `M5 ADDENDUM READY` with the commit SHA and wait for root in your thread.

## Suggested slices after the freeze
Slices don't share files. At most 3 heavy workers at once.
- **S0 · independent tests:** black-box Pest/HTTP cases for every stock-affecting intake rule (OPN-03, IMP-02, INTK-05/06/08, replay, stale baseline, interruption), written from the frozen addendum alone. Owns `kufang/tests/Feature/M5Blackbox/`.
- **S1 · intake backend:** the Intake module in `kufang/app/Domain/Intake`, migrations, the operator token commands, routes and allowed/denied Pest tests.
- **S2 · importer client:** `tools/uploads-v2/` (Python ≥3.13, uv, typed, tests with pytest against synthetic fixtures). Commands:
  - `plan`: build a v2 plan from a batch directory and the register;
  - `preview`;
  - `apply`, with the approval reference;
  - `status`;
  - `reconcile`: v2 totals vs the uploads register, by item and room, aggregate output.

  It reads the token and base URL from the environment or a file path given on the command line, and never prints the token. Synthetic fixtures only in this repo.
- **S3 · uploads v2 path:** a branch `v2-path` in `/home/ruoshui/code/kufang-uploads`, **new files only** (AGENTS.md exception D-055):
  - a wrapper under `tools/v2/` that runs the client for a batch and writes its JSON under `batches/<batch>/runs/v2-<env>/<UTC>/`;
  - `docs/v2-path.md`, the runbook: staging first; the credential file `credentials/v2-<env>.env` created by root; never production v2 until the owner approves.

  Don't modify any existing file there, and don't commit data or credentials. Commit on that branch and **don't push it**. Root reviews and merges it.
- **S4 · rehearsal (after S1 and S2):** a fresh local v2 stack (ports from your block). Replay every current uploads batch through the client, in batch order, then `reconcile`.
  - Commit the aggregate report only: item and room counts, quantity totals by unit, the count of observations by status, mismatches with reasons, timings.
  - Raw outputs stay outside this repo under `/home/ruoshui/code/kufang2-data/m5-rehearsal/`. Root authorizes S4 to create and write that one directory; it is outside every repo and never published.

## Constraints
- **Frozen:** `CONTRACTS.md` v1.0.28, `contract/*.sql`, D-001…D-062, `contracts/M1.md`, `contracts/M2.md`, and `contracts/M5.md` once frozen. Escalate gaps as `CONTRACT ISSUE`.
- **Accounts and models:**
  - You run on `codex_ws5`. Workers use `codex_ws3` and `codex_ws4` (`codex_ws1`, `codex_ws2` and the personal account are out of credits or limited).
  - Use `gpt-6.2-sol` with reasoningEffort high; `gpt-6-luna` is fine for bounded fixes. Always `serviceTier: "priority"`.
  - On a usage-limit failure, re-delegate on another working account and note it.
- **Resources (hard):**
  - WSL2, 8 CPUs, ~6 GiB RAM shared with the ERPNext dev stack you must not touch.
  - At most 3 heavy workers and one browser suite at a time.
  - Name containers `kufang2-m5-*`; the launcher's `KUFANG_STACK` prefix check must accept `kufang2-m5-`, so add that in `kufang/run` and `scripts/m-gate.sh`.
  - Cap containers and remove everything you create.
- **Ports (127.0.0.1 only):** S0 8300–8309, S1 8310–8319, S2 8320–8329, S3 8330–8339, S4 8350–8359, orchestrator 8340–8349. Never 8000, 8080, 3774, 5173.
- **Don't touch:**
  - the ERPNext dev stack, `kufang2-proddata-*` and production data copies;
  - any remote host, DNS, GitHub settings, backup storage;
  - `prototypes/`;
  - Kufang Capture;
  - existing files in `kufang-uploads`.
- **Privacy:** real uploads data (item names from the register are fine only as generic categories; never people's names, phones, addresses) never enters this repo. Fixtures are synthetic.

## Exit gate
On `integration/m5`:
- `scripts/m-gate.sh` passes from a clean checkout in `dev`, `production-test` and `production`.
- **No regression:** the runner reports 84/0/3 with exactly 5,146 / 1,073 / 39,747 / 14 / 0; 45 shared tests; probes 87/87; M1 and M2 Pest and Playwright suites still pass.
- Every M5 rule has allowed and denied tests. S0 passes. Concurrency tests pass repeatedly (state the count).
- The client's tests pass. Its `--help` and the runbook match.
- The rehearsal report shows the reconciliation against the uploads register with zero unexplained mismatches, and identical replay of the whole dataset writes zero.
- `kufang/RESULTS.md` gains an M5 section: counts, LOC, timings, the mapping gaps, what wasn't verified.
- The `kufang-uploads` branch `v2-path` exists locally with only new files. Report its head SHA.
- Every server and container is stopped. Leave worktrees for root.

## Report
Use the format in `ORCHESTRATION.md`. Include:
- every worker's task ID, account, model, branch, head SHA and wall time;
- the exact commands root runs for the gate per profile, for the client tests and for the rehearsal;
- the steps root follows to apply one batch to v2 staging.
