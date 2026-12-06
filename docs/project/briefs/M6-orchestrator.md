# Orchestrator brief: M6 — Release readiness

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) freezes the addendum, verifies, reviews, merges and deploys.

**Start from:** latest `main` (M4 and the RN-STG-05 fix merged, `3cd6210` or later) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m6`, and push it and the worker branches to `origin`. This repo is **public**: the publication rules in `AGENTS.md` apply to every commit.

## Goal
v2 runs on staging with real master data and every R1 feature (M1–M5, M3, M4). M6 makes it releasable and hands it over:
- it survives load on the staging resource envelope without losing work;
- it can be backed up continuously and restored to a point in time within RPO 15 min / RTO 2 h, database and media together;
- a release from one version to the next is safe while a job is leased;
- it is hardened (security headers, edge trust, DB health, the open review backlog);
- it passes an accessibility pass;
- an operator can run it from the runbook.

The scope and its adaptations are fixed by **D-072**. Read it first.

## Scope
- **Requirements** (`docs/project/REQUIREMENTS.md`): REQ-OPS-01..05.
- **Dropped P3c checks (D-045)**, which are the runner's three deferred cases. They become M6 drills on the real app. Map each drill to its case name and the INV/ADV IDs in `prototypes/shared/src/p3a/__main__.py` (`P3B_DEFERRED`):
  - `paired-capped-load`: a capped load smoke at 2 vCPU / 3 GiB, plus the 1.5 GiB stress variant, and R4-1 read cost from query plans (`REVIEW_FINDINGS.md` R4-1).
  - `timed-peak-with-backup`: the REQ-OPS-01 mix with an overlapping WAL-aware backup. The mix is four users, two imports (1,000-line posts), two reports and a burst of 20 images.
  - `decisive-release-transition-and-physical-restore`:
    - actual V1 and V2 builds, with a job leased across the release;
    - a physical WAL/media watermark;
    - both recovery gaps (a missing original and a missing WAL segment, each detected and reported);
    - measured RPO and RTO.

  The shared runner in `prototypes/` stays untouched and keeps reporting 84/0/3. The drills live in the production repo and report under the case names.
- **Backups (OPS-02/03):**
  - pgBackRest (MIT) with continuous WAL archiving, weekly full and nightly differential backups, client-side encryption, and 35-day PITR retention as the default.
  - Private media copied to the same backup target with a manifest.
  - A **combined recoverable watermark**: the newest point where the WAL and every media object committed up to it are both in the backup.
  - Backup status is visible to the operator, and a stale WAL or media copy beyond the RPO is reported.
  - **The repository target is configurable:**
    - a local POSIX repository on its own volume, used by every local drill;
    - an S3-compatible endpoint, configured but tested only against a local, permissively licensed test endpoint, or not at all if none fits D-013 (say which).

    The real off-host target is an owner decision (D-072). Don't contact any remote service.
- **Media retention horizon (M4-01/D-071):** propose the horizon that turns on physical media reclamation (`KUFANG_MEDIA_RETENTION_SECONDS`), tied to the oldest recoverable backup point and any active restore, as `CONTRACT ISSUE M6-02`. Implement the guard so reclamation never deletes bytes that a restorable point still references.
- **Monitoring and health:**
  - Liveness, plus readiness that covers the DB, schema version and storage.
  - Scheduler heartbeat; worker queue age, depth and failures.
  - Backup and WAL age.
  - Disk free space.
  - Transaction-ID age and DB health checks, fixing **M1R3-03** (the PostgreSQL log threshold hides WARNING/ERROR).

  Expose these through an operator CLI command and a protected status endpoint. No external alerting service: write the alert conditions and the hook point.
- **Hardening backlog** (`REVIEW_FINDINGS.md`):
  - **RN-STG-01:** trust the edge by network or subnet, not by one dynamic Traefik IP. Fail closed.
  - **RN-STG-02:** the `deploy.sh` defaults become `kufang-v2`.
  - **RN-STG-03:** HSTS, CSP and the other security headers at the app's nginx, and hide the nginx version. Prove the CSP doesn't break any page (Playwright at both viewports, no CSP console violations).
  - **RN-STG-04 (client half):** `tools/uploads-v2` retries a `RETRYABLE` evidence upload with bounded backoff. The server half landed in M4; confirm it.
  - **M4R2-03:** export row ceiling. Spill ordered rows and group state incrementally and measure short-note success at both caps, or raise a `CONTRACT ISSUE` with the measured limits.
  - **M4R2-04:** cancellable, deadline-bound storage I/O for export writes and publication rehash/fsync, with a stalled-storage test.
  - **M4R3-02:** bind logout device retirement to proof of this browser's enrollment. Test that another device UUID on the same account stays enabled.
  - **M3R3-03:** repeat the item label when a page break falls inside one allocation row.
  - **M3R4-01:** add the missing draft-review retry test.
  - **M5R3-02..06** (`tools/uploads-v2` builder, D-066):
    - separate direct-room and shelf register rows;
    - split an oversized basis response;
    - BZIP2 ZIP;
    - an iterative matcher;
    - the packer honours the 16 MiB JSON bound.
- **OPS-05:** record the support policy for Laravel 13, PHP 8.5, PostgreSQL 18 and Vue/Inertia/Nuxt UI, with end-of-support dates and sources. Run a license check of every Composer, pnpm and Python dependency against D-013, and confirm PrimeVue isn't used. Re-run the D-056 Mago check and record the result in RESULTS only (no adoption).
- **Accessibility pass:**
  - axe on every page and dialog at 390×844 and 1440×900;
  - a keyboard-only and focus-order pass over the R1 operator workflows;
  - visible focus, labels, contrast, 44 px touch targets, and Chinese `lang` attributes.

  Fix every serious and critical violation. List moderate ones you leave, with reasons.
- **Security self-review** (root runs the independent one):
  - OWASP ASVS L2 checklist for auth, sessions, CSRF, access control, file handling, headers, secrets, logging and dependencies;
  - Composer, pnpm and pip audits;
  - a test-hook refusal check.

  Write the findings into RESULTS and fix what you find.
- **Operator documentation** (`docs/ops/`, Chinese headings with an English summary, or English; say which):
  - **Operator runbook:**
    - daily checks;
    - backup status and the restore procedure (full and PITR);
    - release and rollback, including the D-070 matched restore;
    - secrets rotation (app key, DB roles, VAPID, intake tokens);
    - incident steps;
    - disk and space management.
  - **Staging deployment description:** Compose, Traefik labels, secrets, the backup target and rollback. It documents what already runs on staging and what M6 changes. Root executes it.
  - **Cutover runbook draft (REQ-OPS-04):** it must fit the approved one-day write freeze. It is **not executed**; cutover stays paused.
- **Hand-off drafts** (root finalizes):
  - update `docs/investigation/00-executive-summary.md` and `15-risks.md` to the built state;
  - list every "root decision under D-046" entry for the owner's review in `docs/project/HANDOFF.md`;
  - add the D-0xx revisit item for an independently authenticated uploads reviewer before production cutover.
- **Normative:**
  - `CONTRACTS.md` v1.0.28, `contract/schema.sql` and `probes.sql`;
  - `contracts/M1.md`, `M2.md`, `M5.md`, `M3.md`, `M4.md`;
  - decisions D-001…D-072.

  Engine semantics and the frozen API contract stay unchanged. Ops endpoints and commands are additive.
- **Out of scope:**
  - any write to a remote host, DNS, GitHub settings or a real backup target (root deploys to staging);
  - Kufang Capture and kufang-uploads;
  - cutover and production;
  - Redis or new infrastructure services beyond pgBackRest and the media copy tool;
  - new product features.

## Phase 0 (you or one worker, before parallel slices)
1. **Addendum `docs/project/contracts/M6.md`:**
   - **Backup and restore contract:**
     - topology: where pgBackRest runs relative to the pinned PostgreSQL 18 image (custom image layer or sidecar; image digest and license);
     - roles and permissions: a backup role separate from the runtime and migration roles; separate write, retention and recovery keys;
     - schedule and retention;
     - the media copy tool and its manifest;
     - the combined watermark definition;
     - restore and PITR procedures;
     - what is suppressed during a restore (jobs, push, the digest);
     - synthetic canaries for PITR, proving that writes before the target survive and later ones are absent;
     - how the recovered state is checked: stock and open-loan invariants, SHA-256 of every required file, and allowed/denied requests including private derivatives.
   - **Release transition:** how V1→V2 drains or survives a leased job (lease expiry, retry and idempotency, no double effect), migration order, and readiness before routing.
   - **Load method:**
     - the D-009/OPS-01 mix, the scripts, and the capped envelope (2 vCPU / 3 GiB, then 1.5 GiB);
     - which numbers are recorded: p50/p95/p99 per route class, throughput, errors, worker lag, DB locks, OOMs;
     - the zero-lost-work check: every final holding verified against the expected ledger.

     Propose release thresholds as **`CONTRACT ISSUE M6-01`** (the REQ-OPS-01 DECISION NEEDED). If you need a quick capped baseline run to propose credible numbers, do it in Phase 0 and cite it.
   - **Media retention horizon:** `CONTRACT ISSUE M6-02` (see Scope).
   - **Monitoring:** the status endpoint and CLI, their fields, their authorization (operator only; never public), and the alert conditions.
   - **Hardening rules:** headers and the CSP policy; the edge trust rule; the M4R2-03/04 and M4R3-02 fixes, each with allowed and denied cases and error codes from CONTRACTS §3. No new codes without a `CONTRACT ISSUE`.
   - **Test list:** every drill with its runner case name and INV/ADV IDs; mutation or fault checks where a weak test could pass (skip a WAL segment, drop one media object, remove the lease check, a stalled storage write).
2. **Self-check:** for every new rule, cite the contract rules and runner cases it touches and show no contradiction (the lesson of D-049..D-051, D-057).
3. **Stop for the freeze:** report `M6 ADDENDUM READY` with the commit SHA, and wait for root in your thread.

## Suggested slices after the freeze
Slices don't share files. Adjust the split if another one is better, and explain why.
- **S1 · backup and recovery:**
  - pgBackRest and WAL archiving in the Compose profiles; the media copy and manifest; the watermark; the restore and PITR drill scripts with canaries; measured RPO/RTO;
  - the retention-horizon guard for media reclamation;
  - the physical-restore half of `decisive-release-transition-and-physical-restore`.
- **S2 · load and release drills:**
  - the load harness (a permissively licensed tool, D-013);
  - `paired-capped-load` and `timed-peak-with-backup` (the backup overlap uses S1's tooling, so sequence it after S1 lands, or start with the harness);
  - R4-1 query plans;
  - the V1→V2 release-transition drill with a leased job.
- **S3 · app hardening:** M4R2-03, M4R2-04, M4R3-02, M3R3-03, M3R4-01, RN-STG-03 headers, M1R3-03, and the monitoring and health endpoints and CLI.
- **S4 · deploy and tools:**
  - RN-STG-01/02 in the deploy scripts and Compose;
  - backup wiring in the staging profile, with the local POSIX repo by default and S3 by configuration;
  - `tools/uploads-v2` M5R3-02..06 and the RN-STG-04 client retry;
  - OPS-05 support-policy and license records.
- **S5 · accessibility and documentation:** the axe and keyboard pass with fixes; the operator runbook, staging deployment description, cutover runbook draft and hand-off drafts. S5's UI fixes must not overlap S3's files: coordinate through you.

## Constraints
- **Frozen:**
  - `CONTRACTS.md` v1.0.28 and `contract/*.sql`;
  - D-001…D-072;
  - `contracts/M1.md`, `M2.md`, `M5.md`, `M3.md`, `M4.md`;
  - `contracts/M6.md` once frozen.

  Escalate gaps as a `CONTRACT ISSUE`.
- **Accounts and models:**
  - You run on `codex_ws4`. Spread workers across `codex_ws1`, `codex_ws2`, `codex_ws3` and `codex_ws5`. ws3 and ws5 ran out of credits earlier today and may still be refilling; on a usage-limit failure, re-delegate on another workspace account and note it. The personal account is reserved for root's reviews.
  - Use `gpt-6.2-sol` with reasoningEffort high; `gpt-6-luna` is fine for bounded fixes. Always `serviceTier: "priority"`.
- **Resources (hard):**
  - WSL2, 12 CPUs, about 7.5 GiB available, shared with the ERPNext dev stack you must not touch.
  - **At most 4 heavy workers at once, one browser suite at a time, and one load or drill run at a time.** No other gate or browser suite runs during a measured load or drill run; say so in the evidence.
  - Don't start a stack while `free -m` shows less than 1 GiB available.
  - Name containers and volumes `kufang2-m6-*`, and add `kufang2-m6-` to the `KUFANG_STACK` prefix check in `kufang/run` and `scripts/m-gate.sh`.
  - Cap containers: app ≤768m, db ≤384m, runner ≤512m, except the measured drill stacks, which use the drill envelope. Remove everything you create, including backup repositories and volumes.
  - Workers whose sandbox has no network must say which gate steps (builds, audits) didn't run.
- **No external services:** tests and drills never contact real backup targets, push services, CDNs or remote hosts.
- **Ports (127.0.0.1 only):** S1 8300–8309, S2 8310–8319, S3 8320–8329, S4 8330–8339, S5 8350–8359, orchestrator 8340–8349. Never 8000, 8080, 3774, 5173, or root's 8370–8379.
- **Don't touch:**
  - the ERPNext dev stack, `kufang2-proddata-*` and `/home/ruoshui/code/kufang2-data/`;
  - the reference repos (`kufang-uploads`, `kufang-capture`), any remote host, DNS, GitHub settings and backup storage;
  - `prototypes/`.

  Never run `wsl --shutdown` or restart Docker.
- **Fixtures:** synthetic only, with no real names and generated test passwords. Drill reports publish aggregates only.

## Exit gate
On `integration/m6`:
- `scripts/m-gate.sh` passes **from a fresh clone** in `dev`, `production-test` and `production`.
- **No regression:**
  - the runner reports 84/0/3 with exactly 5,146 / 1,073 / 39,747 / 14 / 0;
  - 45 shared tests and probes 87/87;
  - the earlier Pest and Playwright suites still pass (M4 baseline: Pest 442 cases / 15,315 assertions, Playwright 128 + 2 skipped).
- Every new M6 rule has allowed and denied tests. State the repeat count for any concurrency test.
- **Drills**, each reported with its runner case name and INV/ADV IDs:
  - `paired-capped-load` at 2 vCPU / 3 GiB and 1.5 GiB: no OOM in the primary envelope, zero lost work, every final holding verified; R4-1 plans attached.
  - `timed-peak-with-backup`: the backup completes during the peak, zero lost work, and the latency effect is measured.
  - `decisive-release-transition-and-physical-restore`:
    - V1→V2 with a leased job and no double effect;
    - a PITR restore to a chosen timestamp with canaries correct;
    - both recovery gaps detected;
    - **RPO ≤ 15 min and RTO ≤ 2 h measured locally.**
  - Each mutation or fault check fails when its guard is removed.
- **Accessibility:** axe reports no serious or critical violations on any page at both viewports. Screenshots are attached for the changed pages.
- **Security self-review:** no open High.
- `kufang/RESULTS.md` gains an M6 section:
  - counts, LOC and timings;
  - drill measurements;
  - the thresholds measured against the M6-01 ruling;
  - the audits;
  - what wasn't verified, including the off-host target.
- The runbooks and hand-off drafts are committed.
- Every server, container, volume and backup repository you created is removed. Leave the worktrees for root.

## Report
Use the format in `ORCHESTRATION.md`. Include:
- every worker's task ID, account, model, branch, head SHA and wall time;
- the exact commands root runs for the gate per profile, and for each drill;
- the release notes root needs for the staging upgrade:
  - migrations;
  - new images (pgBackRest layer);
  - new settings and secrets (backup encryption key, repository config, edge trust);
  - volume changes;
  - the backup bootstrap order (stanza create, first full backup, archive check);
  - any data step.
