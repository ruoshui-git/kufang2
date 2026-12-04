# Orchestration protocol

This file covers how work is split and handed back. `AGENTS.md` rules apply to everyone.

## Roles
- **Root** (Claude): owns the plan, decisions, contracts, final verification, merges to `main` and every change to shared environments. Root briefs you and reviews your output.
- **Orchestrator** (Codex Sol, one per milestone): splits the milestone into slices, runs workers, integrates them and reports to root.
- **Worker** (Codex): implements one slice.
- **Reviewer** (Codex, fresh): reviews independently and changes no code.

## Orchestrator duties
1. **Read first:** the brief, `AGENTS.md`, `PROJECT_STATE.md`, the contracts and the relevant decisions.
2. **Split into slices that don't share files.**
   - Write shared groundwork (migrations, shared types, helpers) first, either yourself or as a phase-0 worker.
   - Then start the parallel slices from that commit.
3. **Start each worker** with `delegate_task`, `isolation: "worktree"`, using the accounts and models root allowed in the brief.
   - Give each worker a self-contained brief: its slice, files it owns, files it must not touch, acceptance tests, its port block, and the report format below.
   - Run no more concurrent heavy workers than the brief allows.
4. **Don't poll.** Wait for worker notifications.
   - Answer worker questions within the contracts.
   - If a question needs a contract or decision change, **stop that thread of work and escalate** to root as a `CONTRACT ISSUE`. Don't decide it yourself.
5. **Integrate on `integration/<milestone>`.**
   - Merge each worker branch and resolve conflicts.
   - Run the full gate (lint, format, types, all tests, browser tests, contract probes, dependency audit, publication scan).
   - Push.
6. **Report to root** in the format below. Don't merge to `main`, and don't touch shared environments such as the host, VMs, firewall, the running demo or secrets.
7. **Leave worktrees** for root to remove after merging. Stop every server you started.

## Worker duties
- Stay inside your slice. If you need a change outside it, ask the orchestrator.
- Write tests for both allowed and denied cases, run your suites, then commit and push your `t3/*` branch.
- Report in the format below.

## Branches
- `main`: only root fast-forwards it.
- `integration/<milestone>`: the orchestrator's integration branch.
- `t3/<slice>`: one per worker or fix task.

## Report format (orchestrators and workers)
1. **Outcome:** done, partial or blocked, with branch and head SHA.
2. **What changed,** by area, with the requirement IDs covered.
3. **Commands run** with exact pass/fail counts (tests and assertions), on each OS.
4. **Not verified,** and why.
5. **Questions,** labeled `CONTRACT ISSUE` or `DECISION NEEDED`.
6. **Task IDs** of every worker spawned, with account and model.
