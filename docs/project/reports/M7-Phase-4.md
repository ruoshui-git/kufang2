# M7 Phase 4 integration and verification

## Phase 3 capture and D-086

**Verified.** Phase 3 was captured on the merged `56dd7db` application tree before the separate polish edits. The external `m7-shots/phase3/index.md` lists 52 captures at 1440×900 and 390×844 and 14 byte-identical original references. It includes the dashboard, details, editor pickers or inline result lists, admin lists and both create controls with their menus open and closed. The capture used synthetic Chinese inventory in a disposable production-test stack. Axe found source-search hover contrast and create-menu focus issues in this pre-polish capture. [D-086](../DECISIONS.md#L844) · [Phase 3 implementation and comparison ranges](M7-Phase-3.md)

**Verified.** D-086 accepts the R09 selection dialog's narrowing prompt when the operator chooses more than 100 damage arrivals. The 200-option eligibility limit and 100-arrival native starter limit both apply. [Selection dialog](../../../kufang/resources/js/components/browse/StageSelection.vue) · [Native starter](../../../kufang/app/Http/MovementQueries.php)

## Integrated changes

**Verified in the diff.** Movement effects display exact signed per-unit quantities with direction marks. Browse cells align vertically with their covers. The export browser list displays the recorded request instant and readable named scope after the job authorization guard. Queued and failed rows use the retained view and format. The JSON API and tray use the native DTO. The create menus use non-modal dropdown behavior, and source search uses the high-contrast jade hover token. [Browse quantity registry](../../../kufang/resources/js/components/browse/lensRegistry.ts) · [Shared table](../../../kufang/resources/js/components/browse/BrowseTable.vue) · [Authorized export list](../../../kufang/app/Domain/Exports/ExportJobs.php) · [Source search](../../../kufang/resources/js/components/MovementSource.vue)

**Verified in the diff.** The four exact old browser list URLs use the D-081 allowlist. Their canonical operator lenses reauthorize the accepted inputs. Native detail, edit and print routes continue to serve their existing workflows. The four superseded page components are removed. The old browser tests now check the operator search, load-more, keyset ordering and eligible-selection paths. The request-level checks keep the native Inertia asset-version mismatch and private-response coverage. [Redirect mappings](../../../kufang/app/Http/LegacyBrowseRedirect.php) · [Web routing](../../../kufang/routes/web.php) · [Redirect regression](../../../kufang/tests/Feature/M7/LegacyBrowseRedirectTest.php)

## Pending gates

**Pending.** The three-repeat performance protocol is underway at `d6e9b91`. The browser cutover, accessibility and export regression runs are queued at `32cd2ae`. Independent author review on ws1 or ws2 and resolution of its findings precede the fresh-clone milestone gate under D-086. [Performance protocol](../contracts/M7.md#thumbnail-performance-gate) · [Review ruling](../DECISIONS.md#L853)
