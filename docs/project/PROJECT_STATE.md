# Project state

Updated 2026-12-04. Repo public at github.com/ruoshui-git/kufang2 (D-004). Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research: done** (rows 1.1–1.6, root-verified; reports in `docs/investigation/A-*..I-*`, root findings in `ROOT-NOTES.md`).
**P1R challenge: done** (rows 1.7, 1.8; 27 findings, all accepted, see REVIEW_FINDINGS). **G-ADV catalogue: done** (row 2.1; 20 INV, 30 ADV). No delegates running.
**P2: done.** `CONTRACTS.md` v1.0.14 FROZEN (root-verified schema + 87/87 probes). Decisions through D-035 (password-only login D-018, Django in P3a D-019).
**P3a: done** (rows 3.0–3.10). Merged to main as `b5ab201`. The integration head `eafe510` has three disposable engines (Laravel PHP 13, Laravel Rust 0.2.0, Django 5.2) and an independent oracle. Each engine scores 53 pass / 0 fail / 3 deferred (P3b/P3c), 34,162 assertions, 0 reconciliation failures and 87/87 probes. Root reproduced every gate. Independent reviews R1–R3 found the gate not met; narrow review R4 accepted it with two deferred minors (R4-1 read cost → P3c, R4-2 one test edge → P4). P3a contract issues P3A-01..13 and later review gaps were resolved by D-021..D-035 (contract v1.0.14). Engine defects the independent reviews found (contract gaps excluded): PHP ≈1, Rust ≈5, Django ≈5. This is comparison evidence for P4.
Owner questionnaire answered (D-007..D-014).

## Baseline on `main`
Docs, frozen contract v1.0.14, and the P3a prototypes under `prototypes/` (shared oracle, laravel-php, laravel-rust, django, results/, P3A-RESULTS.md). The prototypes are disposable and are not production code.

## Data
- `kufang2-proddata-mariadb` container (no published port; root password in ENVIRONMENT.local.md is not needed — local only): db `prod_20261111` (pre-furniture production) and `prod_20261204` (current production). Raw backups in `/home/ruoshui/code/kufang2-data/` (outside repo). Aggregates only may be published (RN-03).

## Open
- **Waiting on the owner:**
  - D-019 follow-up: should Django continue into P3b/P3c?
  - D-024: would an LGPL PostgreSQL driver be acceptable if Django went to production?
  - Before any write to the staging/sample server, root confirms the concrete plan with the owner (D-014).
- **Accounts:** codex_ws2, codex_ws3 and codex_ws5 are out of credits. The personal codex account hit its usage limit (temporary).
- **Unverified:** peak sizing, ERPNext coexistence, Rust auth/TOTP/passkeys, crash-across-release — all P3 gates.

## Next
1. Owner decides on D-019 (Django in P3b/P3c) and the D-024 LGPL question.
2. P3b (security/operational seam + shared Inertia client) via a Codex Sol orchestrator; brief from CONTRACTS.md §5 P3b. Approval basis (D-021) and terminated-session/deadlock rules (D-034) already defined.
3. P3c benchmarks (2 vCPU / 3 GiB and 1.5 GiB caps), the decisive recovery experiment, UI prototypes (Nuxt UI vs Element Plus), and the ERPNext comparator.
4. P4 synthesis and the owner approval package.
