# M7 Phase 1 foundations

**Verified.** The integrated phase is on `integration/m7`. D-082 from main `0825a3f` and the four amended specifications were integrated at `71fa708`. [D-082](../DECISIONS.md#d-082-m7-spec-review-dispositions--root-decision-under-d-046-2026-12-08) · [Slice plan](../../ui/M7-slices.md)

| Slice | Integrated work and evidence |
| --- | --- |
| 1A | Five-destination shell, route manifest, jade tokens, density and text size. The R12 native display override is atomic with text size, and legacy writes preserve it. [Shell](../../../kufang/resources/js/OperatorShell.vue) · [Preference tests](../../../kufang/tests/Feature/M7/DisplayPreferencesTest.php) |
| 1B `90f00c7` | The stock registry drives table/list/card, filters, persistent display choices, search and scan, and historical cutoffs. The grouped `UTable` adapter uses native slots and proves two sticky prefixes, pinning, pointer and touch resizing, roving focus, exact totals and fresh-cursor restart. [Registry](../../../kufang/resources/js/components/browse/stockRegistry.ts) · [Proof](../../../kufang/tests/browser/m7-stock-browse.spec.ts) |
| 1C `6af87ce` | Marked stock-family reads add authorized grain, cutoff, tree, search and filters, taxonomy and prefixes. The active item cover batch also serves the initial movement and loan line reads. [Report entry](../../../kufang/app/Http/M4/ReportEndpoints.php) · [Cover batch](../../../kufang/app/Domain/Media/ItemCoverBatch.php) |
| Integration | Real marked stock responses select the operator page after authorization. Browser Back requests a new authorized document and pages using its fresh cursors before restoring focus for a still-present row. During transport refresh the previous authorized snapshot stays visible with its actions suspended. The other marked smoke lenses use a temporary table at desktop width and a list at phone width. [Page selection](../../../kufang/app/Http/Controllers/PageController.php) · [Navigation guard](../../../kufang/resources/js/privacy.ts) · [Interim projection](../../../kufang/resources/js/components/browse/BrowseProjection.vue) |

## Verification on WSL2

| Evidence | Revision | Result |
| --- | --- | --- |
| `scripts/m-gate.sh worker pest tests/Feature/M7 tests/Feature/M4Blackbox tests/Feature/M4Reports` | `152d275` | 52 passed, 2,618 assertions. Pint, Larastan, Vue type check and ESLint passed. |
| `scripts/m-gate.sh worker browser tests/browser/m7-stock-browse.spec.ts tests/browser/m3-navigation.spec.ts` | `477af16` | 10 passed across 1440×900 and 390×844. Zero serious or critical axe findings in the grouped browse and navigation checks. Static checks passed. |
| The same focused Pest and browser invocations after the document batching change | `38a5568` | 53 Pest tests, 2,900 assertions, and 12 Playwright cases passed at the two sizes. This run adds native-versus-operator parity for documents, current trace authority, historical cutoffs and settled loans, plus per-form-factor stock layouts. Larastan, Vue type check and ESLint passed. Pint flagged report formatting and the focused recheck passed at `ee7d55a`. |
| Existing media, inbox, logout and Back revocation paths with worker browser `--grep 'browser back\|logout revokes a draft\|loses the notice'` | `477af16`, gallery recheck at `3e80b77` | Nine cases passed in the first run. The desktop gallery test used a locator that included the new breadcrumbs. Naming the gallery scoped the locator to the intended list. Gallery recheck passed at both widths, including byte denial after revocation. Static checks passed. |
| `scripts/m7/thumbnail-bench --profile production-test --seed 7 --repeats 1 --fixture-only` with assigned stack, ports, CPU set and output directory | `f990265` | Verified 560 items, 660 positive holdings, 48 rooms, eight categories, 60 outstanding checkouts and 1,300 distinct originals and thumbnails. Fixture SHA-256 `187935ea7c9e38de3719af66b0850365090389746e6d53969b8391a6a2a9f340`. |

**Verified.** All 18 fixture SQL comparisons at page sizes 1, 10 and 50 add exactly three cover statements. Absolute totals without and with covers were 2 and 5 for each of stock, locations, expiry and damage, 2,744 and 2,747 for movement lines, and 662 and 665 for loan lines. The same-digest hidden association and revoked bytes returned 404. Pending returned 409 and failed returned 404. The backend tests cover a ready derivative with missing bytes, which returns 409 `FILE_REQUIRED` on the native byte route. [Cover tests](../../../kufang/tests/Feature/M7/OperatorCoversTest.php) · [Benchmark protocol](../../../scripts/m7/README.md)

## One-repeat performance smoke

**Verified.** Baseline revision `bc49e43` ran eight scenarios at each viewport in a fresh production-test checkout, with five warmups and 30 measured samples per scenario. All 560 samples satisfied the data, row-order, HTTP, resource and layout assertions. All active item cover controls passed. The data, view and thumbnail timing gates missed their limits for movement lines. Loan lines missed the 250 ms median data limit. The other scenarios met the timing budgets. The exact fixture checksum changed from the earlier fixture-only run because the manifest gained the stock-search expectations. All 1,300 original and derivative checksums matched across both runs. [Performance contract](../contracts/M7.md#thumbnail-performance-gate) · [Browser samples harness](../../../scripts/m7/thumbnail-browser.mjs)

| Viewport | Scenario | Data p50 / p95, ms | View p50 / p95, ms | Thumbnail p50 / p95, ms |
| --- | --- | ---: | ---: | ---: |
| 1440×900 | Movements | 1,291.8 / 1,326.6 | 1,513.9 / 1,547.2 | 1,696.7 / 1,746.7 |
| 390×844 | Movements | 1,292.0 / 1,348.4 | 1,479.6 / 1,529.9 | 1,613.8 / 1,662.9 |
| 1440×900 | Loans | 369.3 / 420.1 | 589.7 / 647.3 | 764.2 / 813.9 |
| 390×844 | Loans | 368.1 / 420.8 | 548.4 / 598.9 | 681.2 / 762.6 |

**Verified.** The baseline outliers came from per-event visibility and child reads in the native relation. The marked movements and loans readers now batch current scope, allocations and quantity effects and continue to use the native visibility walk for retained opening or count evidence. The unmarked reader and export path continue through the per-event stream. The same scope, cutoff, rows and totals passed the targeted parity tests. [Batch scope](../../../kufang/app/Domain/Reports/ReportAccess.php) · [Batched read](../../../kufang/app/Domain/Reports/ReportDocuments.php) · [Parity coverage](../../../kufang/tests/Feature/M7/OperatorCoversTest.php)

**Verified.** The rerun at `6c0447d` passed all 560 samples across both viewports, with zero sample errors or budget outliers. It used the same fixture hash and the same one-repeat protocol as the baseline. The highest measured body sizes were 32,149 bytes of JSON and 53,118 bytes of thumbnail traffic. Maximum CLS was 0.0442. The fixture count and controls passed, with exactly three added cover statements in all 18 SQL comparisons. Movement SQL with covers fell from 2,747 to 66, and loan SQL fell from 665 to 25, at every tested page size. No application or database memory limit events occurred. The benchmark removed its containers, volumes, network and images.

| Viewport | Scenario | Data p50 / p95, ms | View p50 / p95, ms | Thumbnail p50 / p95, ms |
| --- | --- | ---: | ---: | ---: |
| 1440×900 | Movements | 127.5 / 151.2 | 350.9 / 382.8 | 559.7 / 591.6 |
| 390×844 | Movements | 126.3 / 133.4 | 313.6 / 329.7 | 462.4 / 530.0 |
| 1440×900 | Loans | 62.1 / 66.8 | 282.5 / 302.1 | 463.2 / 496.5 |
| 390×844 | Loans | 60.9 / 80.0 | 235.3 / 248.5 | 378.8 / 398.4 |

```bash
results=$(mktemp -d /tmp/kufang2-m7-phase1-batched.XXXXXXXX)
scripts/m7/thumbnail-bench --profile production-test --stack kufang2-m7-phase1-batched \
  --http-port 8340 --cpuset 0,1 --seed 7 --warmups 5 --samples 30 --repeats 1 --output "$results"
```

**Verified.** D-083 deferred independent Phase 1 review and permitted Phase 2 backend work. Root accepted the M7UX1 visual recheck and authorized Phase 2 UI adoption in D-084. [D-083](../DECISIONS.md#L806) · [D-084](../DECISIONS.md#L816) · [M7UX1 findings](../REVIEW_FINDINGS.md#L530)

## M7UX1 visual recheck

**Verified.** The capture at `bc7a8d6` used disposable production-test with the development badge, 560 synthetic items, 660 positive holdings, four Chinese unit labels and 96 native item covers. The first-page row IDs, query counts and per-unit totals matched all seven HTTP scenarios checked from the localized benchmark fixture. Chromium verified local SVG navigation icons under CSP with third-party requests blocked. The balanced and extra-compact table cover columns measured 52 and 32 CSS px respectively. On phone, layout and field controls shared a row with sorting and analysis. Both open desktop menus received pointer events above the sticky toolbar. The native category rail collapsed, reopened, found 办公用品 and filtered 560 items to 70 before chip removal restored 560. [Localized fixture](../../../scripts/m7/thumbnail-bench) · [Browser icon assertions](../../../kufang/tests/browser/m3-navigation.spec.ts)

**Verified.** The external `m7-shots/phase1b` index contains eight new captures and the two original stock references. The ten PNGs have distinct hashes and match their labeled dimensions. The capture namespace, volumes, network and image tags were removed.

**Verified.** The browser recheck at `0ad2e69` passed 10 desktop and phone cases covering the shell, inbox, saved views, grouped table and staged stock filters. The earlier runs exposed stale test selectors, clipped menus, a phone dialog visibility regression and insufficient contrast on a Nuxt placeholder. The recheck exercised the corrected menu, thumbnail dialog, save dialog and inbox. [Navigation test](../../../kufang/tests/browser/m3-navigation.spec.ts) · [Inbox test](../../../kufang/tests/browser/m4-notifications.spec.ts) · [Stock tests](../../../kufang/tests/browser/m7-stock-browse.spec.ts)

**Verified.** Applied filter chips are removable. The live cutoff and the native positive-stock or outstanding-loan predicate are fixed page restrictions. D-084 adds distinct authorized positive-holding location and lot counts at item grain. The detail columns remain available at their respective grains. [M7 stock grain](../contracts/M7.md#r01--stock-grain-and-cutoff) · [D-084 tests](../../../kufang/tests/Feature/M7/OperatorStockTest.php) · [Filter authorization](../contracts/M7.md#r05--explicit-filters-and-facets)
