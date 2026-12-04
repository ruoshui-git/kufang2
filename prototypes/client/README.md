# P3b shared Inertia client

**Verified.** The client has seven Vue 3 and TypeScript pages, mapped below. The same build is mounted by either engine. The engines own authentication, read scope, the HTML shell and Inertia responses. The client owns presentation, JSON commands, field errors, retry keys and reauthorization on history navigation. [Entry point](src/main.ts), [API client](src/api.ts), [navigation guards](src/privacy.ts), [frozen HTTP contract](../../docs/project/CONTRACTS.md#3-http-interface).

| Page route | Inertia component | Scoped data |
| --- | --- | --- |
| `/login` | `Login` | Null |
| `/holdings` | `Holdings` | `GET /api/v1/holdings` |
| `/drafts/{id}` | `DraftReview` | `GET /api/v1/drafts/{id}` |
| `/loans/{id}/settle` | `LoanSettlement` | `GET /api/v1/loans/{id}` |
| `/counts/{id}` | `CountReview` | Internal scoped `CountReview` |
| `/events/{id}/print` | `PrintableRecord` | `GET /api/v1/events/{id}` |
| `/reports/{id}` | `Report` | `GET /api/v1/reports/{id}` |

## Build and engine interface

**Recommendation.** Use Node 24.8 or newer and pnpm 12.18.0. Run these commands in `prototypes/client`. [Package manifest](package.json).

```sh
pnpm install --frozen-lockfile
pnpm run check
pnpm run build
pnpm run audit
pnpm run licenses --json
```

**Verified.** The output is `dist/p3b.js`, `dist/p3b.css` and `dist/version.txt`. The version hashes both emitted assets. Set `P3B_CLIENT_DIST` to the absolute path to `dist` before starting either engine. The engine serves the assets under `/build/`. The HTML shell needs a responsive viewport, the CSS link, a module script and a `<div id="app" data-page="…">` with the attribute escaped. [Build config](vite.config.ts), [version script](scripts/version.mjs).

**Recommendation.** Set `page.props.session` to the scoped `GET /api/v1/session` data or null and use `page.props.data` from the table. The engine should return `Vary: X-Inertia` and `Cache-Control: private, no-store` on protected HTML, Inertia and location responses. Holdings partial visits request only `data`. For an Inertia GET with an obsolete asset version, return 409 with `X-Inertia-Location` targeting the current page and query. Guest protected document requests redirect to `/login`. A signed-in actor outside the resource scope receives 404. [Browser assertions](tests/browser.spec.ts), [Inertia v2 protocol](https://inertiajs.com/docs/v2/core-concepts/the-protocol).

**Verified.** JSON writes include the session's CSRF header and a UUID idempotency key. A form retains the key for an ambiguous outcome until the exact submitted payload is resolved. The protected page does a fresh document read on a 404 or capability denial. A 401 or CSRF failure clears the token and navigates to login. The app encrypts Inertia history, clears its key on leaving the document and requires a fresh server read on browser history traversal. [API client](src/api.ts), [navigation guards](src/privacy.ts).

## Browser gate

**Recommendation.** Install Chromium once with `pnpm exec playwright install chromium`. Use a disposable engine with the migrated canonical schema, the client mounted, and `KUFANG_P3A_TEST_HOOKS=1`. Supply the loopback engine origin, fixture-owner PostgreSQL URL, absolute engine wrapper and report directory. Start only one browser gate at a time. [Playwright config](playwright.config.ts), [fixtures](tests/fixtures.ts).

```sh
P3B_BROWSER_URL="$BASE_URL" \
P3B_BROWSER_SEED_DSN="$SEED_DSN" \
P3B_ENGINE_RUN="$ENGINE_WRAPPER" \
P3B_BROWSER_REPORT_DIR="$REPORT_DIRECTORY" \
pnpm run test:browser
```

**Verified.** The fixture code generates unique synthetic accounts with fresh Argon2id hashes and seeds rooms, items and a borrower in the disposable database. It uses real API sessions and commands to create test records. It obtains the report's outbox job ID from the fixture database and invokes the engine wrapper as `worker-once JOB_ID`. Each run reuses the schema and leaves fixture rows for disposal with the test database. [Fixture setup](tests/fixtures.ts).

**Verified.** The driver defines three cases per project for desktop and 360 px mobile Chromium, with one worker. It captures screenshots and Playwright traces under `artifacts/` and writes Playwright's JSON report to `results.json`. The write-revocation case waits for a PostgreSQL advisory lock waiter before logging out the browser's real session and verifies the refused request created no idempotency receipt. The back-navigation case revokes the session between visits and checks for a fresh denied server request and any stale DOM exposure. Fixture passwords and sessions may appear in traces. Keep traces outside publication commits. [Playwright config](playwright.config.ts), [browser cases](tests/browser.spec.ts).

## Dependency evidence

**Verified.** The direct dependencies are pinned and the transitive graph is locked. The installed Linux resolution lists MIT for Vue, Inertia, Vite, the Vue Vite plugin, Vue TypeScript tooling, pg and the type packages. Playwright and TypeScript list Apache-2.0. The complete production graph lists 58 MIT, one BSD-2-Clause, one ISC and two BSD-3-Clause packages. The installed full graph also lists Apache-2.0 and MPL-2.0, with MPL-2.0 used by the build-only Lightning CSS packages. `pnpm run audit` reported no known vulnerabilities on 2026-12-04. Reproduce with `pnpm run licenses --json`, `pnpm licenses list --prod --json` and `pnpm run audit`. [Manifest](package.json), [lockfile](pnpm-lock.yaml).
