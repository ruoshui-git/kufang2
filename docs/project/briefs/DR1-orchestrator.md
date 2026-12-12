# Orchestrator brief: DR1 — domain research (tracking, sets, relationships, location records, management scope)

**Role:** You are the orchestrator for research milestone DR1. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`
(evidence standard, publication rules). Root (Claude, on the Windows host) owns decisions, verification, the
independent review and merges. **This is research and design only: no product code in `kufang/`, no migrations,
no writes to any site.**

**Scope source:** `docs/investigation/dr1/00-owner-request.md` is the owner's request, verbatim. Read all of it.
It defines Phases 1–7 and deliverables 1–11. This brief only adds how to run DR1 in this repo.

## Where you work

Two T3 worktrees were made for DR1. Work only in them, and give every worker their absolute paths:

| Repo | Worktree | Branch | Visibility | Holds |
|---|---|---|---|---|
| kufang2 | `/home/ruoshui/.t3/worktrees/kufang2/integration-dr1-257421d12156d2a7` | `integration/dr1` | **PUBLIC** | the investigation package, `docs/investigation/dr1/` |
| kufang-uploads | `/home/ruoshui/.t3/worktrees/kufang-uploads/research-dr1-15a989888a6468a9` | `research/dr1` | private | row-level data: the real-data report, the dataset, the review queue, the note-update dry run |

- **Never write in `/home/ruoshui/code/kufang2` or `/home/ruoshui/code/kufang-uploads`** (the main checkouts).
  Another root and its M8 orchestrator are working in kufang2 right now; its worktrees `integration-m8-*`,
  `t3-m8-*` and threads are off-limits. Don't message them.
- **Don't edit** `docs/project/{PROJECT_STATE,TASK_LEDGER,DECISIONS,REVIEW_FINDINGS,CONTRACTS}.md`,
  `contracts/`, `contract/` or anything under `kufang/` and `tools/`. Root records ledger rows and decisions.
  Your state file is `docs/investigation/dr1/STATE.md` (progress, worker task IDs, open questions); keep it current
  so a replacement orchestrator can resume.
- In kufang-uploads, add **new files only** (under one new top-level directory you choose after reading its
  conventions; recommend the name in your report). Never edit `capture/`, `register/`, `batches/`, `ledger/`,
  `catalog-exports/`, `excluded/`, `docs/` or `tools/kufang_import/`. Never read `credentials/` or `backups/`.
- Workers write only the files you assign them and **do not commit**. You commit and push both branches
  (`git push -u origin integration/dr1` and `research/dr1`). No force pushes.

## Sources (all read-only)

- **Prior research, build on it, don't repeat it:** `docs/investigation/` (especially `A-existing-audit.md`,
  `A-contribution-matrix.md`, `B-*.md`, `C-domain-research.md`, `C-feature-matrix.md`, `G-domain-model.md`,
  `G-invariants.md`, `I-migration.md`, `ROOT-NOTES.md`), `docs/project/REQUIREMENTS.md`, `DECISIONS.md`
  (D-001…D-099), `CONTRACTS.md` and `contracts/M1..M7.md`. Where DR1 disagrees with a decision, say so in the
  decision log as a **disagreement** with evidence; never edit the decision.
- **v2 as built:** `kufang/` on `main` (Laravel 13, PostgreSQL 18, Vue 3/Inertia/Nuxt UI 4; migrations in
  `kufang/database/migrations`, the engine schema in `contract/schema.sql`). M8 is in progress: you may read
  `origin/integration/m8` with `git show`/`git diff` from your own worktree, never its worktree directory.
  The recommendations must say how they fit the v2 that exists: what is reused, what changes, what is new.
- **Current app:** `/home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory`
  (+ `frappe` v16.51.0, `erpnext` v16.50.0 source in the same bench). Its ERPNext Docker stack is stopped; leave it.
- **Kufang Capture:** `/home/ruoshui/code/kufang-capture` (source).
- **kufang-uploads:** read `AGENTS.md`, `docs/` (incl. `app-model.md`, `naming.md`, `workflow.md`, `v2-path.md`,
  `app-requests/2026-11-22-locations-and-recounts.md`, `chatgpt/`), `capture/` (fresh pull, tag
  `capture-20261212T181824Z`; `capture/INDEX.md`; the **电子产品** folder holds `T1/105 E`, `T2/A11 E`, `T2/B04 E`),
  `register/kufang-register.csv`, `ledger/`, `batches/*/` (notes, reports, review files), `excluded/`,
  `catalog-exports/20261208T095706Z-production/` (latest live catalog with notes),
  `reconciliation/`. Photos: `/home/ruoshui/code/kufang-capture-photos` (`originals/` by sha256). Look at photos
  where they help; they never leave the private repo or `kufang2-data`.
- **Production copy (D-005):** container `kufang2-proddata-mariadb` (running; root started it), databases
  `prod_20261204` (current production before the 2026-12-07 batch) and `prod_20261111`. Read-only `SELECT` only:
  `docker exec kufang2-proddata-mariadb sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" prod_20261204 -e "SELECT ..."'`.
  Row-level results go only to the private worktree; public docs get aggregates. Don't stop, restart or alter it.
  The 12-07 batch (81 items, the 电子产品 category) is in the 12-08 catalog export and the register, not in the DB.
- **Web:** allowed for external software research and manufacturer documentation (prefer official docs, source
  repos, migrations, tests; record URL, version and access date).

**Never:** contact staging, production, the VPS, the Capture server, DNS or GitHub settings; run
`kufang-uploads` tools (`tools/remote.sh`, `kufang-import`, `export-catalog`, `tools/v2/run`); start Docker stacks
or app servers (M8 is running timing-sensitive gates on this host). If a question can only be answered by a live
system or a fresher production copy, put it in your report and root will fetch it.

## Deliverables (file layout; adjust names if needed, keep the numbering)

Public, `docs/investigation/dr1/` (no row-level data: no item codes, Capture IDs, photos, room-by-item listings
or personal data; generic item kinds, manufacturer model names and aggregate counts are fine):
1. `01-executive-summary.md`
2. `02-external-software.md` (+ `02a-feature-matrix.md` if useful) — sources with versions
3. `03-existing-audit.md` — Kufang/ERPNext/v2/Capture/uploads: functionality, who provides it (Kufang vs ERPNext
   vs v2), dependencies, reusable parts, limits, migration risks, unfinished v2 work. A delta on `A-*`/`B-*`, not a rewrite.
4. `04-real-data-summary.md` — aggregate findings and anonymized patterns; points to the private report
7. `07-ui-ux.md` — workflows and screen designs (mockups as static HTML go to
   `/home/ruoshui/code/kufang2-data/dr1-mockups/` with an `index.html`; real examples allowed there, it is outside the repo)
8. `08-domain-model.md` — conceptual model, proposed PostgreSQL schema sketch and integrity constraints, transaction
   and audit architecture, allocation/availability, sets, relationships, location records, management scope, permissions,
   API shape; competing designs with trade-offs, operational cost and migration impact
9. `09-migration-and-preservation.md` — ERPNext → v2 mapping for the new concepts, the idempotent dataset → v2 import
   plan (ID mapping, duplicate detection, validation, unresolved-record reporting), the interim note-update approach
10. `10-roadmap.md` — implementation priorities and dependencies as candidate milestones, with real-data test scenarios
11. `11-decision-log.md` — IDs `DR1-NN`: confirmed (cite the existing D-ID or owner text), recommendation, disagreement,
    open question. **Don't use `D-NNN` numbers**; root assigns those after the owner decides.
- `STATE.md`, and `reviews/` for the challenge review.

Private, in the kufang-uploads worktree:
4. the full real-data investigation report (row-level, with Capture collection/entry IDs, item codes, photo sha256s)
5. the structured dataset (sets, relationships, location records, scope changes, model facts): a documented schema,
   a validator script (stdlib Python, offline, runs from the repo root, exits non-zero on errors) and its result
6. the review queue (uncertain findings, each with evidence and the question for the owner)
- the optional production note-update **dry run**: proposed text per item, generated reproducibly from the dataset
  by a script, plus a diff against the current notes in the 12-08 catalog export. Never applied.

Dataset rules (owner's Phase 4/5): stable local IDs that don't change across reruns; Capture collection + entry IDs and
item codes where known, else a stable source reference (never an invented item code); relationship type or membership,
quantities, location, evidence and provenance, `verification` (e.g. confirmed-by-source / proposed / rejected),
open questions, mapping and import status. Proximity in a photo is not set membership; appearance or storage place
is not compatibility. Compatibility claims need manufacturer documentation (URL) or an explicit owner/source note.
Format: follow kufang-uploads conventions (it uses JSON with schemas, e.g. `docs/chatgpt/decisions.schema.json`).

## Suggested slices (adjust and explain)

Phase 0 (you): read the sources above, fix the dataset schema and the deliverable layout, write `STATE.md`. Commit.
Phase A (parallel workers, research role, `isolation: "shared"`, each told to `cd` into the worktree(s) above):
- **A1 Ecosystem audit** (Phase 1) → `03-existing-audit.md`.
- **A2 External, open source at source level** (ERPNext/Frappe incl. Product Bundle, Asset, Serial and Batch Bundle,
  Item Alternative; Odoo stock/kits/lots/packages/maintenance; Snipe-IT assets/accessories/components/consumables/kits
  and checkout-to-asset; GLPI computers/peripheral connections and cartridge-to-printer-model compatibility;
  InvenTree parts/BOM/installed-in/related parts; Part-DB; Homebox) → `02-external-software.md` part 1. Read source,
  migrations and tests; cite commit or version.
- **A3 External, commercial and docs-level** (Rentman, Cheqroom, Sortly, plus any better candidates such as
  EZOfficeInventory, Booqable, Itefy) → part 2 of `02`. Mark marketing-only claims as unverified.
- **A4 Real data: electronics and consumables** (the three 电子产品 collections first, then printers/toner/drums,
  label printers, dispensers and their supplies across both temples; manufacturer verification) → private report
  sections + dataset records.
- **A5 Real data: everything else** (佛像 and 底座, dedicated accessories, recognizable uncounted items, collections
  named 不追踪/未详细记录/不完善, location-record candidates, notes that encode relationships, items that strain the
  four tracking modes) → private report sections + dataset records.
- **A6 UI/UX** (temple_inventory frontend and its `UI_UX_DECISIONS`/design docs, Capture UI, v2 UI on main and the
  M8 direction, Nuxt UI 4 components) → `07-ui-ux.md` draft, mockups.
Phase B (you or one synthesis worker, after A): `08`, `09`, `10`, `11`, `04`, `01`, the review queue, the dry run.
Phase C: a **fresh challenge reviewer** (new worker thread that wrote none of it) reads the whole package and the
private report and challenges conclusions: unsupported claims, enterprise complexity without need, conflicts between
workers, places where the owner's proposals were rubber-stamped, missed v2 constraints. Record findings in
`reviews/DR1-C1.md` with dispositions, reconcile, and rerun the validator. One further bounded recheck at most.

## Accounts and limits

- You: `codex_ws2` / `gpt-6.2-sol`, high. Workers: `codex_ws3`, `codex_ws4`, `codex_ws5`, `codex` with `gpt-6.2-sol`
  (high; `gpt-6-luna` for bounded mechanical work), `target.options: { serviceTier: "priority" }`. **Don't use
  `codex_ws1`** (M8) and don't use `codex_personal` (login revoked). Spread workers across accounts; at most 5 at once.
  On a usage-limit failure, re-delegate on another listed account and note it in `STATE.md`.
- Don't poll workers; wait for their notifications.

## Exit gate

- Every deliverable 1–11 exists, cross-linked, each claim labelled Verified / Assumption / Hypothesis / Recommendation
  with evidence per `AGENTS.md`.
- The dataset validator passes; record counts by type and verification status match the private report.
- Publication scan of the kufang2 diff (`git diff origin/main...integration/dr1`): no item codes (`ITM-`), Capture
  ULIDs, sha256 photo names, personal names, hostnames or secrets. Show the grep commands and results.
- Challenge review done, findings dispositioned.

## Report

Use the format in `ORCHESTRATION.md`, with both branch heads, the worker task IDs/accounts, dataset counts, the
publication scan, and the top owner questions. Report `DR1 READY`, then wait in your thread for root. If you hit a
`DECISION NEEDED` that blocks a whole phase, report it and continue with the parts that don't depend on it.
