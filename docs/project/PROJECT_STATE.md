# Project state

Updated 2026-12-13. Repo public at github.com/ruoshui-git/kufang2 (D-004). Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research: done** (rows 1.1–1.6, root-verified; reports in `docs/investigation/A-*..I-*`, root findings in `ROOT-NOTES.md`).
**P1R challenge: done** (rows 1.7, 1.8; 27 findings, all accepted, see REVIEW_FINDINGS). **G-ADV catalogue: done** (row 2.1; 20 INV, 30 ADV). No delegates running.
**P2: done.** `CONTRACTS.md` v1.0.20 FROZEN (root-verified schema + 87/87 probes). Decisions through D-046 (password-only login D-018, Django in P3a D-019).
**P3a: done** (rows 3.0–3.10). Merged to main as `b5ab201`. The integration head `eafe510` has three disposable engines (Laravel PHP 13, Laravel Rust 0.2.0, Django 5.2) and an independent oracle. Each engine scores 53 pass / 0 fail / 3 deferred (P3b/P3c), 34,162 assertions, 0 reconciliation failures and 87/87 probes. Root reproduced every gate. Independent reviews R1–R3 found the gate not met; narrow review R4 accepted it with two deferred minors (R4-1 read cost → P3c, R4-2 one test edge → P4). P3a contract issues P3A-01..13 and later review gaps were resolved by D-021..D-035 (contract v1.0.14). Engine defects the independent reviews found (contract gaps excluded): PHP ≈1, Rust ≈5, Django ≈5. This is comparison evidence for P4.
**P3b: done with deferrals** (rows 3.11–3.24, D-044). Laravel PHP 13 vs Laravel Rust 0.2.0 + shared Vue/Inertia client, merged to main. Root gate PASS at `311edd3` on both engines × dev / production-test / production: 84 pass / 0 fail / 3 deferred (P3c), 39,747 assertions, 87/87 probes, 8/8 browser, WAL recovery smoke. Rust needs ≈1.9× the application code of PHP; its serial functional runner is ≈0.69× PHP's wall time (quiet-machine rerun). Review rounds found similar defect counts per engine. R3 deferrals: release requirements R3-01..03, P4 contract decisions R3-04..09. Summary in `prototypes/P3B-RESULTS.md`.
**M1 foundation and engine port: done** (rows 5.1–5.12). `kufang/` Laravel 13 / PHP 8.5 + Vue 3/Inertia 3/Nuxt UI 4 merged to main as `a56dfb5`. Root gate at `b954840` green in dev / production-test / production: runner 84/0/3 with the exact P3b counts, 45 shared tests, probes 87/87, Pest 99, Playwright 12 at both viewports, production refuses test hooks. Three review rounds (M1R, M1R2, M1R3; M1R-04 reversed by D-057; M1R3-03 deferred to M6). Nuxt UI 4 retained. Contract v1.0.27.
**M2 catalog, places, people, access admin, staging profile: done** (rows 6.0–6.20). Merged to main as `4366e7a`. Root gate at `26f4d99` green in dev / production-test / production: runner 84/0/3 exact, probes 87/87, Pest 163 (3,653 assertions), Playwright 70 at both viewports with axe, production refuses hooks. Contract v1.0.28 with addendum `contracts/M2.md` (D-058..D-062). Review rounds M2R…M2R6; the D-062 loop bound sent M2R6-01..05 (front-end editor, Medium) to the M3 backlog.
**First v2 staging deployment: done** (row 6.20). Compose project `kufang-v2` on the staging/sample host at the sample hostname, beside ERPNext staging. The ERPNext sample stack is stopped with its volumes kept, and its deploy script is disabled. Host details and sign-in are in `ENVIRONMENT.local.md`. Follow-ups RN-STG-01..03 (M6).
**M5 intake API and the parallel uploads path: done** (rows 7.0–7.12). Merged to main as `a56abc6`. Root gate at `ca5a71e` (app identical at `bef1102`) green in dev / production-test / production: runner 84/0/3 exact, probes 87/87, Pest 245 (8,058), Playwright 70, production refuses hooks. Python client `tools/uploads-v2` (78 tests). Contract `contracts/M5.md` with D-063..D-066. Reviews M5R, M5R2, M5R3; builder edge cases that fail closed go to M6 (D-066). kufang-uploads gained `tools/v2/run` and `docs/v2-path.md` (merged to its main, production refused).
**M3 operator workflows, drafts, audit, print, go-live, intake transaction mode: done** (rows 8.0–8.17). Merged to main as `7e96463` (app identical to `integration/m3` `de3363e`).
- Root gate at `de3363e` green in dev / production-test / production:
  - runner 84/0/3 exact;
  - probes 87/87;
  - Pest 347 (12,583);
  - Playwright 110 at 390×844 and 1440×900 with axe;
  - production refuses hooks.
- Contract `contracts/M3.md` (D-067). Reviews:
  - M3R: 8 findings;
  - M3R2: 5 findings;
  - M3R3: 2 blockers;
  - M3R4: merge.
  The D-068 loop bound sent M3R3-03 and M3R4-01 (Low) to M6.
