# A. Existing Kufang architecture and dependency audit

**Verified** — Traced the app at `65efa5e`, adjacent Frappe `v16.51.0` (`6b450a1`) and ERPNext `v16.50.0` (`7474d9e`), and read the development database through aggregate SELECTs on 2026-12-04. The reference worktrees had pre-existing edits. The ERPNext stock-ledger working-tree diff changes log formatting. Pins match the deployment recipe. App source paths are relative to the app root. Upstream paths begin with `apps/frappe/frappe` or `apps/erpnext/erpnext`. Evidence: `git rev-parse --short HEAD`, `git describe --tags --always`, `git status --short --untracked-files=no`, `git diff -- erpnext/stock/stock_ledger.py` in the reference checkouts, `deploy/versions.env:1`, and the SELECTs below.

## Architecture and ownership

| Area | Verified execution and ownership |
|---|---|
| Stock operations | ERPNext Stock Entry and Stock Reconciliation are the drafts and posted vouchers. App RPCs create, save, confirm, duplicate, cancel, amend and serialize them. App movement kinds map to native purposes and app-specific settlement links live on voucher lines. `temple_inventory/native_api.py:278,380,603,640,751,801`; `temple_inventory/native_stock.py:16,315,496`. |
| Stock reads, counts and opening | ERPNext SLE/Bin, Batch, Serial No and bundles store stock. App point-in-time readers, count review and opening validation shape native writes. The newest initial-count admin API has a guarded history fold/replacement path. `temple_inventory/native_balances.py:169,184,209`; `temple_inventory/counts.py:37,241,384,487`; `temple_inventory/opening.py:168`; `temple_inventory/initial_count.py:844,918,1004`. |
| Catalog and locations | Item, Item Group, UOM/UOM Category and Warehouse are native. App supplies barcode pickers, tracking/lifecycle rules, unit labels/conversions, location topology rules and path presentation. `temple_inventory/catalog.py:48,308,683,998,1083,1249`; `temple_inventory/units.py:58,112`; `temple_inventory/conversions.py:10`; `temple_inventory/native_topology.py:38,105,164,243`; `temple_inventory/warehouses.py:152,295`. |
| Access and session | Frappe supplies login/session/CSRF, DocType permissions and User Permissions. The app installs four native inventory roles, evaluates app/document eligibility and related data scopes, and returns action/capability flags to Vue. `temple_inventory/roles.py:5,85`; `temple_inventory/native_access.py:59,99,160,179,250`; `temple_inventory/session.py:9`; `temple_inventory/native_api.py:380`; `apps/frappe/frappe/auth.py:81,121`; `apps/frappe/frappe/permissions.py:81,347`. |
| Whitelisted APIs | 142 `@frappe.whitelist` declarations across 25 modules, including the guest-enabled session handshake. Domains include stock/counts, activity/loans, catalog, hierarchy, reports, configuration/preferences, files/printing, imports/exports, and notifications/push. A permission suite enumerates policies for whitelisted endpoints. Evidence: `rg -n '^[^#]*@frappe.whitelist' temple_inventory --glob '*.py'` (142 lines, 25 paths); `temple_inventory/session.py:9`; `temple_inventory/tests/test_permissions.py:799`; `frontend/src/services/frappeServices.ts:111,194`; `apps/frappe/frappe/handler.py:66`. |
| Browse, reports and exports | ReportContext scopes and preloads native data. App projections build browse/group/filter/total/paging behavior and feed exports. Current stock uses Bin actual quantity, dated batch data and current Serial No status. As-of uses the last active SLE and signed bundle/legacy allocations. Private export artifacts carry an access manifest and a download-time recheck. `temple_inventory/report_sources.py:100,901,926,964,1157`; `temple_inventory/projections.py:711,1894`; `temple_inventory/browse.py:337,653,969`; `temple_inventory/exports.py:136,555,1386,1563`. |
| Import, media and print | App supplies spreadsheet templates, staged previews and plan hashes, rechecks and retry reporting, item-image derivatives, attachment scoping and Chinese print layouts. Uses native Document/File/PDF utilities. Four print format directories are `pandianbiao`, `pandiandan`, `wuzibiaoge` and `wuzidanju`. `temple_inventory/imports.py:322,825,1091,1137,1186,1216,1310,1595`; `temple_inventory/native_files.py:75,125,164`; `temple_inventory/item_images.py:65,141`; `temple_inventory/printing.py:161,209,510,521,544`; `temple_inventory/hooks.py:146`; `git ls-files temple_inventory/temple_inventory/print_format`. |
| Notifications and jobs | Voucher hooks enqueue movement notifications after commit. Recipients are checked against settings, app eligibility and native read rights. Frappe Notification Log serves Desk and the app inbox. Its insert hook schedules per-device Web Push with further access checks. RQ also runs large count actions, imports, exports and warehouse rename. App daily tasks are expiry digest and durable revision pruning. ERPNext independently schedules reposts. `temple_inventory/hooks.py:38,52,344`; `temple_inventory/notifications.py:73,153,211,227,248,447`; `temple_inventory/push.py:137,208,216`; `temple_inventory/native_api.py:681`; `temple_inventory/imports.py:1233`; `temple_inventory/exports.py:124`; `temple_inventory/warehouse_rename.py:148`; `apps/frappe/frappe/utils/background_jobs.py:17,76`; `apps/erpnext/erpnext/hooks.py:466`. |
| Frontend routes, controllers and state | Vue 3/TypeScript SPA at `/inventory`, Vite/Frappe UI integration, Vue Router, Cropper, ZXing WASM and PWA build. Route registry covers browse, movements, loans, counts, inventory, catalog, setup, settings, imports and notifications. Thin page wrappers mount feature controllers/presenters. Shared composables govern responsive layout, views, filters and selection. App provides typed services, reference state and browse memory. Controllers hold reactive editing/navigation state, including browser recovery and preferences. Frappe transport uses a method envelope, session refresh and CSRF. `frontend/package.json:21`; `frontend/vite.config.ts:5,20,72`; `frontend/src/router.ts:12`; `frontend/src/lib/routeRegistry.ts:137,184,326,434,518`; `frontend/src/App.vue:14,41`; `frontend/src/lib/api.ts:27,97`; `frontend/src/features/documents/useOperationEditor.ts:346`; app `AGENTS.md:25,33,44`. |
| Desk | Frappe opens the SPA via app launcher and gives staff native forms for shared records. App hooks also apply to those writes. SPA hands off unsupported voucher purposes, and a plain Desk count edit can clear stale app review context. Desk activity frequency is unverified. `temple_inventory/hooks.py:13,25,75`; `temple_inventory/native_api.py:278`; `temple_inventory/counts.py:516`; `frontend/src/features/documents/OperationEditorView.vue:789`; `apps/frappe/frappe/desk/form/load.py:23`; app `AGENTS.md:33,47`. |

