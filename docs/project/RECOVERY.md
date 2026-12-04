# Recovery procedure (replacement root agent)

1. **Read** `docs/project/PROJECT_STATE.md`, `TASK_LEDGER.md`, `DECISIONS.md` and `ENVIRONMENT.md`, plus the requirements and plan.
2. **Reconcile with reality:**
   - Run `git fetch --all`, then compare `main`, `integration/*` and `t3/*` with the ledger.
   - Run `git worktree list` in each checkout. Real paths are in `ENVIRONMENT.local.md`.
   - In T3, run `t3_environment_links` (relink if expired) and `orchestrator_capabilities`. Run `task_status` for every ledger row marked `Running`.
3. **For an interrupted delegate,** inspect its branch for committed work. Then either re-delegate the remainder with a fresh brief or cancel it. Never assume uncommitted worktree changes are complete.
4. **Update** `PROJECT_STATE.md` and the ledger before resuming work.

<!-- Project-specific recovery steps, e.g. restarting a linked environment's T3 server, and things never to do. -->
