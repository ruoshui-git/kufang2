# Root-verified cross-cutting findings (inputs to P2)

Findings root verified itself while reviewing P1 reports. Each records the command basis.

## RN-01: ERPNext reconciliation rows are not deltas (2026-12-04)
- **Verified.** In `development.localhost`, 124 of 161 active Stock Reconciliation ledger rows have `actual_qty = 0`. Summing active `actual_qty` per item/location disagrees with `tabBin.actual_qty` at 117 item/locations (108 of them involve Stock Reconciliation), while the latest `qty_after_transaction` agrees everywhere (R6, `I-migration.md`). In the pre-furniture production copy (no reconciliations) there are 0 disagreements.
- **Implication (Recommendation).** In v2, every posted event, counts included, writes signed quantity deltas, so balances = Σ deltas is an enforceable, testable invariant. Count sessions store observed quantities separately from the resulting adjustment deltas. Migration must not derive history by summing ERPNext `actual_qty`.

## RN-02: Batch allocations vs Bins disagree in dev (resolved 2026-12-04)
- **Verified (R6).** 18 of 144 batch item/location pairs disagree in dev.
- **Verified (R1, `A-existing-audit.md` § Ledger/batch consistency).** 15 are a query artifact (empty batch keys on serial-only bundle rows). 3 are a real ERPNext precision gap: the running balance is rounded to 2 decimals while the lot allocation keeps finer scale (one seeded fractional receipt).
- **Verified (root, production copy 20261204T081537Z).** No Bin or bundle quantity has more than 2 decimals, so production is not exposed today.
- **Implication (Recommendation).** v2 uses one authoritative quantity scale for movements, balances and lot allocations (DB `numeric` with a fixed scale per unit), enforced by constraints; migration checks use a non-empty lot predicate and compare lot and serial identities separately.

## RN-03: Current production shape (2026-12-04)
- **Verified** (local restore of production backup 20261204T081537Z; aggregates only): 559 items (551 counted in 个/Nos, 8 by weight in lb/Pound), 112 locations (61 groups), 733 balances (655 positive, 6 fractional), 655 ledger rows — all opening Stock Reconciliations dated 2026-11-09…11-27, 654 of them zero-delta anchors; latest running balance matches every Bin. 4 batch-tracked items / 6 batches, 0 serials, 2,992 file records, 4 enabled system users. No transactions yet beyond the initial count.
- **Pre-furniture copy 20261111T135618Z:** 138 items, 202 ledger rows (2025-09-23…2026-10-31), 29 locations, loans/returns to one borrower; its data was superseded by the 2026-11-11 reinstall.
- **Implication.** Production volume is tiny; benchmarks must use synthetic growth datasets (dev sample scale and 10–100× beyond). Migration of production is essentially opening balances + catalog + photos + (possibly) the old costume loans.

## RN-04: Valuation is unused in production (2026-12-04)
- **Verified** (production copy 20261204T081537Z): 0 of 655 ledger rows have a nonzero valuation rate; 0 GL entries; 0 Repost Item Valuation records. R1's "valuation is exercised" applies to the dev seed only.
- **Implication (Recommendation).** v2 tracks quantities only; at most an optional declared value per item/receipt, no costing engine or GL. Removes ERPNext's repost/valuation machinery entirely.

## RN-05: Rust build memory on this host (2026-12-04)
- **Verified (P1R2-04).** Building the Laravel Rust 0.2.0 full database test binary under a 1 GiB container cap was OOM-killed (signal 9). P3 Rust workers need ≥2–3 GiB build headroom on a 6 GB WSL host shared with ERPNext: at most one Rust build at a time, shared `CARGO_TARGET_DIR`/sccache, and no concurrent browser suite. Dev-loop resource cost is a measured P3 criterion.

## RN-06: v2 hosting envelope on the staging/sample server (2026-12-04)
- **Verified** (read-only `nproc`, `free -m`, `df -h`, `docker stats --no-stream` on the staging/sample host): 2 vCPU, 3.8 GiB RAM, 4 GiB swap with ~1.4 GiB already in use, 17 GB disk free. Running: shared Traefik edge (~34 MiB), ERPNext **staging** stack (~1.1 GiB: backend ~540 MiB, MariaDB ~280 MiB, workers/scheduler/websocket/redis), ERPNext **sample** stack (~0.57 GiB). Idle load ~0.2.
- **Implication.** Per D-014 v2 replaces the sample stack. v2's whole stack (app, worker, scheduler, PostgreSQL) must fit ≈ **1.5 GiB RAM** and share 2 vCPU with staging ERPNext and the edge. P3 benchmarks use this envelope as the primary resource cap (plus an unconstrained run for headroom). This strongly rewards a lean runtime and a small PostgreSQL config; it is a measured criterion, not a decision.

## RN-07: Envelope revised after D-015 (2026-12-04)
- With staging (and optionally everything) removable, v2 may use ~3.5 GiB of the 3.8 GiB server. Primary benchmark cap: 2 vCPU / 3 GiB for the whole v2 stack; keep 2 vCPU / 1.5 GiB as a stress variant. Supersedes the 1.5 GiB primary cap in RN-06.