**Verified** — Nine app DocType definitions under `temple_inventory/temple_inventory/doctype/`: Inventory Activity and Inventory Activity Type (context), Inventory Count Review and Temple Inventory Allowed Warehouse (child tables), Inventory Export Request and Inventory Import (jobs), Inventory Push Subscription (devices), Inventory Read Revision (cache), and Temple Inventory Settings (singleton). The Custom Field fixture has 35 entries: Stock Entry 13, Stock Reconciliation 10, Stock Entry Detail 5, Warehouse 3, Batch 2, Item 1, UOM 1. Installation also creates role and UOM metadata. Evidence: corresponding DocType JSON files, Python JSON count grouped by `dt` in `temple_inventory/fixtures/custom_field.json:1`, `temple_inventory/deployment.py:21,35,68`, `temple_inventory/roles.py:85` and `temple_inventory/schema_audit.py:36,91`.

**Verified** — Active hooks cover install/migrate, Custom Field sync, three website renderers, Jinja formatting, two native mixins, document validation, after-commit cache invalidation/events, File/export/push permissions, request/job hooks and two daily tasks. Nine post-model-sync patch entries cover timezone, expiry links, image optimization (two invocations), push hashes, obsolete count fields, roles and warehouse names. Evidence: `temple_inventory/hooks.py:13,17,21,25,65,72,146,334,344,351,356` and `temple_inventory/patches.txt:1`.

## Stock write execution

### Movement posting

1. **Verified** — Vue calls `native_api.create_document` or `save_document`, then `submit_document`. Creation hashes user, DocType and request ID, locks User, checks the key under lock, and returns the original document on replay. The fixture makes the key unique and the hook protects it from edits. The replay returns based on identity without comparing payloads. Child-line updates retain existing native row identities and unknown fields. Frappe commits successful unsafe HTTP requests. `frontend/src/features/documents/useOperationEditor.ts:330,346,362`; `temple_inventory/native_api.py:286,292,603,624`; `temple_inventory/fixtures/custom_field.json:100,128`; `temple_inventory/native_stock.py:131`; `apps/frappe/frappe/handler.py:66`; `apps/frappe/frappe/app.py:458`.
2. **Verified** — Save/cancel compare the supplied version against the locked document's `modified`. Confirm locks the parent, checks submit/scope, replays a submitted voucher for the recorded original confirmation version, otherwise checks version and draft status. Current-time mode updates the posting timestamp at confirmation. Frappe also checks latest timestamp and valid transitions, and loads the previous document with `for_update=True`. The outer app POST wrapper retries deadlocks up to three attempts with rollback between attempts. `temple_inventory/native_access.py:30,142,151`; `temple_inventory/native_api.py:638,749`; `apps/frappe/frappe/model/document.py:1090,1350,1394,1426`.
3. **Verified** — The app locks old/new warehouses in sorted order for Stock Entry validation, and hooks before submit/cancel cover several stock-writing native controllers. Structured movements validate scope, Item, UOM, tracking and location state. Outgoing lines are aggregated by item/source and batch, then compared to lock-protected posting-time SLE balances. Future posting is rejected. Loan settlements additionally lock original loan parents in sorted order and validate original line quantity, lot and serial remainders. `temple_inventory/hooks.py:25,38`; `temple_inventory/native_balances.py:209,220,357`; `temple_inventory/native_stock.py:76,189,251,315,417,496,582`.
4. **Verified** — `StockEntry.on_submit → update_stock_ledger → StockController.make_sl_entries → stock_ledger.make_sl_entries`. Source is negative `transfer_qty` and target positive, with linked source-to-target rate/bundle behavior. Core submits SLE Documents, runs native bundle processing, updates current-voucher quantity/valuation, shifts later running quantities and updates Bin. Bin has a unique item/warehouse key and concurrent creation handles a unique collision with a savepoint. Stock Entry then writes GL as configured and checks for future repost. `apps/erpnext/erpnext/stock/doctype/stock_entry/stock_entry.py:584,2290,2331,2392`; `apps/erpnext/erpnext/controllers/stock_controller.py:333,1452`; `apps/erpnext/erpnext/stock/stock_ledger.py:109,175,253,1984`; `apps/erpnext/erpnext/stock/doctype/stock_ledger_entry/stock_ledger_entry.py:265`; `apps/erpnext/erpnext/stock/utils.py:227`; `apps/erpnext/erpnext/stock/doctype/bin/bin.py:252,273`.

