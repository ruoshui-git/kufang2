# Root-verified cross-cutting findings (inputs to P2)

Findings root verified itself while reviewing P1 reports. Each records the command basis.

## RN-01: ERPNext reconciliation rows are not deltas (2026-12-04)
- **Verified.** In `development.localhost`, 124 of 161 active Stock Reconciliation ledger rows have `actual_qty = 0`. Summing active `actual_qty` per item/location disagrees with `tabBin.actual_qty` at 117 item/locations (108 of them involve Stock Reconciliation), while the latest `qty_after_transaction` agrees everywhere (R6, `I-migration.md`). In the pre-furniture production copy (no reconciliations) there are 0 disagreements.
- **Implication (Recommendation).** In v2, every posted event, counts included, writes signed quantity deltas, so balances = Σ deltas is an enforceable, testable invariant. Count sessions store observed quantities separately from the resulting adjustment deltas. Migration must not derive history by summing ERPNext `actual_qty`.

## RN-02: Batch allocations vs Bins disagree in dev (open)
- **Verified (R6).** 18 of 144 batch item/location pairs disagree (15 nonzero allocation vs zero Bin). Cause under investigation by R1. Must be explained before any migration that carries batch quantities; an unexplained discrepancy in the final source snapshot blocks cutover.
