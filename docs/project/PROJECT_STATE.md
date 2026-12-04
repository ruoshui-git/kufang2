# Project state

Updated 2026-12-04. Repo public at github.com/ruoshui-git/kufang2 (D-004). Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research: done** (rows 1.1–1.6, root-verified; reports in `docs/investigation/A-*..I-*`, root findings in `ROOT-NOTES.md`).
**P1R challenge: done** (rows 1.7, 1.8; 27 findings, all accepted, see REVIEW_FINDINGS). **G-ADV catalogue: done** (row 2.1; 20 INV, 30 ADV). No delegates running.
**P2: done.** `CONTRACTS.md` v1.0.16 FROZEN (root-verified schema + 87/87 probes). Decisions through D-039 (password-only login D-018, Django in P3a D-019).
**P3a: done** (rows 3.0–3.10). Merged to main as `b5ab201`. The integration head `eafe510` has three disposable engines (Laravel PHP 13, Laravel Rust 0.2.0, Django 5.2) and an independent oracle. Each engine scores 53 pass / 0 fail / 3 deferred (P3b/P3c), 34,162 assertions, 0 reconciliation failures and 87/87 probes. Root reproduced every gate. Independent reviews R1–R3 found the gate not met; narrow review R4 accepted it with two deferred minors (R4-1 read cost → P3c, R4-2 one test edge → P4). P3a contract issues P3A-01..13 and later review gaps were resolved by D-021..D-035 (contract v1.0.14). Engine defects the independent reviews found (contract gaps excluded): PHP ≈1, Rust ≈5, Django ≈5. This is comparison evidence for P4.
Owner questionnaire answered (D-007..D-014).

## Baseline on `main`
Docs, frozen contract v1.0.14, and the P3a prototypes under `prototypes/` (shared oracle, laravel-php, laravel-rust, django, results/, P3A-RESULTS.md). The prototypes are disposable and are not production code.

## Data
- `kufang2-proddata-mariadb` container (no published port; root password in ENVIRONMENT.local.md is not needed — local only): db `prod_20261111` (pre-furniture production) and `prod_20261204` (current production). Raw backups in `/home/ruoshui/code/kufang2-data/` (outside repo). Aggregates only may be published (RN-03).

## Open
- **Waiting on the owner:** nothing blocking. Django stops after P3a and an LGPL driver is acceptable (D-036).
  - Before any write to the staging/sample server, root confirms the concrete plan with the owner (D-014).
- **Accounts:** codex_ws2, ws3, ws4 and ws5 are out of credits; the personal codex account is at its usage limit until ~3:12 PM local. codex_ws1 also ran out on 2026-12-04; no Codex account is usable until the personal limit resets.
- **Unverified:** peak sizing, ERPNext coexistence, Rust auth/TOTP/passkeys, crash-across-release — all P3 gates.

## Next
1. **P3b running** (row 3.11; brief `docs/project/briefs/P3b-orchestrator.md`): Laravel PHP vs Laravel Rust only (D-036), security/operational seam + shared Inertia client + production-mode profiles (D-037). Root leans Laravel PHP (D-037).
2. P3c benchmarks (2 vCPU / 3 GiB and 1.5 GiB caps), the decisive recovery experiment, UI prototypes (Nuxt UI vs Element Plus), and the ERPNext comparator.
3. P4 synthesis and the owner approval package.
