# 16 · Kufang v2 implementation plan (R1)

**Status:** approved by root under D-046 on 2026-12-04. The stack is set by D-045. The owner reviews the result at hand-off.

## Goal
At hand-off, the owner gets a complete, verified and independently reviewed R1 Kufang v2 on `main`:
- It covers every R1 requirement in `docs/project/REQUIREMENTS.md`.
- It runs from one Docker Compose project locally.
- It comes with a staging deployment plan that waits for the owner's confirmation (D-014, D-015).
- It includes a v2 importer client, so the `kufang-uploads` data can repopulate it (REQ-INTK-09).

## Architecture (root decisions D-048)
- **Location:** `kufang/` at the repository root, a single Laravel 13 application. The disposable `prototypes/` stay as evidence.
- **Runtime:**
  - PHP 8.5 with PHP-FPM, OPcache and Nginx, the configuration proven in the P3b `production-test` and `production` profiles.
  - PostgreSQL 18, pinned by digest.
  - One queue worker and one scheduler, built from the same image.
  - No Redis, Socket.IO or MariaDB. Sessions, queue/outbox and caches live in PostgreSQL (H-infrastructure).
- **Front end:**
  - Vue 3 + TypeScript + Inertia 3, built with Vite.
  - **Nuxt UI 4** components with a small token set for Chinese text, density and 44 px touch targets (F-frontend-research). If the first milestone's hard screens show real friction, the fallback is Element Plus 2. Root decides at the M1 gate.
  - An installable PWA shell (REQ-UX-01).
- **Modular monolith** under `kufang/app/Domain/<Module>`. Modules:
  - Catalog: items, units, categories, aliases and barcodes;
  - Places;
  - People: borrowers, staff and activities;
  - Stock: the ledger, posting, lots and serials;
  - Loans;
  - Counts;
  - Commissioning;
  - Drafts and Approvals;
  - Media;
  - Reports and Exports;
  - Notifications;
  - Intake, the agent API;
  - Access: auth, sessions, grants and scopes.
- **Module layout:** each module has command actions (one transaction, idempotency receipt, outbox intent) and read queries. Controllers stay thin. One Inertia page controller layer and one versioned JSON API (`/api/v1`) call the same actions, so both apply the same authorization.
- **Data model and engine:**
  - The canonical ledger design and invariants from `docs/project/contract/schema.sql` and CONTRACTS v1.0.20 (+ D-047) carry over as Laravel migrations: raw SQL where constraints, triggers or grants need it.
  - **Database roles:** a runtime app role, a migration role, an operator role and a backup role, with SCRAM authentication (R3-01/02).
  - **Engine port:** the inventory engine is ported from `prototypes/laravel-php` into the module structure, keeping its tested semantics. Test hooks live only in a test service provider that the `production` environment refuses (D-040).
- **Correctness gates:**
  - The P3 black-box runner (`prototypes/shared`) is retargeted to the production app's JSON API and must stay green (84/0/3 baseline, with the 3 P3c cases moved to M6).
  - Pest unit and feature tests on real PostgreSQL, and `contract/probes.sql`.
  - Playwright at 390×844 and 1440×900.
  - Larastan, Pint, `vue-tsc`, ESLint.
  - Composer, pnpm and lockfile audits plus a license check (MIT/free, D-013).
- **Site time:** America/New_York for business dates (REQ-TIME-01). All instants are stored as `timestamptz`.

## Milestones
Each milestone follows the tiered-delegation lifecycle:
1. A Codex Sol orchestrator runs it on `integration/<m>`.
2. Phase 0 drafts the milestone's contract addendum (`docs/project/contracts/<M>.md`: schema delta, routes, rules, error codes, test list). The orchestrator stops for root to freeze it before parallel slices start.
3. Root verifies the result itself.
4. A fresh reviewer on a different account reviews it.
5. The fixes are made.
6. The milestone merges to `main`.

For stock-affecting features, an independent test slice writes black-box cases from the frozen addendum alone (the S0 rule).

