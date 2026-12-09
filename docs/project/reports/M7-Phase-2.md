# M7 Phase 2 operator pages

## Integrated scope

| Slice | Verified implementation |
| --- | --- |
| 2A · Posted browse | Marked movements and loans apply child filters after whole-record authorization, publish typed endpoints and exact facets, and keep item covers on a set-based read. Posted counts show signed effects and native observation links. Activities expose an authorized detail page and cutoff-pinned drill-downs. The shared registry drives table, list and card layouts for all nine marked lenses. [Posted relations](../../../kufang/app/Domain/Reports/ReportDocuments.php) · [Loan history](../../../kufang/app/Domain/Reports/OperatorLoanHistory.php) · [Activity detail](../../../kufang/resources/js/pages/OperatorActivity.vue) · [Lens registry](../../../kufang/resources/js/components/browse/lensRegistry.ts) |
| 2B · Drafts, approvals, inbox and saved views | The operator surfaces use native ownership and current read scope. Draft summaries omit command input. Local recovery entries stay local. Inbox facets count authorized notices and the bell uses the overall authorized unread count. Saved-view runs retain stored operator criteria and resolve relative dates. [Workflow reads](../../../kufang/app/Http/WorkflowEndpoints.php) · [Drafts](../../../kufang/resources/js/pages/DraftList.vue) · [Inbox](../../../kufang/resources/js/pages/Inbox.vue) · [Saved views](../../../kufang/resources/js/pages/SavedViews.vue) |
| 2B · R09 | Selection preflights the exact current relation and native action grants, with bounded batches and a sticky action bar. Repair and disposal can enter the existing exact-arrival starter. Other actions emit a typed handoff for Phase 3B and require native picker reauthorization. [Eligibility](../../../kufang/app/Domain/Reports/EligibleSelection.php) · [Selection UI](../../../kufang/resources/js/components/browse/StageSelection.vue) · [Handoff](../../ui/M7-slices.md#ownership-and-sequencing) |
| 2C · R14 | The marked export normalizes one root and pins the cutoff, period and frozen report scope. The worker uses the same relation, with scalar endpoints, readable prefix totals and the native publication fence. The job tray uses the owned export and print job DTOs. [Export projection](../../../kufang/app/Domain/Exports/ExportQuery.php) · [Worker](../../../kufang/app/Domain/Exports/ExportWork.php) · [Grouped spill](../../../kufang/app/Domain/Reports/ReportSpill.php) · [Tray](../../../kufang/resources/js/components/JobTray.vue) |
| D-084 | The stock aggregate counts distinct authorized positive physical locations and lots. A single place shows its readable code path. Other counts link to the item in the location lens. The account control renders the authenticated account login, the identity label available in the account schema. [D-084](../DECISIONS.md#L816) · [Stock tests](../../../kufang/tests/Feature/M7/OperatorStockTest.php) · [Account control](../../../kufang/resources/js/OperatorShell.vue) |

## Branch checkpoints

- **Verified.** Posted backend `a337b46`, browse state `4549015` (integrated at `6bd318b`), workflow recovery `d825b92` and R09 preflight/handoff `b323ad3` are in `integration/m7`.
- **Verified.** The first broad PostgreSQL run found an operator export stuck in queued state. The worker lacked read access to the taxonomy relation used by marked exports. The additive migration grants access to the category and identifier columns the operator projection reads. The export regression queues a barcode and category filter and claims that export's exact outbox row. [Migration](../../../kufang/database/migrations/0001_01_01_000017_m7_operator_export_reads.php) · [Export tests](../../../kufang/tests/Feature/M7/OperatorExportsTest.php)

## Verification on WSL2

| Gate | Verified result |
| --- | --- |
| `scripts/m-gate.sh worker pest tests/Feature/M7 tests/Feature/M4Blackbox tests/Feature/M4Notifications` | 88 passed at the migration recheck. The sole failed test reached a ready file and compared the order of quantity keys in two JSON objects. The corrected regression preserves exact decimal strings, verifies file bytes and checks that revoking taxonomy access hides the file. [Operator export regression](../../../kufang/tests/Feature/M7/OperatorExportsTest.php) |
| `scripts/m-gate.sh worker pest tests/Feature/M7/OperatorExportsTest.php tests/Feature/M4Blackbox/ExportAuthorizationTest.php tests/Feature/M4Blackbox/ExportsTest.php` | 17 passed and 808 assertions at `8c2e025`, covering operator exports and native M4 export parity and authorization. Pint, Larastan, Vue type checking and ESLint passed. |
| `scripts/m-gate.sh worker browser tests/browser/m3-navigation.spec.ts tests/browser/m7-stock-browse.spec.ts tests/browser/m7-workflow.spec.ts tests/browser/m7-saved-views.spec.ts tests/browser/m4-notifications.spec.ts tests/browser/m4-exports.spec.ts` | 26 passed at `1e0e205` with two existing D-012 phone-export skips. This covered navigation, grouped stock, drafts, saved views, inbox and native export. Pint, Larastan, Vue type checking and ESLint passed. |
| Chromium production-test capture | 38 captures at 1440×900 and 390×844, with 12 byte-identical original references in the external `m7-shots/phase2` bundle. The fixture used Chinese synthetic data and real cover derivatives. The lens, workflow and selection preflight checks passed at both sizes. Axe checks found zero serious or critical violations on the settled pages and selection dialog. The capture stack and worker-gate resources were removed. |
| Publication scan | The pinned Gitleaks scan of the application tree reported zero leaks. |

## Remaining milestone work

- **Pending.** Phase 3B consumes the in-memory handoffs in native editors. Phase 4A owns the browser redirect cutover and Phase 4B owns the full thumbnail protocol and fresh-clone milestone gate. [Slice plan](../../ui/M7-slices.md)
- **Pending.** Root's visual review and an author-independent Phase 2 review precede Phase 3. The Phase 2 changes span the worker accounts used before the credit interruptions. [Review rule](../briefs/M7-orchestrator.md)