### Count, opening and queued actions

1. **Verified** — `counts.save_count` locks authorized physical Warehouse rows, compares reviewed quantities/serials against the chosen posting-time baseline and rejects stale rows. Blank/unreviewed, explicit zero and matching quantities have distinct meanings. Match-only creates no reconciliation and leaves a previous draft intact. Only differences become native items, with reviewed context on the child table. The submit/Desk validation hook rechecks the baseline where review context applies. Ordinary/batch baseline uses set-based reads under the warehouse guard, with locking reads available for serial history. `frontend/src/features/counts/useCountEditor.ts:155,188`; `temple_inventory/counts.py:37,48,241,384,487,531`; `temple_inventory/native_balances.py:169,184,284`.
2. **Verified** — `StockReconciliation.on_submit → update_stock_ledger → make_sl_entries` uses the same stock pipeline. A normal reconciliation can set running balance at the specified time. Tracked stock has specialized native bundle paths for current and counted quantities. Opening Stock is a native reconciliation purpose. The app guards against conflicting item/location history, validates tracking and can reuse valuations or allow zero. The opening importer also writes native reconciliations from its worker. `frontend/src/features/opening/useOpeningEditor.ts:121,137`; `temple_inventory/opening.py:12,24,137,168`; `temple_inventory/imports.py:1595,1726`; `apps/erpnext/erpnext/stock/doctype/stock_reconciliation/stock_reconciliation.py:136,827,899`; `apps/erpnext/erpnext/stock/stock_ledger.py:2455`.
3. **Verified** — Reconciliations over 100 items take a Frappe document queue lock and enqueue submit/cancel after commit. The job restores the initiator's identity, reloads the document, rechecks the action permission, retries native deadlocks, and writes a failure comment when needed. Explicit confirmation version validation occurs in the request phase. ERPNext also has native large-document submit/cancel wrappers. `temple_inventory/native_api.py:43,662,681,699,721,749`; `apps/erpnext/erpnext/stock/doctype/stock_reconciliation/stock_reconciliation.py:1307`.
4. **Verified** — Administrator-only initial-count APIs fold supported history or replace one opening per room. They compare locked snapshots, walk dependencies, reject financial and other blockers, clear permitted native rows, rebuild Bin/Batch, submit fresh native openings and verify quantities/rates and unchanged neighboring rooms. Replacement stores a same-transaction account receipt and rejects mismatched payload replay. No direct callers for the three endpoints were found in `frontend/src`. `temple_inventory/initial_count.py:72,779,820,844,918,1004`; `temple_inventory/initial_count_cleanup.py:341,601,666`; `rg -n 'initial_count[.](state|reset|replace_openings)' frontend/src` returned no matches.

### Cancellation, backdating and negative stock

- **Verified** — Stock Entry reruns posting with reversed leg order on cancel. Stock Reconciliation uses `make_sle_on_cancel`. ERPNext marks original SLEs canceled, inserts reversed entries and runs GL cancellation and repost procedures. A submitted voucher-specific repost in progress blocks cancellation, and a queued one can be skipped. App loan cancellation shares the original-parent lock with settlements and rejects active settlements. Amend creates a linked draft from the canceled voucher and restores tracking or zero-value allowances when needed. Canceled native bundles can be detached, so the app resolves the original via voucher/line/warehouse metadata and rejects ambiguity. `temple_inventory/native_stock.py:586`; `temple_inventory/native_api.py:751,801,833`; `temple_inventory/native_balances.py:17,41,60`; `apps/erpnext/erpnext/stock/doctype/stock_entry/stock_entry.py:618,2290`; `apps/erpnext/erpnext/stock/doctype/stock_reconciliation/stock_reconciliation.py:149`; `apps/erpnext/erpnext/stock/stock_ledger.py:125,216,244`; `apps/frappe/frappe/model/document.py:1448`.
- **Verified** — Allowed backdating updates quantities synchronously. Native ordering uses posting datetime then creation. Later active running quantities shift up to a reconciliation boundary and later negative quantities are checked. Native routines use locking reads for future-ledger detection/replay. Bin can fall back to the latest SLE actual quantity after backdating/cancellation. A separate Repost Item Valuation handles future/dependent valuation and GL, created by voucher or item depending on settings and forced on cancellation. `apps/erpnext/erpnext/stock/stock_ledger.py:175,1934,2408,2490,2552`; `apps/erpnext/erpnext/stock/doctype/bin/bin.py:273,317`; `apps/erpnext/erpnext/controllers/stock_controller.py:1964,2477,2584`; `apps/erpnext/erpnext/hooks.py:466`; `apps/erpnext/erpnext/stock/doctype/repost_item_valuation/repost_item_valuation.py:407,496,523,711`.
- **Verified** — Core examines global and per-Item negative stock settings and has specific serial/batch safeguards. App structured Stock Entry independently checks posting-time item and lot availability. The dev snapshot has global negative stock and reservation disabled, with no per-Item negative override. `temple_inventory/native_stock.py:251`; `apps/erpnext/erpnext/stock/stock_ledger.py:1393,2552,2726`; `apps/erpnext/erpnext/stock/doctype/serial_and_batch_bundle/serial_and_batch_bundle.py:781,1694`; dev SQL below.
- **Hypothesis** — Warehouse locking can serialize unrelated items in a busy room and wide counts can contend across rooms. Count, settlement and initial-count/fold lock sets differ. Source inspection does not establish contention or deadlock rates. `temple_inventory/native_balances.py:357`; `temple_inventory/counts.py:37`; `temple_inventory/native_stock.py:496`; `temple_inventory/initial_count.py:1018,1027`.

