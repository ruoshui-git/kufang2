# Orchestrator brief: M3 — Operator workflows and audit

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) freezes the addendum, verifies, reviews, merges and deploys.

**Start from:** latest `main` (M5 merged, `1931e3f` or later) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m3`; push it and the worker branches to `origin`. This repo is **public**: the publication rules in `AGENTS.md` apply to every commit.

## Goal
v2 runs on staging with real master data and commissioning stock (M5, D-065). M3 makes it usable day to day. Operators on desktop and phone complete every R1 stock workflow in Chinese:
- receive, issue, transfer, damage and repair release, reviewed count adjustments;
- loans and settlements;
- counts;
- drafts that autosave across devices;
- audit history, corrections and printing.

M3 also lets a room go live from the UI, because ordinary operations need live rooms. And it adds the agent API's transaction mode for live rooms (INTK-06/07), which M5 deferred.

## Scope
- **Requirements** (`docs/project/REQUIREMENTS.md`, rows marked **R1** only):
  - RCV-01..03, ISS-01, TRF-01, DMG-01, ADJ-01, LOAN-01..06, CNT-01..05, DRF-01, AUD-01, AUD-04, AUD-05, PRN-01, UX-01..02;
  - the transaction-mode cases of INTK-06 and INTK-07.

  Skip any row in those ranges whose release column isn't R1, and list what you skipped.
- **M3 backlog (must land):**
  - `docs/project/REVIEW_FINDINGS.md` M2R6-01..05 and the two pre-existing M2R6 editor items;
  - RN-M2-01 (holdings columns wrap per character);
  - RN-M2-02 (the account page shows `./kufang/run` commands; show the command for the running profile, the deploy `operator` verb on staging).
- **Editor rules:** every draft editor follows D-062 rules 1–5. Put them in the shared `editorAsync.ts` layer rather than reimplementing them per page.
- **Room go-live:** a UI for the existing native go-live command. It needs the `commission` grant, shows a confirmation that the change is permanent, and gives a clear message when a room isn't ready (no opening).
- **Agent transaction mode (INTK-06/07):** a versioned intake schema that pins each affected place and operation basis and reuses the native live commands. It covers:
  - untracked recount through native count preview and confirm;
  - untracked direct transfer;
  - lot-specific issue;
  - unsupported allocations, including serial movements, rejected before any effect.

  `contracts/M5.md`'s matrix is the starting point.
- **Normative:**
  - `CONTRACTS.md` v1.0.28, `contract/schema.sql` and `probes.sql`;
  - `contracts/M1.md`, `contracts/M2.md` and `contracts/M5.md`;
  - decisions D-001…D-066.

  The engine semantics stay unchanged. M3 builds workflows on the native commands M1 ported; it doesn't change how stock posts.
- **Out of scope:**
  - M4 reports, exports, media galleries, notifications;
  - M6 hardening (RN-STG-01..04, the D-066 builder backlog);
  - Kufang Capture and kufang-uploads;
  - any remote host. Root deploys.

## Phase 0 (you or one worker, before parallel slices)
1. **Addendum `docs/project/contracts/M3.md`.** It covers:
   - **Workflows:** each one as a page/route table (Inertia pages with props, `/api/v1` routes), mapped to the native commands it calls, with allowed and denied cases and error codes from CONTRACTS §3. No new codes without a `CONTRACT ISSUE`.
   - **Draft lifecycle (DRF-01):** server drafts autosave when valid; incomplete recovery data stays in the browser and is isolated per account; conflicts across devices are resolved by version.
   - **Audit (AUD-01/04/05):** what operators see for draft, posted, cancelled and corrected states; correction lineage; retention rules.
   - **Printing (PRN-01):** Letter layouts and the queued PDF.
   - **Go-live UI.**
   - **Transaction-mode intake:** schema v2 for intake, with its rules and its interaction with the M5 rules.
   - **Test list:** concurrency (overdraw races on issue/transfer/loan, count recheck vs a posting, draft autosave from two devices, go-live vs an intake apply), and the phone flows at 390×844.
2. **Self-check:** for every new rule, cite the contract rules and runner cases it touches and show no contradiction (lesson of D-049..D-051, D-057).
3. **Stop for the freeze:** report `M3 ADDENDUM READY` with the commit SHA and wait for root in your thread.

## Suggested slices after the freeze
Slices don't share files. At most 4 heavy workers at once (raised from 3 on 2026-12-05 after measuring host headroom), and one browser suite at a time.
- **S0 · independent tests:** black-box Pest/HTTP cases for the stock-affecting M3 rules and the transaction-mode intake, written from the frozen addendum alone. Owns `kufang/tests/Feature/M3Blackbox/`.
- **S1 · movement workflows:** receipt, issue, transfer, damage/repair release, reviewed adjustments, go-live UI.
- **S2 · loans and counts:** checkout with or without a due date, multi-borrower settlement, count sessions with paging-safe observations and recheck on confirm.
- **S3 · drafts, audit, print:** autosave across devices, the history/correction views, Letter print and queued PDF, plus the M2R6 backlog in the shared editor layer.
- **S4 · intake transaction mode:** the Intake module and the client (`tools/uploads-v2`), with tests.

Adjust the split if another one is better, and explain why. Shared front-end primitives (`editorAsync.ts`, layout tokens) have one owner.

## Constraints
- **Frozen:** `CONTRACTS.md` v1.0.28, `contract/*.sql`, D-001…D-066, `contracts/M1.md`, `M2.md`, `M5.md`, and `contracts/M3.md` once frozen. Escalate gaps as `CONTRACT ISSUE`.
- **Accounts and models:**
  - You run on `codex_ws5`. Workers use `codex_ws3` and `codex_ws4`. `codex_ws1` and `codex_ws2` are out of credits, and the personal account is reserved for root's reviews.
  - `gpt-6.2-sol` with reasoningEffort high; `gpt-6-luna` is fine for bounded fixes. Always `serviceTier: "priority"`.
  - On a usage-limit failure, re-delegate on another working account and note it.
- **Resources (hard):**
  - WSL2, 8 CPUs, ~6 GiB RAM shared with the ERPNext dev stack you must not touch.
  - Name containers `kufang2-m3-*`. Add `kufang2-m3-` to the `KUFANG_STACK` prefix check in `kufang/run` and `scripts/m-gate.sh`.
  - Cap containers and remove everything you create.
  - Workers whose sandbox has no network must say which gate steps (builds, audits) didn't run.
- **Ports** (127.0.0.1 only): S0 8300–8309, S1 8310–8319, S2 8320–8329, S3 8330–8339, S4 8350–8359, orchestrator 8340–8349. Never 8000, 8080, 3774, 5173.
- **Don't touch:**
  - the ERPNext dev stack, `kufang2-proddata-*`, `/home/ruoshui/code/kufang2-data/`;
  - the reference repos, any remote host, DNS, GitHub settings, backup storage;
  - `prototypes/`.
- **Fixtures:** synthetic only; no real names; generated test passwords.

## Exit gate
On `integration/m3`:
- `scripts/m-gate.sh` passes from a clean checkout in `dev`, `production-test` and `production`.
- **No regression:** the runner reports 84/0/3 with exactly 5,146 / 1,073 / 39,747 / 14 / 0; 45 shared tests; probes 87/87; M1, M2 and M5 Pest and Playwright suites still pass.
- Every M3 rule has allowed and denied tests. S0 passes. Concurrency tests pass repeatedly (state the count).
- **Playwright:** every R1 workflow completes at 390×844 and 1440×900, with screenshots, and axe reports no serious or critical violations. The D-062 editor rules each have a regression test, and so do M2R6-01..05.
- **Print:** a smoke test (Letter layout and queued PDF).
- `kufang/RESULTS.md` gains an M3 section: counts, LOC, timings, skipped non-R1 rows, what wasn't verified.
- Every server and container is stopped. Leave worktrees for root.

## Report
Use the format in `ORCHESTRATION.md`. Include:
- every worker's task ID, account, model, branch, head SHA and wall time;
- the exact commands root runs for the gate per profile;
- the release notes root needs for the staging upgrade: migrations, new settings, and any data step for the live rooms.
