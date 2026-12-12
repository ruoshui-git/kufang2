# Orchestrator brief: M8 — Owner feedback round 1

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) freezes the Phase 0 spec, verifies, merges and deploys. The owner reviews the Phase 0 mockups before the matching slices are built (D-092.5). Settle anything inside the frozen spec yourself; escalate only contract and decision changes.

**Start from:** latest `main` (with D-092..D-097 and this brief) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m8`, and push it and the worker branches to `origin`. This repo is **public**: the publication rules in `AGENTS.md` apply to every commit.

## Goal
The owner reviewed the M7 app and asked for eleven changes. Read **D-092..D-097** first: they hold the findings, with file references, and the rulings. When M8 is done:
- overlays always cover the sticky bars;
- one image viewer pages through all of an item's images from anywhere a cover appears;
- links from a live page stay live;
- there is a 设置 page (five text sizes, density, default date range, install guidance);
- there is a 库房 hub for rooms and the place structure;
- the dashboard says when it shows only the top 10;
- categories have no ERPNext root and one picker everywhere;
- the UI says 单据 instead of 凭证.

## Phase 0 — spec and mockups, then stop for the freeze
Docs and mockups only; no product code.
- **`docs/project/contracts/M8.md`:** every API, read-model and schema change, with request and response shapes, authorization, error codes from `CONTRACTS.md` §3, and allowed and denied tests. It covers:
  - the D-093 live-link rule, listing every link builder it touches (grep both `app/` and `resources/js` for `asOf` in link and href construction, not only the ones D-093 names);
  - the text-size scale, its migration and the native-endpoint mapping (D-097.2);
  - the default date range preference and where it applies (D-097.4);
  - the category migration and the uploads-v2 mapping (D-095.1, D-095.4). Confirm the uploads snapshot/replay comparison stays exact, and check whether the intake API or `kufang-uploads` batches can name the root; report what you find;
  - the 库房 hub read model and any new place endpoints (D-096), reusing M2 place rules and guards;
  - the item image list the shared viewer needs (D-092.2), under media permissions.

  Mark each change to an existing frozen rule as `AMENDS <contract §>` with the D-ID that allows it. Anything not covered by D-092..D-097 is a `CONTRACT ISSUE M8-NN` with your proposal.
- **`docs/ui/UI_UX.md` and `DESIGN_SYSTEM.md` updates:** the overlay layer rule, the image viewer, the 设置 page, the 库房 hub and its place in navigation, the category picker (every place it appears), and the dashboard "top 10" note.
- **Glossary (D-094):** `docs/ui/GLOSSARY.md`, listing every current user-visible string with 凭证, its replacement, and one name per document kind. Also list other inconsistent document words you find (单据, 记录, 凭证 mixed for the same thing).
- **Mockups for the owner:** the category picker (stock filter rail on desktop and phone, item editor, admin catalog, dashboard 按类别), the 库房 hub (operator view and admin structure editing, desktop and phone), and two or three options for where the default date range is set and what it affects. Build them as static HTML pages or screenshots of a throwaway branch, using synthetic data shaped like staging (24 categories, depth 2 after the root is removed, 14 top level; about 58 places). Put them in `/home/ruoshui/code/kufang2-data/m8-mockups/` with an `index.html`, outside the repo.
- **Slice plan** for Phase 1 (suggested below).
- **Then report `M8 SPEC READY`** with the commit SHA and the mockup index path, and wait in your thread. Root reviews, shows the mockups to the owner, and replies with the freeze and any changes.

## Phase 1 — slices after the freeze (adjust the split if a better one exists, and explain it)
1. **Overlays and image viewer** (D-092.1–2): Nuxt UI config for the overlay layer, a Playwright check per overlay type against the sticky bars, and the shared viewer replacing `BrowseLightbox` and the item-page modal.
2. **Live links** (D-093): server and client link builders, with tests for live and historical sources.
3. **设置 page** (D-097): page, migration, endpoints, install entry, and removing the form from `/operations`.
4. **库房 hub** (D-096): operator view, go-live moved off `/operations`, admin structure editing.
5. **Dashboard** (D-092.3).
6. **Categories** (D-095): migration, uploads-v2 mapping, the shared picker and every call site.
7. **Wording** (D-094): last, after the other slices are integrated, so it doesn't conflict with them.

Slices 3 and 4 both edit `/operations`, and 1 and 6 both touch the stock browse; order or split them so no two parallel workers edit the same files.

## Review and verification order (D-092.4)
1. Your milestone gate passes on `integration/m8` from a fresh clone.
2. You start a fresh reviewer on a **different account from the authors**, giving it this brief, the frozen spec, `contracts/M8.md` and the diff from `main`.
3. If it reports any Blocker or Major finding, fix them (test first) and have a fresh reviewer recheck those findings before reporting.
4. Report `M8 READY` to root only when the latest review has no open Blocker or Major finding. Root then reads the diff, runs its own fresh-clone gate and browser check, and merges.

## Constraints
- **Frozen:**
  - `CONTRACTS.md`, `contract/*.sql` and `contracts/M1..M7.md`, except where D-093/D-095/D-097 amend them through `contracts/M8.md`;
  - D-001…D-097;
  - `contracts/M8.md` and the `docs/ui/*` changes once root freezes them.

  Escalate gaps as `CONTRACT ISSUE` or `DECISION NEEDED`.
- **Existing callers keep working:** the frozen native API, `tools/uploads-v2` (its tests pass and its reconciliation stays exact), and the intake bearer API. Engine semantics stay unchanged.
- **Migrations:** additive and forward-only, numbered after 000018, each with a test against real PostgreSQL that it runs on data shaped like staging (root present and absent). Root releases to staging with a matched rollback set; note in your report which migrations need it.
- **Accounts and models:**
  - You run on `codex_ws1`. Spread workers across `codex_ws2`, `codex_ws3`, `codex_ws4` and `codex_ws5`.
  - `codex` (personal) is out until 2026-12-14 09:42Z; don't use it.
  - On a usage-limit or revoked-login failure, re-delegate on another account and note it.
  - Use `gpt-6.2-sol` (reasoningEffort high) for design-heavy and cross-cutting work, and `gpt-6-luna` for bounded slices and fixes. Always `serviceTier: "priority"`.
  - Reviewers must be on a different account from the work they review.
- **Resources (hard):**
  - WSL2 has 13 GB and 16 CPUs; the ERPNext dev stack is stopped, so leave it stopped.
  - At most **5 heavy workers** at once.
  - Outside a milestone-gate run, one browser suite at a time.
  - Don't start a stack while `free -m` shows less than 1.5 GiB available.
  - Name containers and volumes `kufang2-m8-*` (add the prefix to the `KUFANG_STACK` checks).
  - Remove everything you create.
- **Ports (127.0.0.1 only):**
  - workers use 8300–8339 and 8350–8369;
  - you use 8340–8349;
  - the milestone gate uses its blocks inside 8380–8399.

  Never use 8000, 8080, 3774, 5173, or root's 8370–8379.
- **Don't touch:**
  - the temple_inventory checkout (read-only; use `git -c safe.directory='*'`) and the ERPNext stack;
  - `kufang2-proddata-*`;
  - `/home/ruoshui/code/kufang2-data/` (read-only, except `m8-mockups/` and `m8-shots/`);
  - `prototypes/`;
  - `/home/ruoshui/code/kufang-uploads`;
  - the staging host, any remote host, DNS and GitHub settings.

  Never run `wsl --shutdown` or restart Docker.
- **Publication:** synthetic fixtures only. No screenshots of real data or of the original app in the repo.

## Exit gate
- The milestone gate passes on `integration/m8` from a fresh clone in dev, production-test and production.
- **No regression:**
  - runner 84/0/3 exact parity;
  - probes 87/87 and 45 shared tests;
  - production 3/20;
  - Pest and Playwright counts at or above the current `main` baseline (Pest 590 / 19,807, Playwright 210 + 4 skipped).

  Every removed or rewritten test needs a stated reason.
- Every `contracts/M8.md` rule has allowed and denied tests.
- No user-visible "凭证" remains (a test or a static check enforces it), and no "All Item Groups" appears after the migration.
- Axe reports no serious or critical violations on new or changed pages and dialogs at 390×844 and 1440×900.
- **Screenshots:** every new or changed page at both viewports, plus the five text sizes, in `/home/ruoshui/code/kufang2-data/m8-shots/` with an index.
- `kufang/RESULTS.md` gains an M8 section with counts and gate timings.

## Report
Use the format in `ORCHESTRATION.md`. Report `M8 SPEC READY` at the end of Phase 0, a short note when each slice is integrated, and `M8 READY` at the end (after a review with no open Blocker or Major finding). Include every worker's and reviewer's task ID, account, model, branch and SHA.
