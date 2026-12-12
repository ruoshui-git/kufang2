# 01 · DR1 executive summary

**Recommendation.** Add room and shelf documentation, then exact model-level compatibility and a small pilot for unique equipment sets. Keep the v2 stock ledger and custody model as the authority for quantities, lending, condition and counts. Introduce scope-change postings, committed quantities and group operations only after the live workflows and their authorization, history, and correction rules are approved. [Architecture](08-domain-model.md), [roadmap](10-roadmap.md).

**Verified.** Current v2 already has quantity, lot and tagged-unit stock, scoped places, read models, count and stock history, custody, auditable commands, and reviewed Capture-derived intake. Its current set fields describe catalog units staff lend and count whole. The production copy before the December 7 batch had 559 stock Items, four batch-enabled Items and zero native serial or fixed-asset records. By the December 8 catalog export, 640 Items had been published and the new electronics category held 15 Items, eight new and seven moved. The pinned Capture mirror includes nonempty photos and notes independently of count status, with 105 undeleted entries having no quantity. These are different snapshots and grains. [Ecosystem audit](03-existing-audit.md), [aggregate verification](04-real-data-summary.md#source-denominators).

**Recommendation.** The central choices for owner review are:

- **Recommendation.** Use Stock, Batch and Asset as clear managed entry options and Reference for place-based documentation. A shelving photo and description can remain useful without an Item code. An incomplete count needs a different status from intentional non-tracking. [Tracking and place design](08-domain-model.md#inventory-concepts-and-first-release).
- **Recommendation.** Treat a unique set as a versioned configuration using real tracked-unit identities and plainly described untracked accessories. Preserve the existing whole-unit workflow. Start with explicit composition changes and defer stock commitments until the pilot shows where individual items need protection from competing use. [Set comparison](02-external-software.md), [decision DR1-08](11-decision-log.md).
- **Recommendation.** Keep dedicated physical pairing independent of membership or storage. Use an exact equipment model and supported variants for compatibility. Show available quantities and places through scoped native stock reads. Verify buying/replacement decisions against manufacturer documentation or an explicit vetted source note. [Relationship architecture](08-domain-model.md#proposed-schema-and-constraints), [real-data scope](04-real-data-summary.md#patterns-and-implications).
- **Recommendation.** Describe 纳入管理 and 退出管理 as auditable changes to inventory scope. A signed effect changes the managed balance with its own event semantics, and a reviewed compound command can add one individually identified part to a set in the same commit. Keep the control and evidence for true acquisition, disposal, count and custody as existing. [Transactions and authority](08-domain-model.md#transactions-history-and-availability).
- **Recommendation.** Keep field evidence in a private versioned dataset now. Use a reviewed ID mapping and exact replay later. Resume production note work only after review of the offline diff and a separately authorized plan. [Migration](09-migration-and-preservation.md), [private package map](04-real-data-summary.md#private-package).

**Verified.** Comparative research examined seven open-source systems and four commercial systems using pinned source or dated vendor material. The approaches include physical configurations, planned packages, reservations, typed equipment compatibility and lightweight location records. The private data reports distinguish what the sources confirm from proposals that still need an exact tag, variant, count or owner confirmation. [Comparison](02-external-software.md), [evidence package](04-real-data-summary.md).

**Recommendation.** Decide which physical assemblies should keep the whole-unit workflow, which components need exclusive set membership, which undocumented objects deliberately stay outside tracking, and how an authorized shortage can release a commitment. The [decision log](11-decision-log.md) records the disagreements, escalation and other owner questions. The [mobile workflow designs](07-ui-ux.md) show how the candidate workflows fit current v2.

**Verified.** Independent challenge and bounded recheck identified design, source mapping and note rehearsal issues. The dispositions are recorded in [C1](reviews/DR1-C1.md#orchestrator-dispositions) and [C2](reviews/DR1-C2.md#orchestrator-disposition). The final private validator accepted 170 research records. The optional note package contains qualified held material for three Items and zero eligible edits. [Verification](STATE.md#verification-evidence).

## Deliverables

| # | Package |
|---|---|
| 1 | This summary |
| 2 | [External software and implications](02-external-software.md) |
| 3 | [Existing ecosystem audit](03-existing-audit.md) |
| 4 | [Real-data public results and private investigation index](04-real-data-summary.md) |
| 5–6 | [Private validated dataset and owner queue index](04-real-data-summary.md#private-package) |
| 7 | [UI and UX workflows](07-ui-ux.md), including the private prototype |
| 8 | [Domain model and database architecture](08-domain-model.md) |
| 9 | [Migration, dataset preservation and interim notes](09-migration-and-preservation.md) |
| 10 | [Proposed build priorities and acceptance scenarios](10-roadmap.md) |
| 11 | [Decision log](11-decision-log.md) |