- Skipped non-R1 rows: LOAN-04, CNT-04.
- Staging rooms stay in commissioning until the owner chooses which go live.
**M4 reports, exports, media, notifications: done** (rows 9.0–9.11). Merged to main as `8bd33db` (app identical to `integration/m4` `49e7c98`).
- Root gate at `49e7c98` green in dev / production-test / production:
  - runner 84/0/3 exact;
  - probes 87/87;
  - Pest 442 (15,315);
  - Playwright 128 + 2 skipped (phone exports, D-012);
  - production refuses hooks.
- Contract `contracts/M4.md` (D-069, D-070). Reviews M4R (8 findings), M4R2 (3 blockers), M4R3 (1 blocker, fixed by root). The D-071 loop bound sent M4R2-03/04 and M4R3-02 to M6.
- Skipped non-R1 rows: REP-07, NOT-02. Media reclamation stays off until M6 sets a retention horizon.
**M6 release readiness: done** (rows 10.0–10.19). Merged to main as `4ba5380` (app identical to `integration/m6` `4dbcebb`).
- Root fresh-clone gate at `4dbcebb` green in dev / production-test / production:
  - runner 84/0/3 exact;
  - probes 87/87;
  - Pest 471 (15,808);
  - Playwright 150 + 4 skipped at both viewports with axe;
  - production refuses hooks; dependency audit clean.
- Load per D-074/D-075 (`kufang/RESULTS.md`): 1× and 10× pass on the medians of three (10× current p95 0.127 s); the checkpoint-only 10× peak passes (0.167 s, 0 ms hold); 100× and the 1.5 GiB stress are characterization. Recovery drill: RPO 16.08 s, RTO 20.47 s.
- Contract `contracts/M6.md` (D-072, D-073); rulings D-074..D-076. Reviews M6R, M6R2, M6R3 and the gate-fix review (M6G).
- Media checkpoint fix (rows 10.21–10.28, D-077) merged as `3de6b09` after three review rounds (M6M), the scale drill and a fresh-clone gate.
- **Before production cutover:** M6S-01 (repository server reachable from the DB container), M6S-05 (expiry/restore capabilities), M6M-09 and M6M-10 must close. 2 vCPU is sufficient (D-077). The off-host target (same as the original app) awaits the owner's scoped keys.
**M7 operator UI/UX rebuild and faster gates: done** (rows 11.0–11.14). Merged to main as `f7665c2` (2026-12-10). Root fresh-clone gate at `d332efb` green: Pest 573/19,279, production 3/20, Playwright 208 + 4 skipped (desktop and phone, axe), runner 84/0/3 exact parity, probes 87/87, shared 45/45. Reviews: visual M7UX1–4 and independent M7IR, M7IR2, M7IR3, plus D-085..D-088. Post-M7 backlog S02, S05 and S08 done (row 11.15, D-089): merged as `1721eb3` after reviews M7IR4, M7BL and M7BL2. Root fresh-clone gate at `1999a0d` green: Pest 588/19,789, production 3/20, Playwright 210 + 4 skipped, runner 84/0/3 exact parity, audit clean on laravel/framework 13.46.0. The owner's end-of-milestone review is next. Originally: (D-078, D-079; brief `briefs/M7-orchestrator.md`). Gap research done (row 11.0c; report and screenshots outside the repo in `kufang2-data/m7-ui-research/`). Phase 0 = gate rework (two levels, parallel Pest/Playwright) + UI spec and `contracts/M7.md`; root freezes the spec, then Phases 1–4. The owner reviews only when M7 is done.
**M8 owner feedback round 1: done** (rows 12.0–12.4, D-092..D-099). Merged to main as `1213ca3` (2026-12-13). Live links, `/settings` (five text sizes, default date range with presets and custom ranges, install entry), category forest without the ERPNext root plus category management, 库房 hub, item image viewer and overlay layering, full dashboard lists, 单据 wording. Root fresh-clone gate green: Pest 662/22,188, production 3/20, Playwright 248 + 4 skipped, runner 84/0/3 exact parity. Released to staging with a D-098 reset and reseed. Backlog (minor): viewer caption fallback 物品图片, bounded activity links omit `periodMode=explicit`, 库房 hub shows unit codes (ea) instead of labels (个), settings breadcrumb ends at 更多.
**DR1 domain research: done** (rows DR1.1–DR1.4, D-100). Package in `docs/investigation/dr1/` (start with `01-executive-summary.md`); private dataset, field reports and owner brief in kufang-uploads `domain-research-dr1/`. Owner rulings: 空间档案 first in 库房, supply-code compatibility, accessories as stock Items, a non-reserving set checklist pilot; reservations and scope postings deferred. The next build milestone is planned after M8.
**Staging seeded with real data (D-065), reseeded for M8 (D-098, row 12.4):** 559 items, 49 rooms, 655 item-room balances, 1,307 photos; reconciled exactly with the uploads register. Staging data is disposable: when the app's structure changes, reset and reseed through uploads v2 (`kufang2-data/m8-reseed/`). New uploads batches can now go to v2 staging in parallel with ERPNext via the uploads wrapper.
Owner questionnaire answered (D-007..D-014).

