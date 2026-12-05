# Orchestrator brief: M2 — Catalog, places, people, access admin, and the first staging profile

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) verifies, reviews, merges and deploys.

**Start from:** latest `main` (M1 merged) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m2`; push it and the worker branches to `origin`. The repo is **public**: the publication rules in `AGENTS.md` apply to every commit.

## Goal
M1 delivered the foundation and the ported engine in `kufang/` (read `kufang/RESULTS.md`, `docs/project/contracts/M1.md`). M2 adds the master data and administration an operator needs before real data arrives:
- the catalog (items, categories, units and conversions, aliases and barcodes), places, people and activities, lots and serials, opening declarations;
- account, grant and scope administration with the second-approver policy;
- an **admin area** in the Inertia + Nuxt UI app (desktop and phone);
- a **staging deploy profile** that root uses to put v2 on the staging/sample host behind the existing Traefik edge (D-055).

After M2, M5 (intake and the kufang-uploads v2 path) loads real data into v2, so the master-data model must be able to hold what the uploads register holds. Read `/home/ruoshui/code/kufang-uploads/AGENTS.md` and its `docs/` read-only to check that (never run its tools; never read `credentials/` or `backups/`).

## Scope
- **Requirements** (`docs/project/REQUIREMENTS.md`): CAT-01..04, LOC-01..02, PEO-01..02, BAT-01..04, SER-01..02, SCN-01..02, OPN-01, TRF-02, ACL-01..02. SCN-03 (label printing) is R1.x: only **reserve** stable printable identifiers now.
- **Normative:** `CONTRACTS.md` v1.0.27, `contract/schema.sql` and `probes.sql`, `contracts/M1.md`, decisions D-001…D-057. The engine semantics M1 proved stay unchanged.
- **Toolchain items (D-056):** extend Larastan to `tests/` and fix its findings; persist the Pint and PHPStan caches across disposable containers.
- **Out of scope:** M3–M6 operator workflows, reports, media, notifications, the intake API (M5), GitHub Actions, and **any contact with a remote host**: you and your workers never connect to staging or production. Root deploys.

## Phase 0 (you or one worker, before parallel slices)
1. **Addendum `docs/project/contracts/M2.md`.** It covers:
   - the schema delta as migrations against the M1 schema: categories, item fields, unit categories and conversions, aliases and barcodes with persistent old identifiers, reserved printable identifiers, place hierarchy operations (create, rename, move, subdivide, storage eligibility, retire, guarded delete), members/borrowers, attribution names (recorder, handler, witness), activities and activity types, lot date corrections, opening declarations, the remembered transfer/receipt destination, account/grant/scope administration and the second-approver policy;
   - the route table: `/api/v1` JSON routes and Inertia page routes with props;
   - every rule as allowed + denied cases, error codes from CONTRACTS §3 (no new codes without a `CONTRACT ISSUE`), and which rules touch stock (opening, lot/serial corrections, retire/delete races);
   - the M2 test list, including concurrency tests for LOC-02 (retire/delete serialized against writes) and scan resolution with ambiguity (SCN-01);
   - a mapping from the kufang-uploads register fields to the M2 model (aggregate field names only, no data), with any gaps listed.
2. **Self-check before you report.** For every new rule, cite the existing contract rules and runner cases it touches and show it doesn't contradict them. (Root's lesson from D-049..D-051 and D-057: a rule that reads well alone can break an existing one.)
3. **Stop for the freeze.** Report `M2 ADDENDUM READY` with the commit SHA and wait for root to freeze it in your thread.

## Suggested slices after the freeze
Adjust if you find a better split and explain why; slices don't share files. At most 3 heavy workers at once.
- **S0 · independent tests.** Black-box Pest/HTTP cases for the stock-affecting M2 rules (OPN-01, BAT-01..04, SER-01..02, CAT-04, LOC-02 races), written **from the frozen addendum alone**, not from S1's code. Owns `kufang/tests/Feature/M2Blackbox/`.
- **S1 · catalog, places, people backend.** Modules Catalog, Places, People (and Stock where lots/serials/opening need it). Command actions with one transaction, idempotency receipt and outbox intent; query classes; allowed and denied Pest tests.
- **S2 · access admin backend + toolchain.** Access module administration (accounts, grants, scopes, second-approver policy, revocation effects on sessions and queued jobs, consistent with D-057), plus the D-056 items (Larastan on `tests/`, persisted caches).
- **S3 · admin front end.** The Nuxt UI admin area: catalog, categories, places tree, people and activities, accounts and grants; item/place/lot/serial search and scan resolution with explicit choice on ambiguity; the remembered destination in the receipt editor. Wherever M1 pages show a place or item UUID (holdings `库位编号`, draft review, pickers), show the compact code path and name instead (LOC-01); keep IDs out of operator-facing text. Playwright at 390×844 and 1440×900 with axe.
- **S4 · staging deploy profile** (owns `kufang/deploy/`, plus `kufang/run` and `scripts/m-gate.sh` changes for it). See below.

## Staging deploy profile (S4)
Root deploys this to the staging/sample host. Build it so root can run it with no edits:
- `kufang/deploy/compose.staging.yml` (a production-profile Compose project, test hooks refused):
  - web (FPM + Nginx), worker, scheduler, PostgreSQL 18 (digest-pinned, named volume), and the operator entry;
  - the web service joins the **external** network `kufang-edge` and carries Traefik labels: `traefik.enable=true`, a router on entrypoint `websecure` with `tls.certresolver=le`, `Host(\`${KUFANG_PUBLIC_HOST}\`)`, and the service port. Router and service names come from a variable;
  - Nginx trusts the forwarded client address and scheme only from the edge peer (R3-03 and the M1 trusted-proxy rule); PublicWebOrigin uses `https://${KUFANG_PUBLIC_HOST}`;
  - memory/CPU caps that fit a 2 vCPU / 3.8 GiB host shared with an ERPNext stack: **at most 1.25 GiB total** for the v2 project;
  - no published host ports; the DB is reachable only on the project network.
- `kufang/deploy/deploy.sh` with verbs `init` (generate secrets into a mode-600 `.env` on the host, never printed), `up IMAGE_TAG`, `migrate`, `status`, `logs`, `backup` (a `pg_dump` custom-format file with a timestamp), `rollback IMAGE_TAG`, and `operator …` (the M1 operator CLI). Images are built locally and moved with `docker save | ssh … docker load` by root; no registry push.
- `kufang/deploy/README.md`: the runbook root follows, step by step, including first-admin bootstrap through the operator CLI and how to remove the stack.
- **Local verification only:** bring the profile up locally with a disposable Traefik v3.7 container on a disposable `kufang2-m2-edge` network and a self-signed certificate (or plain HTTP entrypoint for the test), prove: login works through the proxy, spoofed `X-Forwarded-For`/`-Proto` from a non-edge peer is ignored, test hooks are refused, backup/restore round-trips on synthetic data, rollback works. Ports from your block only.

## Constraints
- **Frozen:** `CONTRACTS.md` v1.0.27, `contract/*.sql`, D-001…D-057, `contracts/M1.md`, and `contracts/M2.md` once frozen. Escalate gaps as `CONTRACT ISSUE`.
- **Accounts and models:** you run on `codex_ws1`. Workers use `codex_ws2`..`codex_ws5`, spread across accounts, with `gpt-6.2-sol` (reasoningEffort high); `gpt-6-luna` is fine for bounded fixes. Always `serviceTier: "priority"`. Leave the personal `codex` account for root's reviews. On a usage-limit failure, re-delegate on another account and note it.
- **Resources (hard):** WSL2, 8 CPUs, ~6 GiB RAM shared with the ERPNext dev stack you must not touch. At most 3 heavy workers and one browser suite at a time. Name containers `kufang2-m2-*` (the launcher's `KUFANG_STACK` prefix must accept `kufang2-m2-`), cap them, and remove every container, volume and network you create.
- **Ports** (127.0.0.1 only): S0 8300–8309, S1 8310–8319, S2 8320–8329, S3 8330–8339, S4 8350–8359, orchestrator 8340–8349. Never 8000, 8080, 3774, 5173.
- **Don't touch:** the ERPNext dev stack, `kufang2-proddata-*`, `/home/ruoshui/code/kufang2-data/`, the reference repos (read-only), any remote host, DNS, GitHub settings, backup storage, and `prototypes/`.
- **Fixtures:** synthetic only; no real names; generated test passwords; no secrets or `.env` committed.

## Exit gate
On `integration/m2`:
- `scripts/m-gate.sh` passes from a clean checkout in `dev`, `production-test` and `production`, including Larastan on `app`, `routes` **and `tests`**.
- **No regression:** the independent runner still reports 84/0/3 with exactly 5,146 / 1,073 / 39,747 / 14 / 0; 45 shared tests; probes 87/87.
- Every M2 rule has allowed and denied tests; S0's black-box cases pass; LOC-02 race tests pass repeatedly (state the repetition count).
- Playwright passes at both viewports for the admin flows, with screenshots, and axe reports no serious or critical violations.
- The staging profile passes its local verification above.
- `kufang/RESULTS.md` gains an M2 section: counts, LOC app vs tests, build and test times, the uploads-field mapping gaps, and what wasn't verified.
- Every server and container is stopped. Leave worktrees for root.

## Report
Use the format in `ORCHESTRATION.md`. Include every worker's task ID, account and model, branch and head SHA; the exact commands root runs for the gate per profile and for the local staging-profile verification; each worker's wall time.
