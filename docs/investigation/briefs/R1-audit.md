# R1: Workstream A — Audit the existing Kufang app and ERPNext/Frappe contribution

Follow `_common.md` in this folder first.

## Owned files
`docs/investigation/A-existing-audit.md`, `docs/investigation/A-contribution-matrix.md`.

## Goal
Determine, from **actual execution paths** (not docs alone), what ERPNext and Frappe genuinely contribute to the current application, and what a rewrite would have to implement itself.

## Do
1. Architecture & dependency audit (`A-existing-audit.md`): backend modules in `temple_inventory/`, custom DocTypes, hooks, patches, whitelisted APIs, background jobs, scheduler, notifications/push, frontend architecture (`frontend/src`: routes, controllers, services, state), tests (count and kind per suite), CI (`.github`), deploy (`deploy/`), dev tooling. Size metrics (files/LOC per area). Note which code exists only to adapt to ERPNext (workarounds, shims, "native_*" layers, presenters, read caches, projections).
2. Contribution matrix (`A-contribution-matrix.md`): one row per feature/dependency. Columns: user-facing function | ERPNext part | Frappe part | our backend | our frontend | implicit ERPNext behavior relied on | value (High/Med/Low, why) | constraints/workarounds/complexity it causes | what v2 must implement | mature library/Laravel feature that could replace it | correctness risks & edge cases | evidence (repo `path:line` + upstream `apps/erpnext/...` or `apps/frappe/...` path).
   Must cover at least: Stock Ledger Entry & valuation (and whether valuation is used at all), Bin/balances, Stock Entry types used, Stock Reconciliation (counts), batches & expiry, serial numbers / Serial and Batch Bundle, cancellation/amendment, backdated posting & reposting (Repost Item Valuation), negative stock settings, warehouse tree (Area → Room → Shelf, loan/damaged warehouses), UOM & conversions, item/item group, naming series & item codes, permissions (roles, User Permissions, DocType perms, `native_access`), authentication/session, File/attachments/images/privacy, reports/browse/exports (Excel), imports, version/audit history, comments, notifications, background jobs (RQ), print formats/labels, PWA/push, scheduler, desk usage.
3. For stock-critical paths trace the actual call chain (our endpoint → ERPNext controller → ledger/bin update), including locking, `for update`, idempotency (request identity), version checks, and what happens on cancel and on backdated entries. Cite upstream code lines.
4. Section "Most valuable functionality lost by removing ERPNext" — ranked, with the effort/risk to re-implement each.
5. Section "ERPNext-imposed complexity" — ranked list of complexity that would disappear.
6. Quantify current production-like data from the dev DB (counts of items, warehouses, SLEs, stock entries by type, reconciliations, batches, serials, files, users) — aggregates only.

## Not in scope
Requirements inventory (R2), external systems (R3), choosing a new stack (R4).
