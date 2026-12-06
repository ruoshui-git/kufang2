# Recovery procedure (replacement root agent)

1. **Read** `docs/project/PROJECT_STATE.md`, `TASK_LEDGER.md`, `DECISIONS.md` and `ENVIRONMENT.md`, plus the requirements and plan.
2. **Reconcile with reality:**
   - Run `git fetch --all`, then compare `main`, `integration/*` and `t3/*` with the ledger.
   - Run `git worktree list` in each checkout. Real paths are in `ENVIRONMENT.local.md`.
   - In T3, run `t3_environment_links` (relink if expired) and `orchestrator_capabilities`. Run `task_status` for every ledger row marked `Running`.
3. **For an interrupted delegate,** inspect its branch for committed work. Then either re-delegate the remainder with a fresh brief or cancel it. Never assume uncommitted worktree changes are complete.
4. **Update** `PROJECT_STATE.md` and the ledger before resuming work.

## Project-specific
- **Root runs on the Windows host** (since 2026-12-06), in the Windows T3 environment, and drives WSL through the linked WSL environment and `wsl.exe`. A root inside WSL can't survive a WSL restart. The old WSL root thread ("Kufang v2 Rewrite Architecture") is retired: never resume it, and stop it if a T3 restart wakes it, so there is only one root.
- **T3 WSL server:** `~/.local/bin/t3-wsl-up` (idempotent; transient user unit `t3-serve`, port 3774, log `~/.t3/wsl-up.log`). From Windows, start it detached so it keeps the distro alive: `Start-Process wsl.exe -ArgumentList '-d','Ubuntu','--','/home/ruoshui/.local/bin/t3-wsl-up','--hold' -WindowStyle Hidden`.
- **Running WSL commands from Windows:** write a script into the root's scratchpad and run `wsl.exe -d Ubuntu -- bash /mnt/c/...script.sh`. From Git Bash, prefix `MSYS_NO_PATHCONV=1`, or the path gets rewritten. Files in the repo can be read and edited through `\\wsl.localhost\Ubuntu\home\ruoshui\code\kufang2`.
- The staging SSH key is passphrase-protected; its agent runs as the WSL user unit `kufang-ssh-agent` at `~/.ssh/agent.sock` (set `SSH_AUTH_SOCK`). After a WSL restart, ask the owner for the passphrase (`request_secret`, file delivery) and reload it.
- **Never** run `wsl --shutdown` or restart WSL without the owner's go-ahead: it hosts the ERPNext dev stack and other projects.