### Valuation

**Verified** — Valuation is exercised. Core computes ledger/voucher values and posts stock GL in the configured dev company. The opening editor/import expose valuation rate, and the initial-count admin path verifies stock values/rates with explicit blockers for financial effects. Routine stock balance/report grouping reads quantity. The audit cannot distinguish staff's operational reliance on GL or valuations from native side effects and sample seeding. `apps/erpnext/erpnext/controllers/stock_controller.py:333`; `apps/erpnext/erpnext/stock/stock_ledger.py:175,1197,1984`; `frontend/src/features/opening/OpeningEditorView.vue:89,117,491`; `temple_inventory/imports.py:322`; `temple_inventory/initial_count.py:884,910`; `temple_inventory/report_sources.py:926,964`; dev SQL below.

**Verified** — The private data-entry workspace documents an independent HTTP consumer of these paths. New packages default to initial-count mode, with complete room targets and verification of affected and untouched rooms. It documents digest-guarded `state`, `replace_openings` and confirmed `reset`, and attachment archival before history removal. Transaction mode documents deterministic native create/submit requests, real transfers identified during Capture review and reconciliation corrections. This corroborates why initial-count API behavior matters despite the lack of a SPA caller. Evidence: `kufang-uploads/docs/app-model.md:76,97` and `kufang-uploads/docs/workflow.md:100,121`, corroborated in `temple_inventory/initial_count.py:546,918,1004`. Workflow documentation was read, and importer tools and live targets were outside this audit.

## Source size, tests and delivery

**Verified** — Counts use `git ls-files -z` and Python `len(Path.read_text().splitlines())`. Lines are physical, including comments/blanks. Backend app excludes tests. Metadata includes app JSON/TXT outside public/test/sample assets. Frontend excludes generated files.

| Area | Files | Lines |
|---|---:|---:|
| Backend Python | 88 | 30,231 |
| Of which top-level modules | 57 | 29,919 |
| App metadata | 18 | 3,359 |
| Frontend src | 350 | 84,292 |
| Of which features | 136 | 46,090 |
| Of which shared components/composables | 100 | 15,857 |
| Of which libraries/services | 71 | 9,353 |
| Of which styles | 8 | 11,819 |
| Of which pages | 30 | 901 |
| Backend test Python including helpers | 45 | 23,191 |
| Frontend test TS outside browser/performance | 206 | 50,780 |
| Browser test TS including helpers | 47 | 16,182 |
| Performance TS/MJS | 2 | 208 |
| CI YAML | 4 | 721 |
| Deploy text including deploy tests | 33 | 8,045 |
| Dev text | 2 | 103 |
| Scripts text including script tests | 13 | 1,326 |

| Suite | Verified inventory and kind |
|---|---|
| Native backend | 39 `test_*.py` files, 43 case classes in the runner, 614 own `test_*` method definitions by Python AST. Stock, counts, concurrency/denials, catalog, role scope, reports, imports/exports, print, serials, cache and units. Runner selects class-owned methods once, rejects inner commits and rolls back its outer transaction before comparing audit counts. `temple_inventory/tests/test_native_inventory.py:12,81,129,144`. |
| HTTP adversarial harness | 4 Python files under `temple_inventory/tests/adversarial/`, with 10 named race scenarios, separate from unittest method count. Historical disposable-site scripts can rerun scenarios. `temple_inventory/tests/adversarial/scenarios.py:1,99,1867`; `notes/evidence/audit-run.sh:2,17`. |
| Vitest | 183 spec files, 1,135 literal-name `test/it` declarations by regex. Unit/component/controller tests with Vue Test Utils/jsdom. Runtime parameterized/generated cases are outside static counts. `frontend/vitest.config.ts:12`; `frontend/package.json:17,31`. |
| Mocked Playwright | 35 specs and 126 literal-name declarations. Covers interaction, visual/browse, workflow and permissions. Native-server excluded by config. `frontend/playwright.config.ts:5`; `frontend/tests/browser/ui-layer-contract.spec.ts:1`. |
| Native Playwright | 9 specs and 37 literal-name declarations plus generated role cases and optional screenshots. Real Frappe sessions and native acceptance. `frontend/playwright.native.config.ts:7`; `frontend/tests/browser/native-server/acceptance.spec.ts:39`; `frontend/tests/browser/native-server/roles.spec.ts:136,711,746`. |
| Browser performance | 1 spec, 1 literal-name declaration, and one support file under the separate performance directory. `frontend/tests/performance/location-table.spec.ts:1`; `frontend/playwright.config.ts:5`. |
| Deployment and script tests | 5 deployment shell test scripts, 18 Python test methods in seed-store tests, 17 Python test methods in DNS script tests. `git ls-files deploy/stack/tests scripts/tests` and Python AST; `deploy/stack/tests/lifecycle.sh:1`; `deploy/stack/tests/test_seedstore.py:1`; `scripts/tests/test_spaceship_dns.py:1`. |

