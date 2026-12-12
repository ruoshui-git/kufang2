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

## DR1R publication gate

**Verified.** DR1R-01 moved the original brief's worktree and source paths to the git-ignored local state and replaced the three private collection labels with their shared Capture folder description. The earlier commits remain in branch history. This gate reads the current head versions of every file changed by the full merge range.

```sh
range=origin/main...integration/dr1
tip=integration/dr1
mapfile -d '' changed < <(git diff --diff-filter=ACMRT --name-only -z "$range")
test "${#changed[@]}" -gt 0
scan() {
    local label="$1" pattern="$2" matches status
    if matches=$(git grep -I -n -i -E "$pattern" "$tip" -- "${changed[@]}"); then
        printf '%s: %s matching lines\n' "$label" "$(wc -l <<< "$matches")"
        return 1
    else
        status=$?
        test "$status" -eq 1 || return "$status"
        printf '%s: 0 matching lines\n' "$label"
    fi
}
scan 'Item codes and private IDs' '(^|[^[:alnum:]])I[T]M-[0-9]+|dr[1]:(location-record|relationship|set|scope-change|model-fact):|(^|[^[:alnum:]])[0-7][0-9A-HJKMNP-TV-Z]{25}([^[:alnum:]]|$)|(^|[^[:alnum:]])[0-9a-f]{64}([^[:alnum:]]|$)'
scan 'Host paths and collection anchors' '/[h]ome/|/[m]nt/[a-z]/|/[U]sers/|[a-z]:[/\\][^/\\[:space:]]|(^|[^[:alnum:]])T[12]/[A-Z0-9]|(^|[^[:alnum:]])(kufang\.(org|online)|([0-9]{1,3}\.){3}[0-9]{1,3})([^[:alnum:]]|$)'
scan 'Contacts and credential patterns' '[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}|(^|[^[:alnum:]])(\+1[ .-]?)?\(?[2-9][0-9]{2}\)?[ .-][0-9]{3}[ .-][0-9]{4}([^[:alnum:]]|$)|BEGIN [A-Z ]*PRIVATE KEY|(ghp_|github_pat_|sk-proj-|sk-live-)[a-z0-9_-]{12,}|Bearer [a-z0-9._-]{20,}|t3[-]thread://|node:delegated[-]task:'
git diff --check "$range"
printf 'Changed head files scanned: %s\n' "${#changed[@]}"
```

**Verified.** All three pattern groups returned zero matching lines across 17 changed head files. The full-range whitespace check passed. A manual pass checked private examples and source references. [DR1R-01 disposition](reviews/DR1R-dispositions.md).

## DR1R final verification

**Verified.** On WSL Ubuntu, `python3 -B domain-research-dr1/validate_dataset.py` passed with 170 records, 115 confirmed by source, 52 proposed and three rejected. It resolved 276 Capture entry and 16 collection citations, checked 78 photo citations against pinned metadata (58 distinct digests), and checked 57 confirmed membership and 17 compatibility assertions. All 22 archived withdrawal lines are accounted for by 21 dataset records and one explicit skip. The refreshed private review queue still has 136 records and 113 source questions.

**Verified.** `python3 -B -m unittest discover -s domain-research-dr1 -p 'test_validate_dataset.py'` passed 22 tests. The clean control passed against the preceding private head `f3a145f`. All five requested negative tests failed there because the prior validator accepted the mutated inputs. Standard schema validation also passed.

**Verified.** The saved validator summary, both note outputs and the import rehearsal matched fresh stdout byte for byte under `cmp`. The note rehearsal still has zero eligible edits. The offline import report contains eight attempts, five with zero writes, and ends with one dossier, two revisions, two mappings and three receipts. All three aliases resolve. The mockup passed 24 route/role renders and six checklist/permission assertions in a Node VM. Actual deployment, physical confirmation and browser layout were outside this research gate.

**Verified.** [DR1R dispositions](reviews/DR1R-dispositions.md) address all eight findings. DR1-17 records the remaining contract decision for any future implementation of scope corrections. The unmodified [frozen stock rules](../../project/CONTRACTS.md#2-transaction-and-policy-rules) remain authoritative.

## DR1R2 final verification

**Verified.** Root’s bounded recheck closed seven prior findings and requested two further evidence checks under DR1R-02. Both are implemented and tested. The private owner brief now uses a labelled desktop setup for the set pilot and lists the counter and bracket as a dedicated pairing. [DR1R2 dispositions](reviews/DR1R-dispositions.md#dr1r2-final-fixes).

**Verified.** On WSL Ubuntu, `python3 -B -m unittest discover -s domain-research-dr1 -p 'test_validate_dataset.py'` passed 27 tests. A separate run of the six earlier controls passed. The prior private head `24e2176` accepted both reported mutations in memory. The revised tests deny them. The stdlib and independent Draft 2020-12 validators passed with 170 records and zero errors. The saved validation report, both held-only note outputs and the import rehearsal matched fresh stdout byte for byte. The import rehearsal also reproduced across three hash seeds. The private README describes the human evidence review still needed.

**Verified.** The publication gate above was rerun for the final batch. It scanned 17 current head files across `origin/main...integration/dr1` and returned zero matches in all three pattern groups. `git diff --check` passed on the public merge range and the private fix range.
