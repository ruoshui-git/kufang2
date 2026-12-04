# Task Ledger

Root adds a row when it delegates and updates it on completion. A retry gets a suffixed number (`3.2b`). "Done" means root re-verified the result, and the row records root's counts.

| # | Task | Env | Provider / model | Task / thread id (prefix) | Branch / output | Status |
|---|---|---|---|---|---|---|
| 0.1 | Preflight: environment, bootstrap repo | WSL | root | — | `ENVIRONMENT.md`, `bbc0fbf` | Done |
| 0.2 | Production data copy: restore pre-furniture backup locally | WSL | root | — | `kufang2-proddata-mariadb` | Done; current production 20261204T081537Z also restored (db `prod_20261204`) |
| 1.1 | R1 Audit existing app + ERPNext contribution matrix (A) | WSL shared | codex_ws1 / gpt-6.2-sol high | `d6816e38` | `A-existing-audit.md`, `A-contribution-matrix.md` | Done — 29-dependency matrix; resolved RN-02 (15 query artifact, 3 ERPNext 2-dp precision gap); root confirmed production has no >2dp quantities and no valuation (RN-03/04); publication scan clean |
| 1.2 | R2 Requirements + domain critique + Capture (B) | WSL shared | codex_ws2 / gpt-6.2-sol high | `032a02b1` | `B-requirements.md`, `B-domain-critique.md`, `B-capture.md` | Done — 84 REQ IDs; root re-ran dev SQL (SE docstatus 14/1573/160; items 774, batch 59, serial 19: match); publication scan clean |
| 1.3 | R3 Inventory domain research (C) | WSL shared | codex_ws3 / gpt-6.2-sol high | `9023c1c4` | `C-domain-research.md`, `C-feature-matrix.md`, `C-glossary.md` | Done — 28 patterns × 8 systems, 13 candidate invariants, 38-term glossary; root re-ran dev SQL (68 items with non-identity UOM conversion: match); publication scan clean |
| 1.4 | R4 Backend tech: Laravel PHP vs Rust (D) | WSL shared | codex_ws4 / gpt-6.2-sol high | `b352817b` | `D-backend-tech.md` | Done — root verified registry versions (laravel-rust 0.2.0 2026-12-04, 8 releases since 11-29; laravel/framework 13.45.0; go.laravel.com 0.2.0). Note: GitHub API open_issues_count=401 incl. PRs vs report's 73 issues |
| 1.5 | R5 Frontend research + component matrix (F) | WSL shared | codex_ws5 / gpt-6.2-sol high | `e1ab2c31` | `F-frontend-research.md`, `F-component-matrix.md` | Done — root verified npm: @nuxt/ui 4.13.1 MIT, element-plus 2.14.9 MIT, primevue 5.0.6 non-MIT license, @inertiajs/vue3+svelte 3.11.0; existing app uses frappe-ui 1.0.0-beta.72; publication scan clean |
| 1.6 | R6 Infrastructure + migration (H, I) | WSL shared | codex / gpt-6.2-sol high | `dcd0ddaf` | `H-infrastructure.md`, `I-migration.md` | Done — root re-ran dev SQL (Bin 1847, SLE 4182, 117 Σ-vs-Bin: match; cause traced to reco rows, RN-01); production volumes pending; publication scan clean |
| 1.7 | P1R-1 independent review: lost functionality / requirement gaps (A, B, C) | WSL shared | codex_ws3 / gpt-6.2-sol high | `7dbda7a6` | `reviews/P1R-1.md` | Done — 17 findings (10 High), all accepted; see REVIEW_FINDINGS |
| 1.8 | P1R-2 independent review: backend stack + infra (D, H) | WSL shared | codex_ws5 / gpt-6.2-sol high | `31004c8e` | `reviews/P1R-2.md` | Done — 10 findings (8 High), all accepted; D-010 recorded |
| 2.1 | G-ADV adversarial test catalogue (implementation-independent) | WSL shared | codex_ws4 / gpt-6.2-sol high | `0393da7a` | `G-adversarial-catalogue.md` | Done — 20 INV, 30 ADV scenarios; root verified eris/proptest registry versions; publication scan clean |
| 2.2 | P2-D domain model, invariants, testing strategy, draft prototype contract | WSL shared | codex_ws1 / gpt-6.2-sol xhigh | `d239b38c` | `G-domain-model.md`, `G-invariants.md`, `G-testing-strategy.md`, `CONTRACTS.draft.md` | Running |
| 2.3 | P2-R consolidated requirements baseline | WSL shared | codex_ws2 / gpt-6.2-sol high | `d307068d` | `docs/project/REQUIREMENTS.md` | Running |