**Verified** — CI runs Ruff, formatting/types/Vitest, mocked Chromium, native unittest with CI Bench/MariaDB/Redis and sample snapshot, and native Playwright with web/worker. Sample release builds the pinned Frappe/ERPNext/app image and consumes a CI seed artifact. Staging promotion and production deploy use separate workflows. Compose definitions cover web, queues, scheduler, MariaDB and Redis. Deploy scripts handle bootstrap/migrations and backups/restores. Local `dx` wraps Docker Bench, `heavy` serializes work, and scripts provision test sites, sample snapshots and read/print profiles. `.github/workflows/ci.yml:22,34,57,102,239,247,249,367,387`; `.github/workflows/sample.yml:5,34,76,104,137`; `.github/workflows/promote-staging.yml:5`; `.github/workflows/deploy-production.yml:5`; `deploy/Containerfile:2,11,55`; `deploy/stack/compose.yaml:63,77,134`; `deploy/README.md:260,427,536`; `dev/compose.yaml:35,61,79`; `scripts/dx:31`; app `AGENTS.md:52,66`.

## Dev database snapshot

**Verified** — 2026-12-04 dev sample/fixture data collected with `scripts/dx bench --site <dev-site> mariadb --batch --skip-column-names -e '<SQL below>'`. Volumes represent the dev snapshot. D-005 authorizes separately governed production copies. The R1 brief specifies the dev database for this audit. Evidence: SQL output transcribed below, `docs/project/DECISIONS.md:22` and `docs/investigation/briefs/R1-audit.md:18`.

| Table / metric | Count |
|---|---:|
| Items | 774, including 59 batch-tracked and 19 serial-tracked |
| Warehouses | 70, including 30 groups, 40 leaves and 2 disabled |
| Stock Ledger Entries | 4,182, including 570 canceled, 3,947 Stock Entry and 235 Stock Reconciliation |
| Stock Entries | 1,747 |
| Stock Reconciliations | 84 |
| Batches / Serial No / Serial and Batch Bundle | 86 / 46 / 299 |
| Files | 2,886, including 2,884 private |
| Users | 12, all enabled |
| Bins | 1,847, including 1,661 nonzero, 186 zero and 0 negative |
| Repost Item Valuation | 287, all Queued |
| GL entries | 1,792, including 1,708 active and 84 canceled |
| Company perpetual inventory | 1 company, enabled |
| Ledger valuation | 3,605 nonzero valuation rates, 3,605 nonzero stock-value differences |
| Settings | Negative stock and reservations disabled, 0 Item negative overrides, serial/batch fields enabled, scheduler disabled |

| Native voucher | Draft (`0`) | Submitted (`1`) | Canceled (`2`) |
|---|---:|---:|---:|
| Stock Entry · Material Issue | 3 | 446 | 17 |
| Stock Entry · Material Receipt | 2 | 373 | 83 |
| Stock Entry · Material Transfer | 9 | 754 | 60 |
| Stock Reconciliation · Opening Stock | 0 | 22 | 16 |
| Stock Reconciliation · Stock Reconciliation | 6 | 20 | 20 |

**Verified** — Submitted app movement kinds: Receive 373, Issue 337, Transfer 229, Loan 186, Return 155, Damage 92, Repair 92, Loss 62 and Disposal 47. GL split: 1,636 active and 24 canceled Stock Entry rows, 72 active and 60 canceled Stock Reconciliation rows. File attachments: 2,549 Item, 290 export requests, 44 imports, 1 Stock Entry, 2 unattached. Native logs include 1,949 Stock Entry Version rows and 91 Stock Entry Comment rows including system comment types. Evidence: aggregate queries below.

