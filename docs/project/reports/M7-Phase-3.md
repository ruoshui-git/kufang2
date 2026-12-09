# M7 Phase 3 details, editors and dashboard

## Cumulative review ranges

| Phase | Implementation diff |
| --- | --- |
| 1 · Foundations | `ca98a09..bc318ca` |
| 2 · Operator lists and visual fixes | `bc318ca..d29ec63` |
| 3 · Details, editors and dashboard | `08c7dea..714f403` |

**Verified.** The Phase 2 screenshot recapture is indexed in the external `m7-shots/phase2b` bundle. Its report commit is the Phase 3 base. D-085 assigns one cumulative author-independent review before the Phase 4 milestone gate. [Phase 2 report](M7-Phase-2.md#M7UX2-recheck) · [D-085](../DECISIONS.md#L833)

## Implementation

| Area | Verified in the integrated diff |
| --- | --- |
| 3A · R03, R07 and R11 | Item details use scoped inventory totals, conversions and the native media reader. Visible lot, tracked unit, place, room and loan details link to the corresponding records. Room opening and operation event evidence resolve the exact committed plan, collection and observation revisions. The event and pinned references must still be readable. [Resource reads](../../../kufang/app/Http/OperatorResourceEndpoints.php) · [Lineage](../../../kufang/app/Domain/Intake/OperatorIntakeEvidence.php) · [Item page](../../../kufang/resources/js/pages/OperatorItem.vue) · [Loan history](../../../kufang/resources/js/components/LoanHistory.vue) |
| 3B · R09 and R13 | The operation picker uses the native scope, exact source keys, live quantities and entry units. Inertia hands staged keys to the next editor in memory. The editor rereads them and requires an explicit action to add rows. Receipt, movement, checkout, settlement and count editors use the native command flows. Exact repair and disposal retain the arrival route. Movement and loan lenses expose scoped create split buttons and a phone FAB under M7UX-18. [Picker](../../../kufang/app/Domain/Operator/OperatorPicker.php) · [Handoff](../../../kufang/resources/js/stageHandoff.ts) · [Picker interface](../../../kufang/resources/js/components/editors/OperatorPickerMenu.vue) · [Create actions](../../../kufang/resources/js/components/browse/StockBrowse.vue) |
| 3C · R16 and admin | The marked dashboard adds current authorized movement counts, recent movements, expiry, outstanding loans, ranked distribution and empty places. It keeps the native dashboard envelope and pins the added browse drill-downs. Catalog, account, people and activity lists use `UTable`, `UBadge` and `UEmpty`. The place tree retains its existing per-node edit, create-child and room-opening controls inside the shared card. [Dashboard read](../../../kufang/app/Domain/Reports/OperatorDashboard.php) · [Panels](../../../kufang/resources/js/components/reports/OperatorDashboardPanels.vue) · [Admin catalog](../../../kufang/resources/js/pages/AdminCatalog.vue) · [Unit usage](../../../kufang/resources/js/components/OperatorUnitList.vue) |

**Verified.** The Phase 3B worker pushed `t3/m7-phase3-editors` at `71bdf59`. Following its account limit, orchestration inspected and recovered the remaining editor work in `f1f81ea` and `5f779a0`, with route registration in `0bd9bdd` and `11b258b`.

## Verification on WSL2

- **Verified.** At `db5a673`, `scripts/m-gate.sh worker pest tests/Feature/M7 tests/Feature/M3Blackbox/TransactionIntakeTest.php` passed 55 tests and 2,568 assertions. Pint, Larastan, Vue type checking and ESLint passed at that checkpoint.
- **Verified.** At `b00f9e1`, `scripts/m-gate.sh worker pest tests/Feature/M7 tests/Feature/M3Blackbox/TransactionIntakeTest.php tests/Feature/M4Blackbox/ReportsTest.php` passed 60 tests and 2,854 assertions on PostgreSQL. The dashboard test checks scoped movement counts and stock distribution against the actual drill-down requests. The style and type corrections landed in `33397e0` and `959a89e`. [Dashboard regression](../../../kufang/tests/Feature/M7/OperatorDashboardTest.php)
- **Verified.** The initial browser run found obsolete locators around the newly portaled item choices and a missing label on the settlement voucher link. The admin scan cases now focus the quantity field to activate their existing row before using the scanner. The original downstream destination, quantity and draft persistence assertions are preserved. [Editor browser cases](../../../kufang/tests/browser/m7-editors.spec.ts) · [Admin cases](../../../kufang/tests/browser/admin.spec.ts)
- **Pending.** The worker browser gates exercise the editor, dashboard, admin and detail UI at both viewports. The separate Phase 4 screenshot, axe and performance matrix and fresh-clone milestone gate remain pending.

## Contract question

**CONTRACT ISSUE · R09 arrival limit.** The eligibility response can return up to 200 options and the frozen exact-arrival native starter accepts up to 100. The picker asks for a narrower selection above 100 before opening the exact native editor. It preserves the existing eligibility response and native write validation. [Selection dialog](../../../kufang/resources/js/components/browse/StageSelection.vue) · [Native starter](../../../kufang/app/Http/MovementQueries.php)