## Baseline on `main`
Docs, frozen contract v1.0.20, and the P3a + P3b prototypes under `prototypes/` (shared runner, laravel-php, laravel-rust, django (P3a only), client/, p3b-gate.sh, P3A-RESULTS.md, P3B-RESULTS.md). The prototypes are disposable and are not production code.

## Data
- `kufang2-proddata-mariadb` container (no published port; root password in ENVIRONMENT.local.md is not needed — local only): db `prod_20261111` (pre-furniture production) and `prod_20261204` (current production). Raw backups in `/home/ruoshui/code/kufang2-data/` (outside repo). Aggregates only may be published (RN-03).

## Open
- **Waiting on the owner:** nothing blocking. Django stops after P3a and an LGPL driver is acceptable (D-036).
  - Staging/sample server: root has full authority (D-055); the production server stays off-limits. Only root deploys.
- **Accounts:** credits refill on a 5-hour window, so a usage-limit failure is temporary. Re-delegate on another workspace account. Keep the personal account for root reviews.
- **Resources:** WSL runs on a 13 GB / 16 CPU profile (2026-12-08, owner approved; backup `~/.wslconfig.bak-2026-12-08-before-ram-bump`). The ERPNext dev stack is stopped at the owner's request (`docker start` its `temple_inventory_wsl-*` containers to bring it back). The T3 WSL server is a transient user unit: after a WSL restart, root restarts it with `systemd-run --user --unit t3-serve ...` (command in RECOVERY notes of this session, ledger 11.1). Up to 5 heavy workers. Don't start a stack while less than 1.5 GiB is available. Run root gates alone: a second stack or a WSL VM full of page cache from earlier gates makes the 16 GB host page, and timing-sensitive cases then fail. WSL idles down when no Windows session holds it (the ChatGPT desktop app used to); root keeps it up with a hidden `wsl.exe -d Ubuntu --exec /bin/sleep infinity`. Disk cleanup 2026-12-10: Docker prune and build cache, M5 rehearsal data and the pre-M4 set removed, `ext4.vhdx` compacted from 323.7 to 156.8 GB (fstrim, then diskpart `compact vdisk` with WSL shut down; WSL 2.7.8 refuses sparse mode without `--allow-unsafe`, which is not used).
- **Unverified:** peak sizing, ERPNext coexistence, Rust auth/TOTP/passkeys, crash-across-release — all P3 gates.

## Next
Order per D-055: M4 → M6, then hand-off.
**Root moved to the Windows host (2026-12-06);** see `RECOVERY.md`. The old WSL root thread is retired.
**Staging is on M8** (`kufang-v2:1213ca3c97bf`, main 1213ca3, reseeded; row 12.4). Before that M7 plus the backup fixes (`kufang-v2:797ce3cf6bc7`; rows 11.16–11.19) and M6 (`kufang-v2:3de6b09a8615`; rows 10.20 and 10.29). Combined checkpoint and scratch restore verified. Timers: checkpoint every 5 minutes; physical backups at 07:02 UTC (D-077); weekly expiry Sun 07:32 UTC. Media retention stays unset. **M6 is done and merged.** Next: the hand-off, then M6S-01, M6S-05, M6M-09 and M6M-10 before production. Waiting on the owner (not blocking): scoped keys for the off-host target, and the phone checks (closed-app Web Push, iPhone photo picker).
**Staging:** v2 at `kufang-v2:1213ca3c97bf` (M8, 2026-12-13, reset and reseeded; backup repository recreated, first full backup 2026-12-13 00:31Z). Under D-098 staging needs no matched rollback sets: rollback means redeploying an earlier image and reseeding. The older matched sets on root's machine are no longer needed for staging. **Staging backups (D-090, D-091):** RN-STG-06..09 fixed and released 2026-12-11 (archive timeout 300 s, 14-day retention, first manual expiry verified, WAL proof waits for the archiver, recovery roots stored as presence spans; rows 11.17–11.19). The staging host auto-reboots daily at 04:30 UTC (unattended-upgrades); avoid release work then. WAL after the fix is about 32 MB a day (was ~1.7 GB). Weekly expiry timer installed (Sun 07:32 UTC, first run 2026-12-13). Host disk 12 GB free after the M8 reset (2026-12-13). The matched pre-M6, pre-M7 and pre-rnstg09 recovery sets are kept on root's machine (the pre-M4 set was removed 2026-12-10 with the owner's approval, D-089) (checksums verified; host details in `ENVIRONMENT.local.md`). Operations need live rooms; going live is permanent and waits for the owner's choice of rooms.
**Laravel PHP is the production stack (D-045). The owner delegated the R1 build to root (D-046); production, Kufang Capture and the ERPNext uploads path stay untouched (D-055).**