```sql
SELECT 'Item', COUNT(*) FROM `tabItem`
UNION ALL SELECT 'Warehouse', COUNT(*) FROM `tabWarehouse`
UNION ALL SELECT 'Stock Ledger Entry', COUNT(*) FROM `tabStock Ledger Entry`
UNION ALL SELECT 'Stock Entry', COUNT(*) FROM `tabStock Entry`
UNION ALL SELECT 'Stock Reconciliation', COUNT(*) FROM `tabStock Reconciliation`
UNION ALL SELECT 'Batch', COUNT(*) FROM `tabBatch`
UNION ALL SELECT 'Serial No', COUNT(*) FROM `tabSerial No`
UNION ALL SELECT 'Serial and Batch Bundle', COUNT(*) FROM `tabSerial and Batch Bundle`
UNION ALL SELECT 'File', COUNT(*) FROM `tabFile`
UNION ALL SELECT 'User', COUNT(*) FROM `tabUser`
UNION ALL SELECT 'Bin', COUNT(*) FROM `tabBin`
UNION ALL SELECT 'Repost Item Valuation', COUNT(*) FROM `tabRepost Item Valuation`
UNION ALL SELECT 'GL Entry', COUNT(*) FROM `tabGL Entry`;
SELECT stock_entry_type, docstatus, COUNT(*) FROM `tabStock Entry` GROUP BY stock_entry_type, docstatus;
SELECT purpose, docstatus, COUNT(*) FROM `tabStock Reconciliation` GROUP BY purpose, docstatus;
SELECT ti_movement_kind, docstatus, COUNT(*) FROM `tabStock Entry` GROUP BY ti_movement_kind, docstatus;
SELECT COUNT(*), SUM(is_cancelled=1), SUM(valuation_rate<>0), SUM(stock_value_difference<>0) FROM `tabStock Ledger Entry`;
SELECT voucher_type, COUNT(*) FROM `tabStock Ledger Entry` GROUP BY voucher_type;
SELECT voucher_type, is_cancelled, COUNT(*) FROM `tabGL Entry` GROUP BY voucher_type, is_cancelled;
SELECT is_private, COUNT(*) FROM `tabFile` GROUP BY is_private;
SELECT attached_to_doctype, COUNT(*) FROM `tabFile` GROUP BY attached_to_doctype;
SELECT COUNT(*), SUM(enable_perpetual_inventory=1) FROM `tabCompany`;
SELECT COUNT(*), SUM(enabled=1) FROM `tabUser`;
SELECT COUNT(*), SUM(has_batch_no=1), SUM(has_serial_no=1), SUM(allow_negative_stock=1) FROM `tabItem`;
SELECT SUM(actual_qty<>0), SUM(actual_qty=0), SUM(actual_qty<0) FROM `tabBin`;
SELECT is_group, COUNT(*) FROM `tabWarehouse` GROUP BY is_group;
SELECT COUNT(*) FROM `tabWarehouse` WHERE disabled=1;
SELECT status, COUNT(*) FROM `tabRepost Item Valuation` GROUP BY status;
SELECT field, value FROM `tabSingles`
WHERE (doctype='Stock Settings' AND field IN ('allow_negative_stock','use_serial_batch_fields','enable_stock_reservation'))
   OR (doctype='System Settings' AND field='enable_scheduler');
SELECT ref_doctype, COUNT(*) FROM `tabVersion`
WHERE ref_doctype IN ('Stock Entry','Stock Reconciliation','Item','Warehouse','Batch') GROUP BY ref_doctype;
SELECT reference_doctype, COUNT(*) FROM `tabComment`
WHERE reference_doctype IN ('Stock Entry','Stock Reconciliation','Item','Warehouse','Batch') GROUP BY reference_doctype;
```

## Ledger/batch consistency findings

**Verified** — The overall quantity ledger behaves as a running balance with count anchors. Of 161 active Stock Reconciliation SLEs, all 124 with `actual_qty=0` had neither a lot nor a tracking bundle and belonged to non-batch items. Native `get_sle_for_items` initializes `actual_qty=0` and writes the counted quantity to `qty_after_transaction`. The ledger's ordinary non-tracked reconciliation branch assigns that value as the running balance. Tracked reconciliations instead post the outgoing book bundle and incoming counted bundle as signed legs where present. Across 1,847 dev item/location pairs, summing active `actual_qty` differed from Bin in 117, while the latest active `qty_after_transaction` matched every Bin at six decimal places. Kufang correctly uses the running balance in its historical total and ordinary count baseline. Evidence: `apps/erpnext/erpnext/stock/doctype/stock_reconciliation/stock_reconciliation.py:143,171,961,986`, `apps/erpnext/erpnext/stock/stock_ledger.py:1094,1114,2455`, `temple_inventory/native_balances.py:169,209`, `temple_inventory/counts.py:63`, [R6 dev comparison](I-migration.md#aggregate-audit-recipe) and independent read-only grouping below.

**Verified** — The 117 raw-sum differences comprise 108 count-anchor positions and nine positions with rounding from the same seeded receipt. Replacing each zero-delta anchor by the change from the preceding running balance resolves all 108. For the other nine, rounding the receipt's movement to two decimals matches the resulting balance change. Three of these nine carry real lots. The other six are ordinary fractional stock. Evidence: independent Decimal comparison below, `apps/erpnext/erpnext/stock/stock_ledger.py:1123,1150,1295` and `temple_inventory/native_samples.py:2111,2128`.

| Batch comparison on the same snapshot | Verified result |
|---|---:|
| Active bundle detail with `batch_no IS NOT NULL` plus legacy SLE, compared to Bins restricted to batch-tracked Items, missing side as zero | 18 discrepancies / 144 item/location pairs |
| Of the 18, pairs carrying only empty batch strings on serial-only bundle rows | 15 |
| Of those 15, empty-key quantity equals the actual, unrestricted Bin | 15 |
| Require nonempty lot key and compare against Bins for batch-tracked Items | 3 discrepancies / 129 item/location pairs |
| Of the three remaining, positive allocation and positive Bin with allocated sum greater than Bin | 3 |
| Of the three remaining, one active SLE and no canceled SLE for the item/location | 3 |
| Of the three remaining, SLE actual quantity equals the bundle allocation and rounding that quantity to two decimals exactly equals the stored running balance and Bin | 3 |

