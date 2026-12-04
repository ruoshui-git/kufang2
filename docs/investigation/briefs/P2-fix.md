# P2-F: Revise the prototype contract and design docs per P2R, D-015…D-017

**Role:** domain designer (author of the draft). Follow `/home/ruoshui/code/kufang2/AGENTS.md`. Don't commit.

## Inputs
`docs/investigation/reviews/P2R.md` (14 findings + P3 phasing), `docs/project/REVIEW_FINDINGS.md` (P2R section: every row is Accepted with a stated resolution), **binding decisions D-015, D-016, D-017** in `docs/project/DECISIONS.md`.

## Owned files
`docs/project/CONTRACTS.draft.md`, `docs/investigation/G-domain-model.md`, `docs/investigation/G-invariants.md`, `docs/investigation/G-testing-strategy.md`, plus new `docs/project/contract/schema.sql` (the canonical DDL extracted from the contract, loadable as-is) and `docs/project/contract/probes.sql` (constraint probes, allowed and denied, self-checking).

## Do
1. Resolve every P2R finding exactly as dispositioned; where the resolution says "contract revision", make the concrete change and cite the finding ID inline.
2. Restructure the contract around the accepted phasing: **P3a** (engine + oracle), **P3b** (security/operational seam + shared Inertia client), **P3c** (benchmarks at 2 vCPU/3 GiB primary, 1.5 GiB stress; decisive recovery experiment). Each phase gets its own scope list, gate (INV/ADV IDs), and deliverables.
3. Remove the agent import API everywhere except the commissioning room-replacement command (D-016: per-room, effective at upload time, before/after evidence only).
4. Remove recovery codes and web password reset; add CLI factor reset; WebAuthn out of gates (D-017).
5. Add the custody-recovery operation (D-017) to model, invariants, schema, API and ADV mapping (extend ADV-11 / add ADV-31, ADV-32 for found-while-on-loan and found-after-loss).
6. Remove ambiguity that would let two implementations differ (P2R-07): canonicalization, error precedence, pagination cursor format, decimal/timestamp wire formats — give exact examples.
7. Mark the contract header `Version 1.0-rc` and add a changelog section listing each change with its finding/decision ID.
8. Load `schema.sql` and run `probes.sql` on `postgres:18.7-bookworm` (container `kufang2-p2f-pg`, ≤1 GiB, removed after); report counts.
Final message: changelog summary, probe counts, anything you could not resolve (as CONTRACT ISSUE).
