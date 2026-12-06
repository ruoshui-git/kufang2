# Independent review M4R: reports, exports, media, notifications

**Role:** independent reviewer.
- **Don't change code**, commit or push.
- Work read-only in a detached checkout of `origin/integration/m4` at `e598739`. Make your own with `git worktree add --detach`, and remove it when you're done.
- **Don't start containers or run the gates**: root is running them on this host. Static reading, `git` and `grep` are fine.

## Under review
- **Diff:** `git diff main...e598739` (about 135 files, 14.2k lines added). It contains:
  - the Reports, Exports, Media and Notifications domains, and the worker and scheduler wiring;
  - HTTP controllers and routes (`app/Http/M4/*`);
  - migrations `000010_m4_exports`, `000010_m4_media`, `000010_m4_notifications`, `000010_m4_saved_views` and `000011_m4_worker_reads`;
  - Vue pages and components, and the service worker;
  - `tests/Feature/M4Blackbox` and the other Pest tests;
  - the Playwright specs;
  - the deploy changes (`deploy.sh`, `compose.push.yml`, `deploy/README.md`) and `scripts/m-gate.sh`.
- **Intent:**
  - the frozen addendum `docs/project/contracts/M4.md`, frozen at `f124f88` by D-069;
  - the brief `docs/project/briefs/M4-orchestrator.md`;
  - the M4 section of `kufang/RESULTS.md`.
- **Governing docs:**
  - `AGENTS.md`;
  - `CONTRACTS.md` v1.0.28;
  - `contracts/M1.md`, `M2.md`, `M5.md` and `M3.md`;
  - `contract/schema.sql`;
  - decisions D-011, D-012, D-017, D-038, D-043, D-047, D-051, D-053, D-057, D-063, D-067 and D-069.

## Look for
- **Reports (REP-01..03, 06, 08):**
  - reports only read; no M4 path writes stock;
  - the reconciliation identity per key and per base unit, touched vs net, each operation counted once (M4 §B worked example);
  - the historical cutoff: same-instant events, site-day boundaries across DST, expiry on the cutoff day, D-017 effective history;
  - totals and group totals don't change with paging or collapsed groups;
  - a transfer between a readable and a hidden place shows the local leg only, with no hidden IDs, labels or document hints;
  - saved views: relative periods resolved per run, stale edit/delete, current authorization at every run.
- **Exports (REP-04/05, IMP-05):**
  - authorization at queue, at execution, at publication and at download; a revocation never yields a narrower file;
  - D-057 captured-session outcomes and the retry path;
  - export parity with the screen (headers, order, grouping, per-unit totals);
  - formula injection in XLSX and CSV (leading whitespace and control characters too); only system-generated links;
  - the M4-02 precision rule;
  - ZIP archives: member paths never come from staff text, one entry per digest, hidden attachments never included;
  - row, cell, byte and time caps fail with `LIMIT` and no partial file; the worker stays inside its memory cap.
- **Media (MED-01/02/04, RN-STG-04):**
  - attachment identity independent of byte deduplication; access through the attachment and its current parent;
  - the D-069 M4-01 retention rules: which associations can be detached, `REFERENCE_IN_USE`, tombstones;
  - reclamation stays inactive with no configured horizon, and can't delete bytes still referenced (races with re-association, leases, archives);
  - the M4-03 PDF/text admission (no WebP), previews with active content disabled;
  - the decoder wait: bounded, released on every exit, logs nothing private.
- **Notifications (NOT-01):**
  - inbox fan-out only to other authorized readers (D-069), recheck at list/detail;
  - `pushEvents` and `dailyExpiryDigest` default off and are rechecked at dispatch;
  - push destinations: HTTPS, host allowlist, no redirects, IP literals, internal addresses or odd ports (SSRF);
  - VAPID private key handling: never logged, never served, worker-only mount;
  - delivery is idempotent across retries; revocation wins over a queued send;
  - the digest runs once per site day.
- **Concurrency:** the M4 concurrency schedules ran only four times in total (once per Pest pass). Judge whether that's enough for each race, and name any race without a test.
- **Migrations and deploy:**
  - upgrade from M3 with staging-shaped data (gallery-order backfill, cover history);
  - constraints, no cascades that erase evidence, grants for runtime, migration and worker roles;
  - CONTRACT ISSUE M4-04: an image-only rollback to M3 over an M4 database. Say whether anything beyond attachment authorization breaks.
- **Front end:** Chinese UX at 390×844 for dashboard, browse, saved views, gallery and inbox; private data cleared on revocation and browser back.
- **Tests:** missing denied cases; whether the S0 black-box cases would catch a reversed rule; tests that can't fail.
- **Publication:** no real names, phone numbers, addresses, item rows or host values in this public repo.
- **Frozen baseline:** nothing changed in `prototypes/`, `CONTRACTS.md`, `contract/*.sql` or the M1/M2/M3/M5 addenda.

## Report
- Give each finding an ID `M4R-NN`, with:
  - severity (Critical/High/Medium/Low);
  - `file:line`;
  - a concrete failure scenario;
  - a suggested fix.
- Before you call something a contract violation, quote the frozen rule.
- End with a verdict: merge, merge with fixes, or don't merge.
- List the commands you ran and what you didn't check.
