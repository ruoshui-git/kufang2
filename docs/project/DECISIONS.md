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

## D-004: kufang2 is a public GitHub repository (2026-12-04)
- `github.com/ruoshui-git/kufang2`, public, for free GitHub Actions minutes. Supersedes the "local only" part of D-003.
- Consequence: strict publication rules in `AGENTS.md` — no secrets, no personal data, no production dumps or row-level production data; root scans every commit before pushing.
- **Approved by:** owner.

## D-005: Use both production data and dev sample data (2026-12-04)
- Production copies come only from existing backups or read-only access via the owner's established tooling, run by root; never written to production. Stored outside the repo (`/home/ruoshui/code/kufang2-data/`, git-ignored location outside the tree) and restored only into disposable `kufang2-proddata-*` containers bound to localhost.
- Dev sample data (`development.localhost`, staging seed) is used for volume/synthetic scenarios.
- **Approved by:** owner.

## D-006: The owner is the sole user, designer and developer (2026-12-04)
- Day-to-day there is one operator; a supervisor occasionally views. Workflow study and requirement questions go to the owner directly (questionnaire after the requirements inventory).
- Implication for design: optimize for a single expert operator now; keep multi-user roles and multi-temple scope as realistic future needs, not as heavy present-day machinery.
- **Approved by:** owner.
