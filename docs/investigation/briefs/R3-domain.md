# R3: Workstream C — Inventory and asset domain research

Follow `_common.md` in this folder first.

## Owned files
`docs/investigation/C-domain-research.md`, `docs/investigation/C-feature-matrix.md`, `docs/investigation/C-glossary.md`.

## Goal
A durable domain knowledge base learned from established systems — without adopting them as dependencies, and without proposing features merely because others have them.

## Do
1. Study how these systems model and solve the problems: ERPNext (you have its source locally: `.../frappe-bench/apps/erpnext`), Odoo (Inventory: quants, stock.move, locations incl. virtual locations, lots/serials, inventory adjustments, routes), Snipe-IT (assets, checkout/checkin, asset models, accessories/consumables/components, audit), InvenTree (stock items, locations, parts, tracking history, serial/batch, stocktake), Sortly (mobile-first, folders, QR/labels), GLPI (asset lifecycle), and others if relevant (e.g. Cheqroom/equipment lending, library circulation systems, museum collection management such as CollectiveAccess/Spectrum standard — temples hold costumes and artefacts). Prefer primary sources: official docs, source code, data model docs. Record versions.
2. For each meaningful feature or pattern: problem solved | how each system approaches it | does our organization have this problem (evidence from the existing app/docs at the reference paths, or Assumption) | verdict: implement now / design-for-later / defer / reject | data-model and business-rule implications. Cover at least: ledger vs. quant/balance models, virtual/transit locations, double-entry stock moves, lots/batches/expiry & FEFO, serialized assets vs. quantity stock vs. "kits"/bundles, asset lifecycle states, check-out/check-in & reservations, custody vs. location vs. ownership, condition tracking, maintenance/repair, disposal/write-off, cycle counts vs. full stocktakes and freezing, adjustment reasons, unit-of-measure conversion, item variants (sizes for costumes), consigned/borrowed-in items, donations provenance, labels/barcodes/QR schemes, multi-site/multi-org, audit trails, approvals, effective date vs. recorded date and backdating, reversal vs. cancellation, negative stock policy, valuation (do we need it?).
3. **Unknown-unknowns section:** features we may not yet know we need (as serial tracking once was), each argued from our evidence, with a cheap "design-for-later" hook if appropriate.
4. `C-feature-matrix.md`: comparison matrix systems × features (with verdict column for Kufang v2).
5. Business rules, invariants and edge cases learned (e.g. Odoo's reserved quantities, InvenTree's stock item merging/splitting, Snipe-IT's checkout-to-location vs. user) as a list with source citations — input for root's invariants design.
6. `C-glossary.md`: a concise bilingual (English/Chinese) domain glossary suited to temple inventory.
