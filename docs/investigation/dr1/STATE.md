# DR1 research state

**Verified.** Scope is the [owner request](00-owner-request.md) and [orchestrator brief](../../project/briefs/DR1-orchestrator.md). Current v2 source baseline is `origin/main` at `525c0d6` and the M8 comparison starts at the locally available `origin/integration/m8` at `480106c` (checked via `git rev-parse --short`). The private source is pinned at `capture-20261212T181824Z` (`git tag --points-at HEAD` at kickoff).

| Phase | Evidence and status |
|---|---|
| 0 | **Verified.** Defined ownership and data format. Phase 0 commits are `564aed5` and `d1edda7` in the respective repos. |
| A | **Verified.** A1–A6 research complete. |
| B | **Verified.** Integrated public and private reports, merged three matching location records, validated 170 records, prepared a 136-record queue and generated the three-Item note dry run. |
| C | **Verified.** Fresh challenge and independent publication scan in progress. |

**Recommendation.** A1 owns `03-existing-audit.md`. A2 owns `02a-open-source.md`; A3 owns `02b-commercial.md`; the orchestrator owns `02-external-software.md` (cross-product analysis). A4 and A5 own `domain-research-dr1/{electronics,other}.{md,json}` respectively. A6 owns `07-ui-ux.md` and private `domain-research-dr1/mockups/index.html`. The mockups stay inside the explicitly designated private worktree. See the [brief deliverable map](../../project/briefs/DR1-orchestrator.md#deliverables-file-layout-adjust-names-if-needed-keep-the-numbering). The orchestrator owns all synthesis, validation and publication checks. Only aggregate results and generic examples belong in this directory.

**Recommendation.** Resolve candidacy, compatibility, and exact physical mappings in the private review queue as evidence arrives. Public decision IDs use `DR1-NN` per the [brief](../../project/briefs/DR1-orchestrator.md). The local progress companion carries worker task references during execution.
