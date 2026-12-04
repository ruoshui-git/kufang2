# Kufang v2 investigation plan

Owner request (2026-12-04): a comprehensive architectural investigation and clean-slate rewrite plan.
Workstreams A–I and the 16 deliverables below come from that request. **Production implementation authorized by D-046 (2026-12-04).** Disposable prototypes and
benchmarks are authorized.

Decision priorities (owner): 1 data integrity/correctness, 2 maintainability, 3 UX, 4 dev productivity,
5 performance/infrastructure efficiency, 6 realistic extensibility.

## Phases

| Phase | Content | Shape | Exit gate |
|---|---|---|---|
| P1 Research | A audit + contribution matrix; B requirements + domain critique + Capture; C domain research; D backend tech; F frontend research + UI inventory; H+I infra & migration | 6 parallel research delegates (one account each), shared checkout, disjoint files | Root reads every report, spot-verifies key claims, records findings |
| P1R Challenge | Independent reviewers challenge A/B (lost functionality) and D (stack verdict) | Fresh delegates, other accounts | Findings dispositioned in `REVIEW_FINDINGS.md` |
| P2 Domain model | G: alternative domain models, invariants, ledger design; adversarial test catalogue written independently of any implementation | Root synthesizes + 2 delegates (designer, adversarial tester) | Frozen prototype contract `CONTRACTS.md` (schema, operations, invariants, benchmark workload) |
| P3 Prototypes | E: Laravel PHP vs Laravel Rust (and any credible alternative from D) on PostgreSQL, same contract; adversarial + property + concurrency tests; benchmarks incl. ERPNext baseline. F: 2 UI prototypes (Vue + strongest library; one alternative) tested at desktop/mobile | Codex Sol orchestrator on `integration/p3-prototypes`, worktree workers; ≤3 heavy at once | Root reruns tests and benchmarks, browser check |
| P3c (dropped, D-045) | Its checks move to M6 on the real app | — | — |
| P4 Synthesis | Deliverables 1–16, ADRs, phased implementation plan, decisions for owner | Root writes; independent reviewer challenges the recommendation | Owner delegated approval to root (D-046); plan in `16-implementation-plan.md` |
| Build M1–M6 | Production app `kufang/` per `16-implementation-plan.md` | Codex Sol orchestrator per milestone; independent reviewers | Root verification + review per milestone; hand-off to owner |

## Deliverable map (owner's list → file)

| # | Deliverable | File |
|---|---|---|
| 1 | Executive summary + preliminary recommendation | `00-executive-summary.md` (P4) |
| 2 | Existing architecture + dependency audit | `A-existing-audit.md` |
| 3 | ERPNext/Frappe contribution matrix | `A-contribution-matrix.md` |
| 4 | Recovered requirements inventory | `B-requirements.md` |
| 5 | Domain research + feature comparison | `C-domain-research.md`, `C-feature-matrix.md` |
| 6 | Backend technology comparison | `D-backend-tech.md` |
| 7 | Prototype results + reproducible benchmarks | `E-prototypes-benchmarks.md` + `/prototypes` (P3) |
| 8 | Frontend component replacement matrix | `F-frontend-research.md`, `F-component-matrix.md` |
| 9 | UI prototype evaluation | `F-ui-prototypes.md` (P3) |
| 10 | Proposed architecture + domain model | `G-domain-model.md` (P2) |
| 11 | Business rules + invariants | `G-invariants.md` (P2) |
| 12 | Testing + verification strategy | `G-testing-strategy.md` (P2) |
| 13 | Infrastructure + deployment | `H-infrastructure.md` |
| 14 | Migration + cutover options | `I-migration.md` |
| 15 | Risks, open questions, ADRs | `docs/project/DECISIONS.md` (ADRs as proposed D-entries), `15-risks.md` (P4) |
| 16 | Phased implementation plan | `16-implementation-plan.md` (P4) |

Domain first-principles redesign is cross-cutting: B critiques the current model, C supplies external
patterns, G proposes alternatives with operational examples.
