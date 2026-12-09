# M7 Phase 4 integration and verification

## Phase 3 capture and D-086

**Verified.** Phase 3 was captured on the merged `56dd7db` application tree before the separate polish edits. The external `m7-shots/phase3/index.md` lists 52 captures at 1440×900 and 390×844 and 14 byte-identical original references. It includes the dashboard, details, editor pickers or inline result lists, admin lists and both create controls with their menus open and closed. The capture used synthetic Chinese inventory in a disposable production-test stack. Axe found source-search hover contrast and create-menu focus issues in this pre-polish capture. [D-086](../DECISIONS.md#L844) · [Phase 3 implementation and comparison ranges](M7-Phase-3.md)

**Verified.** D-086 accepts the R09 selection dialog's narrowing prompt when the operator chooses more than 100 damage arrivals. The 200-option eligibility limit and 100-arrival native starter limit both apply. [Selection dialog](../../../kufang/resources/js/components/browse/StageSelection.vue) · [Native starter](../../../kufang/app/Http/MovementQueries.php)

## Integrated changes

**Verified in the diff.** Movement effects display exact signed per-unit quantities with direction marks. Browse cells align vertically with their covers. The export browser list displays the recorded request instant and readable named scope after the job authorization guard. Queued and failed rows use the retained view and format. The JSON API and tray use the native DTO. The create menus use non-modal dropdown behavior, and source search uses the high-contrast jade hover token. [Browse quantity registry](../../../kufang/resources/js/components/browse/lensRegistry.ts) · [Shared table](../../../kufang/resources/js/components/browse/BrowseTable.vue) · [Authorized export list](../../../kufang/app/Domain/Exports/ExportJobs.php) · [Source search](../../../kufang/resources/js/components/MovementSource.vue)

**Verified in the diff.** The four exact old browser list URLs use the D-081 allowlist. Their canonical operator lenses reauthorize the accepted inputs. Native detail, edit and print routes continue to serve their existing workflows. The four superseded page components are removed. The old browser tests now check the operator search, load-more, keyset ordering and eligible-selection paths. The request-level checks keep the native Inertia asset-version mismatch and private-response coverage. [Redirect mappings](../../../kufang/app/Http/LegacyBrowseRedirect.php) · [Web routing](../../../kufang/routes/web.php) · [Redirect regression](../../../kufang/tests/Feature/M7/LegacyBrowseRedirectTest.php)

## Worker verification

**Verified.** The focused cutover and export regression at `32cd2ae` passed 22 PostgreSQL tests and 1,091 assertions. The recheck at `6e04dcf` passed 36 PostgreSQL tests and 2,345 assertions. It covered old URL query allowlists, invalid UTF-8 and NUL search terms, and native document, scope, history and serial reads. Pint, Larastan, Vue type checking and ESLint passed on the recheck. [Cutover tests](../../../kufang/tests/Feature/M7/LegacyBrowseRedirectTest.php) · [Export tests](../../../kufang/tests/Feature/M7/OperatorExportsTest.php)

**Verified on 1440×900 at `32cd2ae`.** Browser Back forced a fresh authorization check after both grant and session revocation. The browser run also found low-contrast approval badges and stale selectors in tests for the superseded pages. Subsequent commits use the existing jade semantic colors for Nuxt UI statuses, keep key controls reachable and update the tests to exercise the canonical routes. Browse search accepts `/` outside text entry and open overlays. Escape clears selected rows and restores focus to the selection trigger. [Back and private response tests](../../../kufang/tests/browser/operator.spec.ts) · [Keyboard and axe tests](../../../kufang/tests/browser/m6-accessibility.spec.ts) · [Palette](../../../kufang/resources/css/m7-foundation.css)

## Existing test adjustments

**Verified.** The diff against `fcd0af8` removes no test files or test cases. Existing assertions that referenced superseded pages or controls moved to the normal M7 entry points. The fixture wrappers route each browser worker to its assigned isolated app and database. [Worker fixtures](../../../kufang/tests/browser/worker-fixture.ts) · [Gate verification](M7-G.md)

| Existing coverage | Reason for the change |
| --- | --- |
| Operator login, stock filters, pagination and privacy | Stock search and pagination now use the canonical operator lens. The test exercises the visible search and load-more and preserves the private Inertia headers, asset-version mismatch and ordered keyset checks. Sign-out is in the account menu. [Operator cases](../../../kufang/tests/browser/operator.spec.ts) |
| Keyboard and touch navigation, login, review, and axe | Login opens the dashboard. The five destinations and the stock disclosure replace the old links. Review and repair use canonical selection. The checks follow the new controls and preserve touch, focus, axe, and access assertions. [Navigation cases](../../../kufang/tests/browser/m3-navigation.spec.ts) · [Keyboard and axe cases](../../../kufang/tests/browser/m6-accessibility.spec.ts) |
| Native movement, loan, count and printable workflows | Damage repair/disposal starts from exact eligible selections. Loan filtering uses the operator facet and the event list links to its native voucher. The checks still complete native write and print workflows. [Movement cases](../../../kufang/tests/browser/m3-movement.spec.ts) · [Loan and count cases](../../../kufang/tests/browser/m3-loans-counts.spec.ts) · [Draft and record cases](../../../kufang/tests/browser/m3-s3.spec.ts) |
| Administration and item scans | Reusable controls and portaled pickers replace the earlier markup. The tests locate the same item and activate its row before choosing a scan destination. [Admin cases](../../../kufang/tests/browser/admin.spec.ts) |
| Reports, media and notifications | The dashboard, saved-view empty state, authorized cover list and inbox popover use the operator layout. The tests follow those interfaces and retain their original endpoint and scope assertions. [Report cases](../../../kufang/tests/browser/m4-reports.spec.ts) · [Media cases](../../../kufang/tests/browser/m4-media.spec.ts) · [Notification cases](../../../kufang/tests/browser/m4-notifications.spec.ts) |
| Export publication after revocation | The test worker claims the exact queued export and waits for the renderer's existing barrier under parallel load. Revocation, denied publication and output checks stay in the test. [Export case](../../../kufang/tests/Feature/M4Blackbox/ExportsTest.php) |

## Visual matrix and accessibility

**Verified at `3e30896`.** The external `m7-shots/phase4/index.md` contains 97 viewport captures, including all four density settings in table, list and card on both viewports. The matrix recorded zero page-level overflows, JavaScript errors or unexpected request origins. All photographed picker and create-menu states passed the serious/critical axe checks. Four desktop stock-list states had inline links distinguishable only by color. The keyboard check also showed that Nuxt UI places the search marker on the input itself. Commit `81d9025` underlines the inline links and targets the real input for slash-to-search. The recapture and exact-head browser worker recheck are queued after the benchmark. [List links](../../../kufang/resources/js/components/browse/BrowseItems.vue) · [Search shortcut](../../../kufang/resources/js/components/browse/StockBrowse.vue)

## Pending gates

**Verified recovery.** The first Phase 4 performance run at `d6e9b91` stopped before browser sampling. Phase 2 had added exact `availableIn` and `availableOut` totals, and the synthetic fixture oracle still expected the earlier fields. Commit `e7ae6cc` calculates both expected totals independently from the native receipt, checkout and damage inputs. The three-repeat run will retain exact equality for rows and totals. [Fixture oracle](../../../scripts/m7/thumbnail-bench) · [Performance protocol](../contracts/M7.md#thumbnail-performance-gate)

**Verified at `81d9025`.** The next run passed exact fixture preflight, including 1,300 checksummed thumbnails and all 18 SQL comparisons at a delta of three statements. All 35 phone movement samples exceeded the 0.05 CLS ceiling, peaking at 0.06924. The run stopped during repeat one and recorded 492 samples. The native same-digest, pending, failed and revoked media byte controls passed and cleanup removed the stack. A targeted Chromium layout-shift trace is underway. [Browser metric and hard-ceiling checks](../../../scripts/m7/thumbnail-browser.mjs)

**Pending.** The final axe and keyboard recheck, browser cutover rerun and three-repeat performance protocol are outstanding. D-086 requires cumulative author-independent review on ws1 or ws2 and resolution of its findings before the fresh-clone milestone gate. [Review ruling](../DECISIONS.md#L853)

## M7UX3 restart

**Verified.** Integration merged the root visual review from main at `634a0ab` into `69dedaf`. At recovery the integration checkout was clean and pushed at `fadec17`. The three ws3 workers for editors, dashboard and admin/detail all stopped on the account limit. Their isolated worktrees were clean at `69dedaf`, with no implementation commits to recover. The diagnostic browser run finished 19 passed, seven failed and two skipped, with all four static checks passing. Its orphaned disposable resources were removed. The five visual findings remain open. [M7UX3 findings](../REVIEW_FINDINGS.md#L569)

**Pending.** The personal account is the only available author account. One editor worker is active. Orchestration owns the dashboard and integration. Final captures, axe and performance measurements will use the rebuilt application. The author-independent review prerequisite in D-086 continues to apply.
