# Orchestrator brief: M7 — Operator UI/UX rebuild and faster gates

**Role:** You are the orchestrator for this milestone. Follow `docs/project/ORCHESTRATION.md` and `AGENTS.md`. Root (Claude) freezes the spec and the contract addendum, verifies, reviews, merges and deploys. The owner sees the result only when M7 is done (D-078), so you own more of the day-to-day judgment than in earlier milestones: settle anything inside the frozen spec yourself, and escalate only contract and decision changes.

**Start from:** latest `main` (D-078/D-079 and this brief committed) in your own worktree of `/home/ruoshui/code/kufang2`. Integrate on `integration/m7`, and push it and the worker branches to `origin`. This repo is **public**: the publication rules in `AGENTS.md` apply to every commit.

## Goal
kufang2's backend already does nearly everything the original temple_inventory app does, but its UI is far behind: plain form filters, loose tables with no density choice, no thumbnails, no item page, two parallel families of list pages. When M7 is done:
- an operator moves through one coherent app with the original's look, navigation and density, built on kufang2's own model rather than copied rule by rule;
- every list page has the shared toolbar (search, scan, filters, chips, reset), table/list/card layouts driven by one column registry, thumbnails, totals and grouping, selection with bulk actions, and export of what is on screen;
- there is an item detail page, unified editors and pickers, and a real dashboard;
- the test gate is two levels, de-duplicated and parallel, and the milestone gate is far shorter than the 7,292 s M6 run.

Read **D-078** (UI scope, look, navigation, read model, out of scope) and **D-079** (gates) first.

## Inputs
- **Gap research** (read it fully): `/home/ruoshui/code/kufang2-data/m7-ui-research/ui-gap.md`, with screenshots in `shots/original/` and `shots/kufang2/` and their `README.md`. Rule IDs G-001…G-213, read-model gaps R01–R16, Nuxt UI coverage, domain differences and ten priorities.
- **The original app (read-only):** `/home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory`: `UI_UX_DECISIONS.md`, `DESIGN_SYSTEM.md` and its frontend source. Use `git -c safe.directory='*'` for git there. Never write to it, and don't start its stack (the ERPNext dev stack is stopped on purpose).
- **kufang2:** `kufang/resources/js` (Vue 3, Inertia 3, Nuxt UI 4.13.1, Tailwind 4), the M4 `/browse/*` read model, `CONTRACTS.md` and `contracts/M1..M6.md`.

## Phase 0 — two parallel slices, then stop for the freeze

### G · gates (D-079)
- Rework `scripts/m-gate.sh` and `kufang/run` into the **worker gate** and the **milestone gate**:
  - Each suite runs once.
  - The three profiles run in parallel on separate stack names and ports.
  - `--no-cache` builds happen only in the milestone gate.
  - The contract runner, probes and shared tests run once, in the profile closest to production that allows test hooks.
  - Production keeps its build, the test-hook refusal and the HTTP smoke.
- **Parallel Pest** with a separate database per process. Fix every test that relied on serial order or shared state; don't skip or delete tests. **Playwright** with several workers, data isolated per worker.
- Add `kufang2-m7-` to the `KUFANG_STACK` prefix checks.
- **Evidence:**
  - Old and new timings per step, measured from a fresh clone.
  - Identical test and assertion counts: Pest 474 / 15,816, Playwright 150 + 4 skipped, runner 84/0/3 with 39,747 assertions, probes 87/87, 45 shared tests.
  - Three consecutive green parallel runs to show no flakiness.
- G merges into `integration/m7` as soon as it is green. Later workers use the new gates.

### S · spec (docs only)
- **`docs/ui/UI_UX.md`:**
  - the page map and the five-destination navigation, including where 作业, 保存的视图 and 收件箱 go;
  - the shell;
  - the browse toolbar;
  - layouts and the column registry;
  - grouping and totals;
  - selection and bulk actions;
  - the item detail page;
  - editors and pickers;
  - exports and the job tray;
  - the dashboard;
  - loading, empty, forbidden and error states;
  - phone patterns (sheets, FAB) and keyboard;
  - for each page, which read model it binds to.

  Cite the G-rule IDs you port or adapt, and list what you drop and why.
