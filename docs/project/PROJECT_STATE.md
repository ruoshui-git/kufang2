# Project state

Updated 2026-12-04 (repo public at github.com/ruoshui-git/kufang2, D-004). Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research** (see `docs/investigation/PLAN.md`). Six research delegates running in the shared checkout, each writing its own files under `docs/investigation/`. Running ledger rows: 1.1–1.6. Exit gate: root reads every report, spot-verifies key claims, commits, then starts P1R challenge reviews and P2 domain modelling.

## Baseline on `main` (`bbc0fbf`)
Docs only. No code, no tests yet.

## Open
- **Waiting on the owner:** SSH agent for the read-only fetch of a current production backup (the agent socket was down on 2026-12-04).
- **Production data (D-005):** pre-furniture production backup 20261111T135618Z (138 items, 202 SLEs, loans) restored into container `kufang2-proddata-mariadb` (db `prod_20261111`, no published port; files in `/home/ruoshui/code/kufang2-data/`). Current production (furniture baseline + per-room 期初) not yet fetched.
- **Unverified:** everything in P1 until root review.

## Next
1. Review P1 reports as they land; record findings; commit.
2. P1R independent challenge reviews (A/B lost-functionality, D stack verdict).
3. P2 domain model + frozen prototype contract, then P3 prototype orchestrator.
