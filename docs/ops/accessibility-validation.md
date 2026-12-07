# M6 accessibility validation

**Verified scope.** The browser matrix is prepared for the real disposable Laravel/PostgreSQL application. It uses synthetic accounts, roles, events, stock and attachments. The matrix covers the 50 registered Inertia paths, with a separate styled M4 denial, draft variants and approval from both the proposer and reviewer roles. The root redirect and the unused FoundationPage component are outside the rendered page count. The Playwright projects use 1440×900 desktop and 390×844 mobile Chromium. [Routes](../../kufang/routes/web.php) · [M4 page registry](../../kufang/app/Http/M4) · [Browser config](../../kufang/playwright.config.ts) · [Matrix](../../kufang/tests/browser/m6-accessibility.spec.ts)

| Surface | Verified source coverage |
| --- | --- |
| Auth, navigation, stock and admin | Login and rejected login, skip link, stock search and forward/backward tab order, operations navigation, catalog/item, places and room go-live, people, activities, access/account. |
| Transaction and review | Receipt and transfer drafts, issue, damage and selected repair, checkout and loan detail/list, both settlement entry points, count entry/review, approvals list and review, event history/detail/correction, and draft/count/event print routes. |
| Reports, media and inbox | Dashboard, all nine browses, legacy report, saved views, export preview/list/detail, protected M4 read error, item and event media, PDF and literal text previews, inbox and loaded notification settings. |
| Inline confirmations | Move-place warning, focus on opening, Escape/button cancellation and return to the trigger. Saved-view deletion with a focused prompt and Escape cancellation. Room go-live confirmation is disabled until the consent checkbox is selected. |
| Native dialogs | Delete item, category, activity and activity type. Retire/delete place. Remove item/event attachments. Each is entered by keyboard and dismissed through Playwright's native dialog API. File selection is opened by keyboard and supplied synthetic bytes through the chooser API. |
| Keyboard paths | Tab/Shift+Tab focus and 44 CSS pixel control checks on exercised controls, Enter/Space activation, receipt picker Escape, stock selection and posting, distinct approval, settlement and count posting, correction reason, report result focus, saved view creation/cancellation and inbox preference change. |
| Negative checks | Wrong password exposes a focused alert. Closed picker options are absent from the interactive flow. The proposing account has no approval action. Cancelled confirmations preserve fixture state. A denied resource exposes no download link. Text and PDF previews use inert text or canvas with no embedded document nodes. |

**Recommendation.** Run the native matrix from the repository root in the assigned browser slot. This example uses S5's HTTP and fixture DB ports. The production-test launcher generates disposable credentials at startup and reuses them for the browser run. [Browser launcher](../../kufang/run#L594) · [Port allocation](../project/briefs/M6-orchestrator.md#L168)

```bash
(
  set -e
  unset KUFANG_SECRETS_FILE BASE_URL SEED_DSN READ_DSN KUFANG_PUBLIC_ORIGIN BROWSER_SYNTHETIC
  export KUFANG_STACK=kufang2-m6-s5 P3A_HTTP_PORT=8350 P3A_DB_PORT=8351
  export P3B_PROFILE=production-test KUFANG_DISPOSABLE=1
  trap './kufang/run down' EXIT
  ./kufang/run up
  KUFANG_A11Y_REQUIRE_CSP=1 ./kufang/run browser tests/browser/m6-accessibility.spec.ts
)
```

**Recommendation.** Supply the integrated Nginx CSP for the enforced run. The matrix records CSP console errors and can require the enforced header on audited responses. Use the release security/ingress probes for hostile resources, framing and forwarding. Read `playwright-report/results.json` and its attachments (or the configured `BROWSER_REPORT_DIR`). Fix serious/critical axe results and retain any moderate findings with their rule, affected state and rationale. Review incomplete contrast checks manually. Inspect focus order, clipping, mobile hit targets and screenshots, particularly for the updated place picker, move confirmation, correction input, report/exports and saved-view confirmation. [Frozen gate](../project/contracts/M6.md#g--test-list-and-frozen-contract-self-check) · [Playwright config](../../kufang/playwright.config.ts)

**Verified scope.** Source-level preparation includes no browser or device results. Browser chrome and OS pickers are outside axe's document scan, so their prompts and focus return are checked through Playwright events and manual review. Keep screen reader announcements, manual contrast and visual focus away from the tested controls, scanner camera permission, print output, closed-app push and iPhone picking on the integration checklist. Existing M3/M4 workflow suites provide additional camera, print, download, revocation and notification coverage. [Browser tests](../../kufang/tests/browser) · [M6 exit gate](../project/briefs/M6-orchestrator.md#exit-gate) · [Device follow-ups](../project/PROJECT_STATE.md#L58)
