# DR1 research state

**Verified.** Scope is the [owner request](00-owner-request.md) and [orchestrator brief](../../project/briefs/DR1-orchestrator.md). Current v2 source baseline is `origin/main` at `525c0d6` and the M8 comparison starts at the locally available `origin/integration/m8` at `480106c` (checked via `git rev-parse --short`). The private source is pinned at `capture-20261212T181824Z` (`git tag --points-at HEAD` at kickoff).

| Phase | Evidence and status |
|---|---|
| 0 | **Verified.** Defined ownership and data format. Phase 0 commits are `564aed5` and `d1edda7` in the respective repos. |
| A | **Verified.** A1–A6 research complete. |
| B | **Verified.** Integrated public and private reports, merged three matching location records, validated 170 records, prepared a 136-record queue and generated the note dry run with three Items on hold. |
| C | **Verified.** C1 delivered six Major and two Minor findings. See the [C1 dispositions](reviews/DR1-C1.md#orchestrator-dispositions). The [bounded C2 recheck](reviews/DR1-C2.md) found one further Major issue and zero Blockers. The note rehearsal now emits held material only, and all eight mapping-only promotion controls pass. |

**Recommendation.** A1 owns `03-existing-audit.md`. A2 owns `02a-open-source.md`. A3 owns `02b-commercial.md`. The orchestrator owns `02-external-software.md` (cross-product analysis). A4 and A5 own `domain-research-dr1/{electronics,other}.{md,json}` respectively. A6 owns `07-ui-ux.md` and private `domain-research-dr1/mockups/index.html`. The mockups stay inside the explicitly designated private worktree. See the [brief deliverable map](../../project/briefs/DR1-orchestrator.md#deliverables-file-layout-adjust-names-if-needed-keep-the-numbering). The orchestrator owns all synthesis, validation and publication checks. Only aggregate results and generic examples belong in this directory.

**Recommendation.** Resolve candidacy, compatibility, and exact physical mappings in the private review queue as evidence arrives. Public decision IDs use `DR1-NN` per the [brief](../../project/briefs/DR1-orchestrator.md). The local progress companion carries worker task references during execution.

## Verification evidence

**Verified.** On WSL Ubuntu, the private stdlib validator and an independent Draft 2020-12 schema validator each accepted 170 records with zero errors. The private report agrees with the five kind totals. All 170 records are covered by field report links and all 95 JSON line anchors resolve. The 136-record review queue agrees with the dataset's questions and mapping dispositions. The validation output and both note artifacts reproduced byte for byte. All 58 referenced original-photo digests were checked against the private originals. The corrected note rehearsal preserves the previous text, has zero eligible edits and lists three held Items with qualified evidence. Evidence: private `domain-research-dr1/{validate_dataset.py,validation.tsv,REAL-DATA.md,REVIEW-QUEUE.md,propose_notes.py,note-proposals.diff}`.

**Verified.** Before closing C2, a focused Python fixture run passed 30 validator and note assertions. Four further C1 controls passed for an unrelated known code, mislabeled proximity evidence, a case-only relationship duplicate and a questioned mapping. The standalone HTML script passed `node --check`. A Node VM smoke rendered all six routes under four role fixtures and passed six scope, action and taxonomy assertions. Browser layout, accessibility on actual devices and live API behavior remain unverified. [UI verification limits](07-ui-ux.md#implementation-boundary-and-review).

**Verified.** The public publication scan uses added lines in the full requested diff. Values matching the redaction patterns are counted for the gate. A separate baseline comparison attributes the pre-existing filesystem paths, three collection anchors and the literal Item-code pattern to the kickoff brief. `daa54de` is the supplied starting commit. The new investigation documents contain zero such paths or collection anchors. The remaining manual review covers names and source privacy. [Publication scope](../../project/briefs/DR1-orchestrator.md#deliverables-file-layout-adjust-names-if-needed-keep-the-numbering).

```sh
added() {
  git diff --no-ext-diff --no-color --unified=0 "$1" | sed -n '/^+[^+]/s/^+//p'
}
added origin/main...integration/dr1 | rg -ic '\bI[T]M-[0-9]+\b|\b[0-7][0-9A-HJKMNP-TV-Z]{25}\b|\b[0-9a-f]{64}\b'
added origin/main...integration/dr1 | rg -ic '\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b|\b(?:[0-9]{1,3}\.){3}[0-9]{1,3}\b|\bkufang\.(?:org|online)\b'
added origin/main...integration/dr1 | rg -ic 'BEGIN [A-Z ]*PRIVATE KEY|\b(?:ghp_|github_pat_|sk-proj-|sk-live-)[A-Z0-9_-]{12,}|\bBearer [A-Z0-9._-]{20,}|t3[-]thread://|node:delegated[-]task:'
added daa54de...integration/dr1 | rg -ic '/[h]ome/|\bT[12]/[A-Z0-9]'
git diff --check origin/main...integration/dr1
```

**Verified.** Each `rg` check above returned zero matching lines, which `rg` reports with exit status 1. The full-range comparison with the kickoff inputs yielded eight filesystem-path occurrences and three collection anchors in the pre-existing brief. `git diff --check` passed after removing whitespace-only context from the private review diff.
