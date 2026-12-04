# Independent review P2R: domain model, invariants and draft prototype contract

**Role:** independent reviewer. Follow `/home/ruoshui/code/kufang2/AGENTS.md` (public repo). **Don't edit** anything except your owned output. Don't commit. Disposable containers `kufang2-p2r-*` (≤1 GiB, removed after) and scratch `scratch/p2r/` are allowed.

## Under review
`docs/investigation/G-domain-model.md` (recommends Model B: physical ledger + condition + separate loan obligations), `G-invariants.md` (26 INV), `G-testing-strategy.md`, `docs/project/CONTRACTS.draft.md` (~600 lines: schema, rules, HTTP API, seeds, acceptance, benchmark, decisive recovery experiment). Governing: decisions D-001…D-014 (binding), `docs/project/REQUIREMENTS.md`, `REVIEW_FINDINGS.md`, `G-adversarial-catalogue.md`, `ROOT-NOTES.md`.

## Look for
1. **Model choice:** is B right for our real workflows (D-011)? Walk 3 scenarios yourself through B and through A; find a case where B produces a wrong or unexplainable balance (e.g. serial moving between room and loan, damaged return then repair then count, loss of a set, count finding a unit that is recorded as on loan).
2. **Invariant completeness and enforceability:** any invariant that cannot actually be enforced as written (race windows, missing lock in the global order, trigger vs app-layer gaps); any G-ADV scenario not truly covered; any requirement in REQUIREMENTS.md R1 with no invariant/test.
3. **Schema:** load the DDL on `postgres:18.7-bookworm` yourself; try to violate each constraint the contract claims the DB enforces; check indexes for the stated queries (holdings browse with filters/pagination at 100× scale — generate synthetic rows and `EXPLAIN ANALYZE`), numeric scales, timestamptz usage, FK `ON DELETE` behavior.
4. **Implementability and proportionality:** can two independent teams build this contract in Laravel PHP 13 *and* Laravel Rust 0.2.0 in reasonable effort? Identify over-specification that adds cost without deciding anything (P3 exists to compare stacks and prove correctness, not to build the product). Propose a **phasing of P3** (e.g. P3a core engine + invariant/ADV suite; P3b auth/approval/import/outbox/files; P3c benchmarks + decisive recovery experiment) with what to cut if time runs short.
5. **Ambiguities** two implementers would resolve differently (error precedence, digest canonicalization, decimal formats, ordering, pagination cursors). Each one breaks comparability.
6. **Contradictions** with D-011–D-014 or REQUIREMENTS.md.

## Output
`docs/investigation/reviews/P2R.md`: findings `P2R-NN` with severity, evidence (file:line, SQL + output), consequence, suggested fix. Then your proposed P3 phasing and cut list. Verdict: freeze as-is / freeze after listed fixes / redesign. Final message: summary.
