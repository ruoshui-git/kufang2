# Project state

Updated 2026-12-04. Repo public at github.com/ruoshui-git/kufang2 (D-004). Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research: done** (rows 1.1–1.6, root-verified; reports in `docs/investigation/A-*..I-*`, root findings in `ROOT-NOTES.md`).
**P1R challenge: done** (rows 1.7, 1.8; 27 findings, all accepted, see REVIEW_FINDINGS). **G-ADV catalogue: done** (row 2.1; 20 INV, 30 ADV). No delegates running.
**P2: done.** `CONTRACTS.md` v1.0.20 FROZEN (root-verified schema + 87/87 probes). Decisions through D-046 (password-only login D-018, Django in P3a D-019).
**P3a: done** (rows 3.0–3.10). Merged to main as `b5ab201`. The integration head `eafe510` has three disposable engines (Laravel PHP 13, Laravel Rust 0.2.0, Django 5.2) and an independent oracle. Each engine scores 53 pass / 0 fail / 3 deferred (P3b/P3c), 34,162 assertions, 0 reconciliation failures and 87/87 probes. Root reproduced every gate. Independent reviews R1–R3 found the gate not met; narrow review R4 accepted it with two deferred minors (R4-1 read cost → P3c, R4-2 one test edge → P4). P3a contract issues P3A-01..13 and later review gaps were resolved by D-021..D-035 (contract v1.0.14). Engine defects the independent reviews found (contract gaps excluded): PHP ≈1, Rust ≈5, Django ≈5. This is comparison evidence for P4.
**P3b: done with deferrals** (rows 3.11–3.24, D-044). Laravel PHP 13 vs Laravel Rust 0.2.0 + shared Vue/Inertia client, merged to main. Root gate PASS at `311edd3` on both engines × dev / production-test / production: 84 pass / 0 fail / 3 deferred (P3c), 39,747 assertions, 87/87 probes, 8/8 browser, WAL recovery smoke. Rust needs ≈1.9× the application code of PHP; its serial functional runner is ≈0.69× PHP's wall time (quiet-machine rerun). Review rounds found similar defect counts per engine. R3 deferrals: release requirements R3-01..03, P4 contract decisions R3-04..09. Summary in `prototypes/P3B-RESULTS.md`.
Owner questionnaire answered (D-007..D-014).

## Baseline on `main`
Docs, frozen contract v1.0.20, and the P3a + P3b prototypes under `prototypes/` (shared runner, laravel-php, laravel-rust, django (P3a only), client/, p3b-gate.sh, P3A-RESULTS.md, P3B-RESULTS.md). The prototypes are disposable and are not production code.

## Data
- `kufang2-proddata-mariadb` container (no published port; root password in ENVIRONMENT.local.md is not needed — local only): db `prod_20261111` (pre-furniture production) and `prod_20261204` (current production). Raw backups in `/home/ruoshui/code/kufang2-data/` (outside repo). Aggregates only may be published (RN-03).

## Open
- **Waiting on the owner:** nothing blocking. Django stops after P3a and an LGPL driver is acceptable (D-036).
  - Before any write to the staging/sample server, root confirms the concrete plan with the owner (D-014).
- **Accounts (2026-12-04 evening):** the owner reports ws2, ws3 and ws4 have credits again; ws1 and ws5 untested since running out. The personal codex account is kept for root reviews.
- **Unverified:** peak sizing, ERPNext coexistence, Rust auth/TOTP/passkeys, crash-across-release — all P3 gates.

## Next
**Running:** M1 orchestrator (ledger 5.1, codex_ws2, thread task `152caf99`), brief `docs/project/briefs/M1-orchestrator.md`.
**Laravel PHP is the production stack (D-045). The owner delegated the implementation plan and the R1 build to root (D-046); owner gates remain for any server write, production, and the uploads/capture repos.**
1. **P3c dropped** (D-045); its checks move to the release milestone on the real app.
2. **P4 (root):** `docs/investigation/16-implementation-plan.md` (architecture, milestones M1…, gates), `15-risks.md`, `00-executive-summary.md`, the D-044 contract decisions.
3. Implementation milestones per the plan, then hand-off to the owner with a staging deployment plan awaiting confirmation.