**Verified** — The 15 apparent zero-Bin differences are a query artifact. The derived Bin relation includes only batch-tracked items, so an empty lot key on a serial-only row appears to supply lot stock against a missing Bin treated as zero. Each of the 15 positions has real serial stock that matches its unrestricted Bin. Native ERPNext batch availability joins to a Batch master, which excludes empty keys. Kufang's set-based `batch_rows_at` uses `IS NOT NULL`, so its raw rows can include empty strings. The stock report branches on `Item.has_batch_no`, count uses serial membership for serial items, and `batch_balances` and initial-count allocation skip falsey lot keys. Evidence: `apps/erpnext/erpnext/stock/doctype/serial_and_batch_bundle/serial_and_batch_bundle.py:3354,3687`, `temple_inventory/native_balances.py:184,248`, `temple_inventory/report_sources.py:1021`, `temple_inventory/counts.py:105`, `temple_inventory/initial_count.py:375` and aggregate comparison above.

**Verified** — The remaining three differences are quantity precision discrepancies in persisted data. All three are first and sole active SLEs in their locations for the item and come from one submitted, unamended Material Receipt marked as opening. Its stored request key matches the generated volume-opening fixture key with the stored actor, checked without printing either value. The fixture divides fractional quantities between locations and calls the normal Stock Entry creation and confirmation paths. The active inward bundle quantities equal the SLE movement quantities, while their running quantities and Bins are smaller by 0.003–0.004 stock units. The dev float-precision setting and default were blank. ERPNext falls back to two decimals for the stock ledger's float precision, rounds `actual_qty` at the bundle path's running-balance step and rounds the saved running balance. The native Bin projection copies that running value. Evidence: `temple_inventory/native_samples.py:35,545,924,2111,2128,2146`, `temple_inventory/native_api.py:286`, `apps/erpnext/erpnext/stock/stock_ledger.py:643,1150,1263,1295,1984` and snapshot checks above.

**Verified** — The three cases involve active, submitted inward allocations and no reconciliation/cancellation at those pairs. The original 18 therefore combine blank-key query behavior and a native precision gap exposed by the seed. The app consumes lot quantities for batch stock browse, count baselines and source-lot validation, and separately checks item-level availability. Initial-count snapshot validation reports real batch/Bin disagreements as blockers for the guarded stock paths. Evidence: `temple_inventory/report_sources.py:975,1021`, `temple_inventory/counts.py:63,116`, `temple_inventory/native_stock.py:278,285`, `temple_inventory/initial_count.py:149,375,398,652,1035` and aggregate checks above.

**Hypothesis** — Production can exhibit the same precision gap if a posted fractional-lot quantity has finer scale than the running ledger's effective precision. The arithmetic and controllers are shared by ordinary posting. The three observed cases establish dev impact only. A production-copy comparison should establish its effective precision, actual affected quantities and exposure. Evidence: the native precision path and the dev receipt attribution above.

**Recommendation** — Apply a nonempty lot predicate on both source legs in migration checks, compare serial and lot identities separately, and choose one authoritative stock precision for v2 movement quantities, balance projections and allocation sums. Preserve absolute count anchors when replaying legacy history. For a migration mismatch, establish the correct physical lot quantity before importing it. Evidence: the verified comparisons and call chains above.

**Verified** — Reproduction recipe. Use one dev SELECT snapshot and group in memory with Decimal, emitting counts only. Take the union of active submitted SLE item/location keys and Bin keys, order SLEs by posting datetime, creation and name, and compare latest running and summed movement quantities separately. To identify count-anchor gaps, replace the contribution of each zero-movement reconciliation without a lot or bundle by its running amount minus the preceding running amount, with zero for a missing predecessor. For lot totals, join active SLEs to active submitted bundle children on bundle ID, adding legacy SLE `actual_qty` only for unbundled rows. Compare once with `batch_no IS NOT NULL` and once with `NULLIF(batch_no,'') IS NOT NULL` against Bins for items with `has_batch_no=1`. For remaining keys compare bundle sum, SLE actual, running quantity and Bin at stored scale, then check Decimal rounding at two decimals. Join the voucher for purpose/amended status and match its request key to the seed allocator pattern, without displaying identifiers. Additional scalar checks follow.

```sql
SELECT COUNT(*), SUM(actual_qty=0)
FROM `tabStock Ledger Entry`
WHERE voucher_type='Stock Reconciliation' AND is_cancelled=0 AND docstatus=1;

SELECT IF(batch_no IS NULL,'null',IF(batch_no='','empty','set')) AS batch_key,
       IF(serial_no IS NULL,'null',IF(serial_no='','empty','set')) AS serial_key,
       COUNT(*)
FROM `tabSerial and Batch Entry`
WHERE docstatus=1 AND is_cancelled=0 GROUP BY 1, 2;

SELECT field, value FROM `tabSingles`
WHERE doctype='System Settings' AND field='float_precision';
SELECT defkey, defvalue FROM `tabDefaultValue` WHERE defkey='float_precision';
```

## Most valuable functionality lost by removing ERPNext

