# Environment and orchestration preflight

Recorded 2026-12-04 by root. Host-specific values are placeholders; real values are in the git-ignored `ENVIRONMENT.local.md`.

## Host
| Item | Value |
|---|---|
| OS, CPU, RAM, free disk | WSL2 Ubuntu (kernel 6.18), 8 CPUs, 6 GB RAM + 8 GB swap, ~830 GB free |
| Toolchains | node 26.13, pnpm 12.18, uv 0.13.7, python 3.12, gh 2.45, Docker. **Missing on host:** php, composer, cargo/rustc, go, psql → use containers |
| Other workloads (must not disturb) | ERPNext dev stack `temple_inventory_wsl-*` (frappe/web/worker, mariadb 11.8, 2× redis), Frappe v16.51.0, ERPNext v16.50.0; T3 server |
| Reserved ports | 8000, 8080 (ERPNext dev), 3774 (T3), 5173; workers use `8300 + 10 × n` on 127.0.0.1 |

## T3 orchestration
- **Environments:** this WSL environment (`<T3_WSL_ENV_ID>`); Windows desktop linked (`<T3_WIN_ENV_ID>`, expires 2026-12-31).
- **Project:** `kufang2` (`<T3_PROJECT_ID>`).
- **Accounts and models:** `codex`, `codex_ws1`..`codex_ws5` all offer `gpt-6.2-sol` and `gpt-6-luna` (confirmed with `orchestrator_capabilities` 2026-12-04). Fast tier `serviceTier: "priority"`.
- **Topology smoke:** not yet run (first orchestrator in P3).

## Gates
| Gate | Command | Where |
|---|---|---|
| Docs | root review | — |
| Prototype tests/benchmarks | defined in `CONTRACTS.md` (P2) | containers |
