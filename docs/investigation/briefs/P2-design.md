# P2-D: Domain model, invariants, testing strategy and draft prototype contract

**Role:** domain designer. Follow `/home/ruoshui/code/kufang2/AGENTS.md` (public repo: no personal data). Don't commit; root reviews, an independent reviewer challenges, and root freezes the contract.

## Read first (all of it)
- Decisions: `docs/project/DECISIONS.md` **D-001…D-014 are binding** (esp. D-009 multi-user, D-010 technical baseline, D-011 domain answers, D-012 scope, D-013 stable framework for production, D-014 hosting/migration).
- Evidence: `docs/investigation/A-*.md`, `B-*.md`, `C-*.md`, `G-adversarial-catalogue.md`, `ROOT-NOTES.md` (RN-01…RN-06), `reviews/P1R-1.md`, `reviews/P1R-2.md`, `docs/project/REVIEW_FINDINGS.md` (every "Accepted" resolution is a requirement on your design).
- Reference: existing app and `kufang-uploads` docs (read-only; paths in AGENTS.md) — especially `kufang-uploads/docs/app-model.md`, `package-format.md`, `workflow.md` because D-012/D-014 make the **agent import API** the population and intake path.

## Owned output files
`docs/investigation/G-domain-model.md`, `docs/investigation/G-invariants.md`, `docs/investigation/G-testing-strategy.md`, `docs/project/CONTRACTS.draft.md`.

## 1. `G-domain-model.md` — first-principles domain model
- For each entity/relationship: the real-world thing it represents; why. Cover items (catalog, units, conversions, variants/sizes if needed, aliases/old codes per D-014), places (temple → area → room → shelf; storable vs grouping; retirement), quantity holdings (item × place × lot), lots/batches with expiry (and expiry precision/uncertainty per B), individually tracked units (serial/asset tag + manufacturer serial), sets lent as one unit with a hook for later breakdown (D-011), condition (damaged/needs repair) vs location vs custody vs loan obligation (B critique: separate them; D-011: one owner, no off-site repair custody now), borrowers (members), loans and line-level settlement (return/damaged/lost), stock events and their lines, count sessions (observations vs adjustments, blank ≠ zero, per-room commissioning phase), corrections/reversals (linked compensation, never in-place edit), approvals (second approver for configured accounts/capabilities), capabilities/permissions (flexible per account; scoped by place), attachments/photos (attachment identity vs stored bytes, P1R1-10), audit, request/idempotency receipts, outbox, import batches (agent API, reviewed packages, replay = zero writes), donor reference and optional declared value (D-011).
- Present **2–3 alternative models** for the core (e.g. A: event ledger + projected balances per holding with custody as a place type; B: event ledger + separate custody/condition state dimensions on holdings; C: Odoo-like quant/move with virtual locations), each with concrete operational walkthroughs: a donation receipt with mixed expiry lots; a set lent to a member, partially returned, one piece damaged; a count that finds an extra unit and misses a serial; a transfer between temples; a backdated receipt that would cross a count (rejected → dated correction); a commissioning room replacement then go-live; an agent import replay. State tradeoffs and what future features (labels, kits breakdown, reservations, in-transit, multi-owner) get easier/harder. Recommend one.
- Name concepts the current app conflates and those it separates unnecessarily, mapping v1 → v2.
- Time model: instant (`timestamptz`) vs effective time vs business date in America/New_York; deterministic event order; DST handling (P1R1-05).
- Quantity model: exact numeric scale per unit, conversion freezing, rejection of unrepresentable quantities (P1R1-07, RN-02).
- Mutability table: what stays editable after posting (notes? attachments? metadata) and how it is audited (P1R1-16).
- Module boundaries for a modular monolith (keep it small; no plugin systems) and where business logic lives independent of HTTP/UI.

## 2. `G-invariants.md`
Final numbered invariants `INV-NN`, merging C's candidates, G-ADV's INV-01…20, P1R-1 accepted findings and D-011 rules. For each: precise statement; enforcement layer(s) (PostgreSQL constraint/exclusion/trigger, transactional service with lock order, authorization policy, test-only check); the G-ADV scenarios that exercise it; and the reconciliation query that independently verifies it on a live DB. State the global lock-ordering rule.

## 3. `G-testing-strategy.md`
Unit vs PostgreSQL integration vs concurrency harness vs model-based property tests vs HTTP/authorization matrix vs browser vs recovery/crash tests; what runs in CI (GitHub Actions on this public repo) vs nightly; fixtures (synthetic generator at production scale per RN-03 and 10×/100× growth); how each G-ADV scenario maps to a level; mutation testing or fault injection where it adds value. Keep it proportional.

## 4. `docs/project/CONTRACTS.draft.md` — the prototype contract (to be frozen by root)
Everything two independent implementations (Laravel PHP 13 and Laravel Rust 0.2.0) need to be comparable:
- PostgreSQL 18.7 DDL for the prototype subset (tables, keys, constraints, indexes, exclusion constraints) — the **same schema** for both stacks.
- Command/API surface for the prototype scope (JSON over HTTP; plus Inertia pages only for the shared UI flows): item create/edit; receipt; issue; atomic transfer; balance query; filtered + paginated holdings/browse query; lot tracking with expiry; individually tracked units; loan checkout + settlement (return/damaged/lost); count session with confirmation (+ one commissioning room replacement); correction/reversal; idempotent request keys bound to canonical input (P1R1-15); login with password + optional TOTP (D-007; passkeys optional, not in prototype gate unless cheap); capability-based authorization with place scope and one approval-required capability; agent import endpoint (reviewed package, replay = zero writes); transactional outbox with one idempotent handler (e.g. thumbnail or report). Exact request/response shapes and error codes.
- Seed/fixture spec: deterministic synthetic generator parameters at 1× (≈ production RN-03 shape), 10×, 100×.
- Acceptance: which INV/ADV must pass; how results are reported.
- Benchmark workload (P1R2-07, D-009): steady mix; mixed peak (≥4 users, 2 imports, 2 reports, photo-upload burst, backup overlap); envelope = 2 vCPU / ≈1.5 GiB for the whole v2 stack (RN-06) plus an unconstrained run; metrics (p50/p95/p99, throughput, errors, lock waits, query counts, RSS, CPU, connection counts, build/test times).
- Decisive experiment (P1R2-09): crash across a release boundary with outbox + file + replay.
- Explicit out-of-scope list.

Ask in your final report about anything that needs an owner or root decision; don't guess on those. Final message: summary of the recommended model, the top tradeoffs, invariants count, open questions.
