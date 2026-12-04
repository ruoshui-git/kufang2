# Project state

Updated 2026-12-04. Root keeps this current after every milestone, merge or handoff. It's the first file a replacement root reads.

## Current milestone
**P1 Research** (see `docs/investigation/PLAN.md`). Six research delegates running in the shared checkout, each writing its own files under `docs/investigation/`. Running ledger rows: 1.1–1.6. Exit gate: root reads every report, spot-verifies key claims, commits, then starts P1R challenge reviews and P2 domain modelling.

## Baseline on `main` (`bbc0fbf`)
Docs only. No code, no tests yet.

## Open
- **Waiting on the owner:** GitHub remote for kufang2 (D-003); read-only production data snapshot for realistic volumes (else dev sample data + staging seed is the proxy).
- **Unverified:** everything in P1 until root review.

## Next
1. Review P1 reports as they land; record findings; commit.
2. P1R independent challenge reviews (A/B lost-functionality, D stack verdict).
3. P2 domain model + frozen prototype contract, then P3 prototype orchestrator.
