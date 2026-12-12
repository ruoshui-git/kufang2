# 01 · DR1 executive summary

**Recommendation.** Start with one room’s 空间档案, one verified printer–supply relationship and one equipment set whose parts staff already manage separately. Use the pilot to see whether a checklist is enough for handoffs. Bring hard stock allocations to sets, management-scope postings and one-step set lending or transfer back for approval once the pilot shows where staff need them. [Owner request](00-owner-request.md), [roadmap](10-roadmap.md).

## What staff would do

1. **Recommendation.** Open 库房 to find a shelf photo, a short description and its location. A drawer of miscellaneous parts can be deliberately untracked. A cabinet that still needs a count shows that separately. Keep the familiar Stock, Batch and Asset choices for managed items. The Reference choice opens a place record with no Item code or stock balance. [Room workflow](07-ui-ux.md#1-walk-a-mixed-room), [tracking design](08-domain-model.md#inventory-concepts-and-first-release).
2. **Recommendation.** On a printer, look up cartridges for its exact model and region. Show current stock and locations when an authorized catalog match exists. A manufacturer-supported cartridge can appear in the lookup before the temple owns any. A dedicated statue–base pairing belongs to the two verified physical objects and can survive separate storage or the end of a set. [Relationship design](08-domain-model.md#proposed-schema-and-constraints), [field evidence](04-real-data-summary.md).
3. **Recommendation.** Open a computer set and check its listed components before a handoff. Include an identified monitor, an expected managed Item and quantity such as one HDMI cable, and a description for an untracked power lead. The checklist leaves availability unchanged. Use the existing editors for loans and transfers. Record additions, removals and substitutions in the set’s history. Keep assemblies staff count and lend whole as one catalog unit. [Set workflow](07-ui-ux.md#4-compose-adjust-and-disband-a-set), [lending and availability design](08-domain-model.md#transactions-history-and-availability).
4. **Recommendation.** When a cable from an uncounted box merits tracking, check for an existing record and document where it came from. A future 纳入管理 posting would show that staff began tracking existing property. 退出管理 would record the decision to end tracking. Keep stock, custody, damage, counts and corrections in the existing transaction workflows. [Management changes](07-ui-ux.md#5-register-and-assign-or-exit-management), [transaction design](08-domain-model.md#transactions-history-and-availability).

## What the research established

**Verified.** Kufang v2 already tracks stock by quantity, batch or individual tag. It can limit access by location, track loans and returns, record counts and stock changes, and review data from Capture. The latest catalog studied contained 640 Items. In the Capture snapshot, 105 of 879 undeleted observations had a blank quantity. The catalog lists managed inventory. Capture also records things that staff have yet to count or choose to document without a count. [Ecosystem audit](03-existing-audit.md), [aggregate evidence](04-real-data-summary.md#source-denominators).

**Verified.** The comparison covered seven open-source and four commercial systems, with relevant examples of place documentation, model-based supply lookup and checking physical set contents. The private evidence package validated 170 research records. Its queue contains 136 records with a question or mapping gap. The offline notes rehearsal has zero eligible edits. An independent challenge and a focused recheck examined the design and evidence handling. [Comparison](02-external-software.md), [private package index](04-real-data-summary.md#private-package), [first review](reviews/DR1-C1.md#orchestrator-dispositions), [recheck](reviews/DR1-C2.md#orchestrator-disposition).

## What we need the owner to decide

**Recommendation.** Pick the first shelf and who may document it, the exact printer and supply to check together, and one setup to pilot as a set. Then decide which assemblies stay whole, whether one tagged unit can belong to multiple active sets, and whether staff may close a set while a member is on loan. The private owner brief gives a real example and alternatives for each pilot choice. [Private package index](04-real-data-summary.md#private-package), [decision log](11-decision-log.md).

## Deliverables

| # | Package |
|---|---|
| 1 | This summary |
| 2 | [External software and implications](02-external-software.md) |
| 3 | [Existing ecosystem audit](03-existing-audit.md) |
| 4 | [Real-data findings](04-real-data-summary.md) |
| 5–6 | [Private dataset and review queue index](04-real-data-summary.md#private-package) |
| 7 | [Mobile workflows and private mockup reference](07-ui-ux.md) |
| 8 | [Domain model and database design](08-domain-model.md) |
| 9 | [Migration, preservation and interim notes](09-migration-and-preservation.md) |
| 10 | [Proposed implementation priorities and acceptance scenarios](10-roadmap.md) |
| 11 | [Decision log](11-decision-log.md) |
