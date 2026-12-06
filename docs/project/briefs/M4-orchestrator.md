# Orchestrator brief: M4 — Reports, exports, media, notifications

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) freezes the addendum, verifies, reviews, merges and deploys.

**Start from:** latest `main` (M3 merged, `ebf3c8a` or later) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m4`, and push it and the worker branches to `origin`. This repo is **public**: the publication rules in `AGENTS.md` apply to every commit.

## Goal
v2 runs on staging with real master data and the M3 operator workflows. M4 adds what managers and volunteers use to see and share the state of the store:
- a dashboard and browse views;
- historical and reconciliation reports;
- spreadsheet, CSV and print exports as queued jobs;
- saved views;
- item covers and galleries with derivatives and safe cleanup;
- an in-app inbox with optional Web Push and an opt-in daily expiry digest.

All of it is in Chinese and works on desktop and phone.

## Scope
- **Requirements** (`docs/project/REQUIREMENTS.md`, R1 rows only):
  - REP-01..06 and REP-08 (REP-07 is Rejected);
  - MED-01, MED-02, MED-04 (MED-03 landed in M5; reuse its associations);
  - NOT-01 (NOT-02 is Rejected);
  - IMP-05.
  Skip any row whose release column isn't R1, and list what you skipped.
- **Also in M4:** RN-STG-04 from `docs/project/REVIEW_FINDINGS.md`.
  - The single image-decoder permit in `Domain/Media` is taken with a non-blocking `flock`, so an upload during a busy thumbnail job gets an unlogged `503 RETRYABLE`.
  - Fix it within the media work (for example a bounded wait or a fair queue, plus logging), with tests.
- **Already settled (don't reopen):** REQ-REP-02's history question is answered by D-017 (P2R-10): reports show effective history including current corrections, and every export stores a snapshot manifest (query, as-of, row count, digest). Reproducing the state known at a past run is done through that stored manifest and artifact, not a second history mode. D-011 settles events dated before a later count. Cite these in the addendum.
- **Open question to settle in the addendum as a `CONTRACT ISSUE`.** Propose an answer; root rules at the freeze.
  - `REQUIREMENTS.md`, the DECISION NEEDED on REQ-MED-02: the retention rules for superseded evidence, which the focused UI and API still need. Start from what M3 (`contracts/M3.md` E/F) and M5 (D-063, cover supersession keeps history) already fixed.
- **Phone:** exports and bulk import are exempt from phone acceptance (D-012). Dashboard, browse views, saved views, galleries and the inbox are not.
- **Normative:**
  - `CONTRACTS.md` v1.0.28, `contract/schema.sql` and `probes.sql`;
  - `contracts/M1.md`, `M2.md`, `M5.md` and `M3.md`;
  - decisions D-001…D-068.
  The engine semantics stay unchanged. Reports read posted effects; they never post stock.
- **Out of scope:**
  - M6 hardening (RN-STG-01..03, load and PITR drills, the D-066/D-068 backlogs);
  - Kufang Capture and kufang-uploads;
  - any remote host or real push service. Root deploys and tests real push on staging.

## Phase 0 (you or one worker, before parallel slices)
1. **Addendum `docs/project/contracts/M4.md`:**
   - **Reports:**
     - each view as a page/route table (Inertia props, `/api/v1` routes) with filters, sort, grouping, paging and totals;
     - the dashboard summaries and their drill-down links;
     - the historical cutoff (REP-02), and read-only behaviour in that view;
     - the reconciliation identity (REP-03): opening + incoming − outgoing ± adjustments = closing per stock unit, and touched quantity separate from net change, with each operation counted once;
     - visible row restrictions and view-to-view carry-over (REP-06).
   - **Exports (REP-04/05, IMP-05):**
     - XLSX, CSV and printable formats; column order; Chinese headers; per-unit totals; grouping and outlines; numeric cells; size and row caps;
     - the queued job lifecycle: progress, retry, reload recovery;
     - the archive with originals and optional deduplicated attachments;
     - authorization rechecked at execution and at download;
     - spreadsheet safety: formula-like text stays inert, only system-generated links, macro-enabled and oversized input rejected within bounded resources;
     - the library choice and its license.
   - **Saved views (REP-08):** personal and named; relative periods resolved at run time; stale-edit protection by version; current authorization on every run.
   - **Media (MED-01/02/04):**
     - explicit cover and gallery order; originals preserved; derivative sizes; private delivery;
     - attachment identity separate from byte deduplication;
     - access through the attachment and its parent;
     - reference-aware cleanup of originals and derivatives after the last retained reference;
     - the RN-STG-04 fix.
   - **Notifications (NOT-01):**
     - inbox records for movement, correction, count and export results;
     - Web Push with VAPID: key generation and storage through the operator CLI/deploy secrets, per-device subscription, a test notification, and authorization rechecked at send time;
     - the opt-in daily expiry digest, off by default;
     - the delivery worker's durability.
   - **Rules:** each rule with allowed and denied cases and error codes from CONTRACTS §3. No new codes without a `CONTRACT ISSUE`.
   - **Test list:**
     - export parity (totals, grouping and headers match the on-screen view);
     - formula injection;
     - authorization revoked between queueing and download;
     - historical cutoff boundaries (loan, damage, expiry);
     - derivative generation and cleanup with shared bytes;
     - push delivery against a local mock push service;
     - phone flows at 390×844.
2. **Self-check:** for every new rule, cite the contract rules and runner cases it touches and show no contradiction (the lesson of D-049..D-051, D-057).
3. **Stop for the freeze:** report `M4 ADDENDUM READY` with the commit SHA, and wait for root in your thread.

## Suggested slices after the freeze
Slices don't share files. Shared front-end primitives (table, filter and export components, layout tokens) have one owner. Adjust the split if another one is better, and explain why.
- **S0 · independent tests:** black-box Pest/HTTP cases written from the frozen addendum alone. They cover reconciliation, export totals, the historical cutoff, authorization at execution and download, media cleanup with shared bytes, and push authorization. Owns `kufang/tests/Feature/M4Blackbox/`.
- **S1 · reports:** dashboard, browse views, historical cutoff, reconciliation, saved views (REP-01/02/03/06/08), and the shared table/filter components.
- **S2 · exports:** the XLSX/CSV/print exporters, queued jobs and archive, and spreadsheet safety (REP-04/05, IMP-05).
- **S3 · media:** covers, galleries, derivatives, dedup-aware cleanup (MED-01/02/04), and RN-STG-04.
- **S4 · notifications:** inbox, Web Push (VAPID) and the expiry digest (NOT-01), with a local mock push service for tests.

## Constraints
- **Frozen:**
  - `CONTRACTS.md` v1.0.28 and `contract/*.sql`;
  - D-001…D-068;
  - `contracts/M1.md`, `M2.md`, `M5.md` and `M3.md`;
  - `contracts/M4.md` once frozen.
  Escalate gaps as `CONTRACT ISSUE`.
- **Accounts and models:**
  - You run on `codex_ws5`. Spread workers across `codex_ws1`..`codex_ws4`. The personal account is reserved for root's reviews.
  - Credits refill on a 5-hour window. On a usage-limit failure, re-delegate on another workspace account and note it.
  - Use `gpt-6.2-sol` with reasoningEffort high; `gpt-6-luna` is fine for bounded fixes. Always `serviceTier: "priority"`.
- **Resources (hard):**
  - WSL2, 12 CPUs, about 7.5 GiB available, shared with the ERPNext dev stack you must not touch.
  - **At most 5 heavy workers at once, one browser suite and one benchmark at a time.**
  - Don't start a stack while `free -m` shows less than 1 GiB available.
  - Name containers `kufang2-m4-*`, and add `kufang2-m4-` to the `KUFANG_STACK` prefix check in `kufang/run` and `scripts/m-gate.sh`.
  - Cap containers (app ≤768m, db ≤384m, runner ≤512m), and remove everything you create.
  - Workers whose sandbox has no network must say which gate steps (builds, audits) didn't run.
- **No external services:** tests never contact real push services, CDNs or remote hosts. Use a local mock push endpoint inside the test stack.
- **Ports (127.0.0.1 only):** S0 8300–8309, S1 8310–8319, S2 8320–8329, S3 8330–8339, S4 8350–8359, orchestrator 8340–8349. Never 8000, 8080, 3774 or 5173.
- **Don't touch:**
  - the ERPNext dev stack, `kufang2-proddata-*` and `/home/ruoshui/code/kufang2-data/`;
  - the reference repos, any remote host, DNS, GitHub settings and backup storage;
  - `prototypes/`.
- **Fixtures:** synthetic only, with no real names and generated test passwords.

## Exit gate
On `integration/m4`:
- `scripts/m-gate.sh` passes from a clean checkout in `dev`, `production-test` and `production`.
- **No regression:**
  - the runner reports 84/0/3 with exactly 5,146 / 1,073 / 39,747 / 14 / 0;
  - 45 shared tests and probes 87/87;
  - the M1, M2, M3 and M5 Pest and Playwright suites still pass (M3 baseline: Pest 347, Playwright 110).
- Every M4 rule has allowed and denied tests, and S0 passes. State the repeat count for any concurrency test.
- **Export parity:** an exported XLSX and CSV match the on-screen totals, grouping and Chinese headers for the same filters, and formula-like text stays inert.
- **Playwright:** every M4 view and flow completes at 390×844 and 1440×900, with screenshots, and axe reports no serious or critical violations.
- **Push:** a test notification is delivered through the local mock push service, and revoked access stops delivery.
- `kufang/RESULTS.md` gains an M4 section: counts, LOC, timings, skipped non-R1 rows, and what wasn't verified.
- Every server and container is stopped. Leave the worktrees for root.

## Report
Use the format in `ORCHESTRATION.md`. Include:
- every worker's task ID, account, model, branch, head SHA and wall time;
- the exact commands root runs for the gate per profile;
- the release notes root needs for the staging upgrade: migrations, new settings and secrets (VAPID keys), worker or scheduler changes, and any data step.