- **`docs/ui/DESIGN_SYSTEM.md`:** tokens (jade only, structured for later themes), the four density stops with their geometry, typography, environment badges, and the component inventory, mapping each component to Nuxt UI or a custom build (see the research's Nuxt UI coverage notes).
- **`docs/project/contracts/M7.md`:** the additive, opt-in read-model changes for R01–R14 and R16 (R15 is out of scope).
  - For each change: request and response shapes, authorization and field visibility (thumbnails respect the same permissions as the media they come from), error codes from `CONTRACTS.md` §3, and allowed and denied tests.
  - The four-density preference is a new field. The old two-value field keeps working and maps onto the new scale.
  - Label anything that changes an existing semantic as `CONTRACT ISSUE M7-NN` with your proposal.
  - Include a performance budget for list pages with thumbnails at real data size (≈560 items, ≈660 balances, ≈1,300 photos), measured on synthetic data of that size.
- **Self-check:** for every new rule, cite the contract rules and runner cases it touches and show there is no contradiction.
- **Slice plan:** a slice plan for Phases 1–4.
- **Then report `M7 SPEC READY`** with the commit SHA and wait for root in your thread. G may keep running while you wait.

## Phases after the freeze (adjust the split if a better one exists, and explain it)
1. **Foundations, proven on 库存:**
   - tokens and the shell with the new navigation;
   - the density preference end to end;
   - the shared browse toolbar;
   - DataTable with sticky header and group rows, column registry, resize and pinning;
   - layout switch;
   - ItemImage with lightbox;
   - the state components;
   - the backend additions the stock list needs (thumbnail projection, filters, search fields).

   Do the shared groundwork first, then parallel slices.
2. **List pages:** 货物流动 (movements), 借用 (loans), damage, expiry, locations, counts, activities, reconciliation, drafts and inbox, all on the shared components. Includes selection and bulk actions, exports of the visible projection, and the job tray.
3. **Details, editors and dashboard:**
   - the item detail page (with intake evidence);
   - place and room pages;
   - unified editors and pickers (remote pickers on `UInputMenu` or equivalent);
   - the dashboard (distributions, recent records, upcoming expiry);
   - admin pages brought onto the same components.
4. **Polish:**
   - keyboard paths;
   - phone layouts at 390×844;
   - an axe pass with no serious or critical violations at 390×844 and 1440×900;
   - tooltips;
   - removing the dead old pages and routes, once nothing links to them.

**Reviews inside the milestone:** after each phase, have the integrated phase reviewed by a fresh reviewer on a **different account from its authors** (brief, diff, the spec sections it implements). Fix the findings before the next phase builds on it. Root still runs its own independent review at the end.

## Constraints
- **Frozen:**
  - `CONTRACTS.md`, `contract/*.sql`;
  - `contracts/M1..M6.md`;
  - D-001…D-079;
  - `docs/ui/*` and `contracts/M7.md` once root freezes them.

  Escalate gaps as `CONTRACT ISSUE` or `DECISION NEEDED`. UI details inside the frozen spec are yours to settle; record them in the spec.
- **Existing callers keep working:** the frozen API, the uploads client (`tools/uploads-v2`) and the intake bearer API. Engine semantics stay unchanged.
- **Accounts and models:**
  - You run on `codex_ws4`. Spread workers across `codex_ws3`, `codex_ws4` and `codex_ws5`. ws5 is untested today; on a usage-limit failure there, re-delegate and note it.
  - `codex_ws1` and `codex_ws2` are out of credits: don't use them.
  - `codex` (personal) is root's review account. Use it for workers only if ws3, ws4 and ws5 are all exhausted, and tell root when that happens.
  - Use `gpt-6.2-sol` with reasoningEffort high for design-heavy and cross-cutting work, and `gpt-6-luna` for bounded slices and fixes. Always `serviceTier: "priority"`.
  - Reviewers must be on a different account from the work they review.
- **Resources (hard):**
  - WSL2 now has 13 GB and 16 CPUs. The ERPNext dev stack is stopped; leave it stopped.
  - At most **5 heavy workers** at once.
  - Outside a milestone-gate run, one browser suite at a time.
  - Don't start a stack while `free -m` shows less than 1.5 GiB available.
  - Name containers and volumes `kufang2-m7-*`. Cap app ≤768m, db ≤384m and runner ≤512m per stack, unless G's measured gate design needs different caps; say which.
  - Remove everything you create.
- **Ports (127.0.0.1 only):**
  - workers use `8300 + 10 × n` for n = 0…3 and 5…6 (8300–8339, 8350–8369);
  - you use 8340–8349;
  - the milestone gate's parallel profiles use the blocks G defines inside 8380–8399.

  Never use 8000, 8080, 3774, 5173, or root's 8370–8379.
- **Don't touch:**
  - the temple_inventory checkout and the ERPNext stack;
  - `kufang2-proddata-*`;
  - `/home/ruoshui/code/kufang2-data/` (read-only, except new screenshot folders below);
  - `prototypes/`;
  - the staging host, any remote host, DNS and GitHub settings.

  Never run `wsl --shutdown` or restart Docker.
- **Publication:**
  - Synthetic fixtures only.
  - Never commit screenshots of the original app or anything taken from real data.
  - Put screenshots in `/home/ruoshui/code/kufang2-data/m7-shots/`, outside the repo.

## Exit gate
- The new **milestone gate** passes on `integration/m7` from a fresh clone in dev, production-test and production, with timings recorded.
- **No regression:**
  - runner 84/0/3 with exactly 5,146 / 1,073 / 39,747 / 14 / 0;
  - probes 87/87 and 45 shared tests;
  - all earlier Pest and Playwright tests still pass, with counts at or above the M6 baseline (Pest 474 / 15,816, Playwright 150 + 4 skipped).

  Every removed or rewritten test needs a stated reason.
- Every `contracts/M7.md` rule has allowed and denied tests. Thumbnails are never visible to a user who cannot see the source media.
- **Performance:** the list-page budget from `contracts/M7.md` is met on synthetic data at real size, with p50 and p95 recorded.
- **Accessibility:** axe reports no serious or critical violations on any page or dialog at 390×844 and 1440×900.
- **Screenshots:**
  - every page at both viewports;
  - the 库存 list in all four densities and three layouts;
  - matching original-app screenshots for the main pages, side by side, in `m7-shots/` with an index.
- `kufang/RESULTS.md` gains an M7 section with counts, LOC, gate timings (old and new) and the performance numbers.

## Report
Use the format in `ORCHESTRATION.md`. Report `M7 SPEC READY` at the end of Phase 0, then a short note when each phase is integrated and reviewed, and the final report at the end. Include every worker's and reviewer's task ID, account, model, branch and SHA.
