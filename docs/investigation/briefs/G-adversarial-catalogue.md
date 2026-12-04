# Task G-ADV: adversarial test catalogue for the inventory engine (implementation-independent)

**Role:** adversarial test designer. Follow `/home/ruoshui/code/kufang2/AGENTS.md` (public repo). Don't commit. **You must not rely on any v2 implementation or schema** — none exists yet, deliberately. Write tests as scenarios against the *domain*, so they can later be bound to any implementation (PHP or Rust).

## Inputs (read)
`docs/investigation/B-requirements.md`, `B-domain-critique.md`, `C-domain-research.md` (esp. candidate invariants and edge cases), `A-existing-audit.md` (current safeguards and their tests), `ROOT-NOTES.md`, decisions D-001…D-009. Mine the existing app's adversarial tests for ideas (`temple_inventory/tests/test_adversarial.py` and others) but write the catalogue from first principles.

## Owned output
`docs/investigation/G-adversarial-catalogue.md`.

## Produce
1. **Invariant list** (candidate, numbered `INV-NN`) stated precisely and implementation-neutrally: e.g. Σ ledger deltas per (item, location, lot) = balance; no negative physical balance unless an approved rule allows; one serialized asset in exactly one location and at most one open loan; transfers atomic; idempotent submission per request key; posted events immutable, corrections only by linked compensation; count observations distinct from adjustments; blank ≠ zero; authorization enforced server-side for every read/write/file; effective vs recorded time ordering; backdating vs latest count rule; decimal scale per unit.
2. **Adversarial scenarios** `ADV-NN`, each: preconditions, interleaving/steps (with explicit concurrency points for two or more sessions), expected outcome (allowed or rejected, final balances), invariants exercised, test level (DB integration / HTTP / property-based / concurrency / recovery / security), and why a naive implementation fails it. Cover at least: double-submit and retry after timeout with unknown commit outcome; racing issues draining the same stock; transfer where destination is disabled mid-flight; deadlock-prone lock orders (A→B vs B→A transfers); count racing a movement; backdated receipt before a count; reversal of an event that later events depend on; partial loan return + damaged + lost on one line; lending the same serial twice concurrently; serial found in a count at a different location; expired lot issue; unit conversion rounding; very large receipt (1,000 lines); import replay; crash between DB commit and file write; restore from backup then replay; authorization bypass via IDs of another temple, via file URLs, via export endpoints, via stale session after role removal.
3. **Property-based / model-based testing design:** a reference model (pure in-memory state machine) and random command generators; which invariants are checked after every step; shrinking strategy; saved seeds. Name candidate libraries for PHP (e.g. Eris / PhpQuickCheck / custom) and Rust (proptest, proptest-state-machine) with versions verified from registries.
4. **Concurrency harness design:** how to force interleavings deterministically against real PostgreSQL (two connections, advisory-lock barriers or pg_sleep hooks), what to measure.
5. Mark which scenarios need owner decisions (link questionnaire item numbers in `OWNER-QUESTIONNAIRE.md`).

Final message: counts (invariants, scenarios per level), the 10 scenarios most likely to break a naive implementation, and open questions.
