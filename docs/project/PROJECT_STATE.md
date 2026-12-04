# Project state

Updated 2026-12-04. Repo public at github.com/ruoshui-git/kufang2 (D-004). Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research: done** (rows 1.1–1.6, root-verified; reports in `docs/investigation/A-*..I-*`, root findings in `ROOT-NOTES.md`).
**P1R challenge: done** (rows 1.7, 1.8; 27 findings, all accepted, see REVIEW_FINDINGS). **G-ADV catalogue: done** (row 2.1; 20 INV, 30 ADV). No delegates running.
**P2: done.** `CONTRACTS.md` v1.0.12 FROZEN (root-verified schema + 87/87 probes). Decisions through D-033 (password-only login D-018, Django in P3a D-019).
**P3a: running** (row 3.0) — Codex orchestrator on `integration/p3a` building Laravel PHP, Laravel Rust and Django engines plus an independent black-box oracle runner. CONTRACT ISSUE P3A-01 (basis digest preimage) answered by v1.0.1 / D-021; P3A-02/03 (U+0000, same-place transfer) by v1.0.2 / D-022; P3A-04 (site-date floor) by v1.0.3 / D-023; psycopg LGPL allowed for the P3a prototype only (D-024, owner question pending); P3A-05 (commissioning JSONB rows) by v1.0.4 / D-025; P3A-06 (stale revision before room phase) by v1.0.5 / D-026; P3A-07 (serial custody conflict at count preview) by v1.0.6 / D-027; P3A-08 (scan visibility) by v1.0.7 / D-028; P3A-09 (inactive borrower) by v1.0.8 / D-029; P3A-10 (observation outside placeIds) by v1.0.9 / D-030; P3A-11/12/13 (settlement, damaged-use, recovery outcomes) by v1.0.10 / D-031; orchestrator told to merge main and resume. Review R1 found the gate not met; fixes, D-032 and D-033 are in; root gate 47/0/3 on all engines at 382bd24; re-review R2 running (row 3.4). Accounts out of credits: ws2, ws3, ws5.
Owner is answering `docs/investigation/OWNER-QUESTIONNAIRE.md` (Q15–17 answered → D-007..D-009).

## Baseline on `main`
Docs + frozen contract (`docs/project/CONTRACTS.md`, `docs/project/contract/schema.sql`, `probes.sql` 87/87). No prototype code on main yet.

## Data
- `kufang2-proddata-mariadb` container (no published port; root password in ENVIRONMENT.local.md is not needed — local only): db `prod_20261111` (pre-furniture production) and `prod_20261204` (current production). Raw backups in `/home/ruoshui/code/kufang2-data/` (outside repo). Aggregates only may be published (RN-03).

## Open
- **Waiting on the owner:** nothing blocking. Before any write to the staging/sample server, root confirms the concrete plan with the owner (D-014).
- **Unverified:** peak sizing, ERPNext coexistence, Rust auth/TOTP/passkeys, crash-across-release — all P3 gates.

## Next
1. Disposition P1R findings in `REVIEW_FINDINGS.md`; fold into reports or ROOT-NOTES.
2. P2: root writes `G-domain-model.md` (alternatives + recommendation), `G-invariants.md`, `G-testing-strategy.md` using questionnaire answers + G-ADV; then freeze `CONTRACTS.md` for prototypes (reviewed independently).
3. P3: Codex Sol orchestrator builds Laravel PHP and Laravel Rust prototypes + 2 UI prototypes (Nuxt UI vs Element Plus) against the contract; benchmarks incl. ERPNext baseline.
