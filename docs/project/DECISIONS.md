# Decision Log

Each entry records the decision, the reason, the rejected alternatives and who approved it (owner or root). Supersede an entry with a new one instead of editing it. Proposed architecture decisions awaiting the owner are marked **Proposed**.

## D-001: Orchestration topology (2026-12-04)
- **Topology:** Root (Claude) plans, verifies and merges. Multi-slice milestones go to a Codex Sol orchestrator, which runs worktree workers on `t3/*` branches and integrates on `integration/<milestone>`. Fresh delegates on a different account review independently. Research tasks go directly from root to read-only/doc-writing delegates in the shared checkout.
- **Approved by:** owner ("Use tiered-delegation for this task and future tasks").

## D-002: Investigation scope and guardrails (2026-12-04)
- Investigation only: research, audits, disposable prototypes and benchmarks. No Kufang v2 production implementation until the owner approves architecture and plan. No production/staging/VPS changes; existing app and Docker stack are read-only.
- **Approved by:** owner (request §3).

## D-003: Investigation lives in a new local repo `kufang2` (2026-12-04)
- Git repo at the T3 project root, `main` local only. No GitHub remote yet (creating one is outward-facing; ask the owner).
- **Approved by:** root.