| M | Name | Scope (requirement IDs) | Exit gate highlights |
|---|---|---|---|
| **M1** | Foundation and engine port | App skeleton, Compose dev and production profiles, migrations and DB roles (R3-01/02), auth/sessions/CSRF/throttle/operator CLI (ACL-04), and the ported engine for every P3 contract operation, with D-047 applied: receipts, issues, transfers, counts, loans, commissioning replacement, drafts, approvals, private media, report jobs (AUD-03, AUD-06, TIME-01). Inertia + Nuxt UI shell, login, and the P3b page set rebuilt in Nuxt UI: holdings, draft review, count review, loan settlement, printable record, report. CI gate script | Runner 84/0/3 against `kufang/`; probes 87/87; Pest, Larastan, Pint, vue-tsc, Playwright at both viewports; the production profile refuses test hooks; root browser check; Nuxt UI go/no-go |
| **M2** | Catalog, places, people, access admin | CAT-01..04, LOC-01..02, PEO-01..02, BAT-01..04, SER-01..02, SCN-01..02, OPN-01, TRF-02, ACL-01..02: account, grant and scope administration, and the second-approver policy. Admin area. Identifier/alias/barcode service and reserved printable identifiers (for SCN-03 in R1.x) | Allowed and denied tests per rule; races for location retire/delete (LOC-02); phone CRUD flows; scan resolution with ambiguity |
| **M3** | Operations and audit | Full operator workflows on desktop and phone: RCV-01..03 (signature print and attach), ISS-01, TRF-01, DMG-01 (damage queue), ADJ-01 (approvals), LOAN-01..06, CNT-01..05, DRF-01 (autosave across devices), AUD-01, AUD-04, AUD-05 (corrections and retention), PRN-01 (Letter print plus queued PDF), UX-01..02 (PWA, touch, focus, preferences) | Independent black-box slice green; every R1 workflow completes at 390×844; concurrency tests (overdraw races, count recheck); print smoke |
| **M4** | Reports, exports, media, notifications | REP-01..06 and 08 (dashboard, browse views, historical cutoff, reconciliation, XLSX/CSV/print exports, queued jobs, saved views), MED-01..04 (covers, galleries, derivatives, dedup-aware cleanup), NOT-01 (inbox, Web Push with VAPID, opt-in daily expiry digest), IMP-05 (spreadsheet safety) | Export parity tests (totals, grouping, Chinese headers); formula-injection tests; authz recheck at execution and download; derivative and cleanup tests; push test notification |
| **M5** | Intake and agent API | IMP-01..04, INTK-01..08, MED-03, OPN-03: token-authenticated `/api/v1/intake` with preview, apply and idempotent replay; commissioning room targets with expected digests; per-room switch to live; observation and evidence mapping; published limits. **Importer client** `tools/uploads-v2/` (Python, uv), built in this repo against the uploads package format from its `docs/` (read-only, D-046). A local repopulation rehearsal (INTK-09) from current uploads data, aggregates only in committed reports | Preview has no writes; apply is atomic; identical replay writes zero; stale baseline rejected; rehearsal reconciles item and room totals against the uploads register (aggregate) |
| **M6** | Release readiness | OPS-01..05 and the dropped P3c checks (D-045): capped load smoke at 2 vCPU / 3 GiB and 1.5 GiB stress, R4-1 query plans, pgBackRest backups with WAL archiving, a PITR restore drill with measured RPO/RTO, the §6 release-transition drill (V1→V2 with a leased job), security review, accessibility pass, operator runbook. **Staging deployment plan** (Compose, Traefik labels, secrets, backup target, rollback) prepared and **not executed** | All gates green on a fresh checkout; RPO ≤15 min and RTO ≤2 h measured locally; load smoke with zero lost work; final independent review with no open High findings |

**Order and parallelism:** M1 comes first, because everything depends on it. M2 and M4's media and notifications groundwork can overlap once M1 is merged, as long as no files overlap. M3 needs M2's catalog and places. M5 needs M3's commissioning and operation actions. M6 comes last.

## Delegation and resources
- **Accounts:**
  - Orchestrators and workers use `gpt-6.2-sol` (high), with `serviceTier: "priority"`, spread over `codex_ws1`..`ws5`.
  - Reviewers run on a different account from the author. The personal `codex` account is preferred for reviews.
  - Usage-limit failures are re-delegated, as in P3b.
- **Host limits:** at most 3 heavy workers, one browser suite and one benchmark at a time. Port blocks are `8300 + 10n`. Containers are named `kufang2-<m>-*`, capped, and removed after use.
- **State files:** the ledger, `PROJECT_STATE` and `REVIEW_FINDINGS` are updated at every milestone. Each milestone merges to `main` only after root verification and an independent review.

## Owner gates (D-046)
1. Any write to the staging/sample server or any other server needs the owner's confirmation of the concrete plan (prepared in M6).
2. Production ERPNext and production data stay untouched. Cutover is paused.
3. `kufang-uploads` and `kufang-capture` are read-only. The v2 importer client lives in `tools/uploads-v2/` and is handed to the owner.

## Hand-off package
- `main` with all milestones merged.
- `docs/investigation/00-executive-summary.md` and `15-risks.md`.
- A results file per milestone, plus the release gate evidence.
- The operator runbook and the staging deployment plan.
- The list of "root decision under D-046" entries for the owner to review.
