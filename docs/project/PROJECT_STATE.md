# Project state

Updated 2026-12-04. Repo public at github.com/ruoshui-git/kufang2 (D-004). Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research: done** (rows 1.1–1.6, root-verified; reports in `docs/investigation/A-*..I-*`, root findings in `ROOT-NOTES.md`).
**P1R challenge: done** (rows 1.7, 1.8; 27 findings, all accepted, see REVIEW_FINDINGS). **G-ADV catalogue: done** (row 2.1; 20 INV, 30 ADV). No delegates running.
**P2 domain model: running** (rows 2.2, 2.3). Owner answered the questionnaire → D-011..D-014 (production on a stable framework; v2 hosted on the staging/sample server; repopulate via kufang-uploads).
Owner is answering `docs/investigation/OWNER-QUESTIONNAIRE.md` (Q15–17 answered → D-007..D-009).

## Baseline on `main`
Docs only. No code, no tests yet.

## Data
- `kufang2-proddata-mariadb` container (no published port; root password in ENVIRONMENT.local.md is not needed — local only): db `prod_20261111` (pre-furniture production) and `prod_20261204` (current production). Raw backups in `/home/ruoshui/code/kufang2-data/` (outside repo). Aggregates only may be published (RN-03).

## Open
- **Waiting on the owner:** nothing blocking. Before any write to the staging/sample server, root confirms the concrete plan with the owner (D-014).
- **Unverified:** peak sizing, ERPNext coexistence, Rust auth/TOTP/passkeys, crash-across-release — all P3 gates.

## Next
1. Disposition P1R findings in `REVIEW_FINDINGS.md`; fold into reports or ROOT-NOTES.
2. P2: root writes `G-domain-model.md` (alternatives + recommendation), `G-invariants.md`, `G-testing-strategy.md` using questionnaire answers + G-ADV; then freeze `CONTRACTS.md` for prototypes (reviewed independently).
3. P3: Codex Sol orchestrator builds Laravel PHP and Laravel Rust prototypes + 2 UI prototypes (Nuxt UI vs Element Plus) against the contract; benchmarks incl. ERPNext baseline.
