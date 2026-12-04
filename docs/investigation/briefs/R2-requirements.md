# R2: Workstream B — Recover requirements and challenge the domain model

Follow `_common.md` in this folder first.

## Owned files
`docs/investigation/B-requirements.md`, `docs/investigation/B-domain-critique.md`, `docs/investigation/B-capture.md`.

## Goal
A complete, ID'd requirements inventory recovered from the existing app, plus a first-principles critique of how it models reality, plus a recommendation on Kufang Capture.

## Do
1. `B-requirements.md`: mine `docs/acceptance-matrices.md`, `docs/feature-overview.zh-CN.md`, `docs/rollout-progress.md`, `UI_UX_DECISIONS.md`, `DESIGN_SYSTEM.md`, `notes/`, the PDF/zip seed artifacts' names (don't extract personal data), source code, tests (test names are requirements), and **git history** (`git log --format='%h %s%n%b'` — fixes reveal real-world edge cases; reverted/retired proposals reveal obsolete ideas). Give each requirement an ID (`REQ-<AREA>-NN`) and classify: original intent | implemented | partial | known deficiency | ERPNext-specific workaround | potentially obsolete | new opportunity. Each with evidence. Areas at least: catalog/item groups, locations/multi-temple, receipts/donations, distributions/issues, transfers, lending/returns, damaged/lost/repair/disposal, adjustments, physical counting/initial count, expiry/batches, serialized assets, barcode/labels/printing, images/attachments, reports/exports (Chinese), imports, people/borrowers/projects/activities, roles & permissions, notifications, drafts/autosave/offline, mobile UX, audit history.
2. Mark which workflows users rely on and should stay unchanged vs. which should be reconsidered, with reasons.
3. `B-domain-critique.md`: for each major entity/workflow answer: what real object/relationship/state/event is represented; does the implementation represent it accurately; which choices came from ERPNext conventions (e.g. loans/damage modelled as warehouses, activity as metadata, counts as Stock Reconciliation, hidden direct leaf warehouses); how you would model it today. Explicitly analyse conflations among physical location, organizational ownership (which temple owns it), condition, availability, custody, loans, asset identity, quantity — and unnecessary separations that could be consolidated. Give concrete operational examples (e.g. a costume lent to another temple for an event, returned damaged, repaired; a donated box of mixed consumables with expiry dates; a counting session that finds extra items). Provide 2–3 alternative model sketches with tradeoffs. These are inputs for root's P2 design, not final.
4. `B-capture.md`: what Kufang Capture does (`/home/ruoshui/code/kufang-capture` docs/spec.md, code, export format), how its data relates to Kufang (e.g. the initial-count/opening flow in the existing app), sync model, and options: stay independent / become a v2 module / be replaced by v2 offline capture. Recommendation with tradeoffs.
4. Study the actual temple workflows evidenced by data (aggregate SQL on the dev DB: how operations are actually used, typical document sizes, item counts per location, batch/expiry usage, loan durations) and by docs. Aggregates only, no names.

## Not in scope
External systems research (R3), technology choice (R4/R5).