| Rank | Recommendation and reimplementation risk |
|---|---|
| 1 | **Recommendation** — Specify atomic stock posting, reversible transfers, current and historical balances, and negative checks before UI parity. Very high effort/risk across repeated rows, same-time posting, cancellations and parallel withdrawals. `apps/erpnext/erpnext/stock/stock_ledger.py:109,175,2408,2552`; `temple_inventory/native_stock.py:251`. |
| 2 | **Recommendation** — Model count and opening anchors explicitly. High effort/risk for counted-to-zero, changed baseline, corrected tracked count, amendment and earlier movements that cross a count. `temple_inventory/counts.py:241,384,487`; `apps/erpnext/erpnext/stock/doctype/stock_reconciliation/stock_reconciliation.py:827`. |
| 3 | **Recommendation** — Preserve lot and unit identity across transfer, settlement and reversal. High effort/risk for partial returns, duplicate serials and exact lot allocation. `temple_inventory/native_stock.py:189,496`; `apps/erpnext/erpnext/stock/doctype/stock_ledger_entry/stock_ledger_entry.py:265`; `apps/erpnext/erpnext/stock/doctype/serial_and_batch_bundle/serial_and_batch_bundle.py:271,781`. |
| 4 | **Recommendation** — Keep controlled voucher lifecycle and audit provenance. High risk if amendments, opening replacement or historical semantics are flattened. Frappe supplies much of this value through Document, Version and Desk. `temple_inventory/native_api.py:640,749,801`; `apps/frappe/frappe/model/document.py:1090,1350,1591`. |
| 5 | **Recommendation** — Scope valuation, accounting and replay explicitly. Full equivalence is very high effort for valuation methods, transfer cost dependencies and accounting history. `apps/erpnext/erpnext/controllers/stock_controller.py:333,1964`; `apps/erpnext/erpnext/stock/stock_ledger.py:1197,1263`; dev SQL above. |
| 6 | **Recommendation** — Specify catalog and topology constraints, especially UOM precision, historical conversion factors and immutable location identity. Medium build effort with high correctness risk. `temple_inventory/native_stock.py:45,76`; `temple_inventory/warehouses.py:97,152`; `apps/erpnext/erpnext/stock/doctype/item/item.py:473`; `apps/erpnext/erpnext/stock/doctype/warehouse/warehouse.py:54,72`. |

## ERPNext-imposed complexity

| Rank | Recommendation and existing cost |
|---|---|
| 1 | **Recommendation** — Evaluate a single allocation representation. Existing paths interpret legacy fields, source/target bundles, canceled detached links, and two reconciliation bundles. A Stock Entry mixin permits receiving an expired donation. `temple_inventory/native_balances.py:17,116,184`; `temple_inventory/native_api.py:839,863`; `temple_inventory/stock_entry.py:7`. |
| 2 | **Recommendation** — Tie valuation and opening replay to owner policy. Zero-rate allowance, difference accounts, stock/GL repost and guarded table cleanup follow native storage and finance requirements. `temple_inventory/native_api.py:314`; `temple_inventory/opening.py:12,24`; `temple_inventory/initial_count.py:590,844`; `temple_inventory/initial_count_cleanup.py:601`. |
| 3 | **Recommendation** — Use stable location identities and mutable labels. App currently translates company-qualified native names and hidden direct leaves, cascades relabels and rewrites live JSON references. `temple_inventory/warehouse_names.py:14,43`; `temple_inventory/warehouses.py:97,295`; `temple_inventory/warehouse_rename.py:81,228,283`. |
| 4 | **Recommendation** — Centralize write policy and serialization for retained entry points. Dual-editor adapters preserve unknown native row fields, resolve permission semantics for preloaded data and reconstruct canceled/copy representations. `temple_inventory/native_api.py:82,146,292,380,801`; `temple_inventory/counts.py:516`; `temple_inventory/report_sources.py:33,100,1157`. |
| 5 | **Recommendation** — Preserve reporting semantics while reevaluating native-source cache coherence machinery. Current projections depend on native document hooks, Redis generations, durable revisions, permission signatures and repost invalidation. `temple_inventory/read_cache.py:168,180,233,251,413,504,655,731`; `temple_inventory/projections.py:711`. |

## Verification limits and owner choices

- **Verified** — No test runner, browser, benchmark or background job was executed. An exploratory repost query referenced an absent `message` column, and a comparison join exceeded the dev session’s row limit. The status aggregation and a bounded one-statement SELECT snapshot completed the checks. The snapshot used an explicit limit above the measured row count to avoid silent truncation from the default SELECT limit. Static inventory omits dynamic frontend test expansion, runtime replay/concurrency results and operational use or frequency of accounting, Desk, push, and label printing. Evidence: suite inventory and SQL above. Production volumes were outside the R1 dev query brief.
- **Recommendation** — Choose whether v2 tracks only physical quantity with values archived, maintains operational valuation, or integrates a general ledger. Evidence: valuation traces and dev SQL above.
- **Recommendation** — Choose whether v2 permits backdating across later counts, restricts backdating to an open period, or corrects posted mistakes at current time. `apps/erpnext/erpnext/stock/stock_ledger.py:2408,2552`; `temple_inventory/native_api.py:658,816`.
- **Recommendation** — Choose a Desk-equivalent editor, a dedicated admin surface, or a read-only ERPNext archive. Identify which versions/comments/attachments must be searchable in v2. app `AGENTS.md:33`; `apps/frappe/frappe/desk/form/load.py:23,93,242,263`; dev SQL above.
- **Recommendation** — Choose whether the current initial-count fold and room-replacement API is a commissioning/migration operation or a continuing admin feature, and whether the external consumer migrates in the same release. `temple_inventory/initial_count.py:918,1004`; `kufang-uploads/docs/workflow.md:100,125`.
- **Recommendation** — Choose scanning existing barcodes or scanning plus printing new physical labels. `temple_inventory/catalog.py:1249`; `temple_inventory/printing.py:510`.
