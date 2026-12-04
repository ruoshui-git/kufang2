# R6: Workstreams H + I — Infrastructure/deployment and data migration/cutover

Follow `_common.md` in this folder first.

## Owned files
`docs/investigation/H-infrastructure.md`, `docs/investigation/I-migration.md`.

## Goal
A lightweight self-hosted deployment design for v2 and a migration strategy that keeps meaningful data but not ERPNext schema baggage.

## Do — H
1. Document the **current** deployment from the existing app's `deploy/` (Containerfile, stack, edge/Traefik, host, dns, versions.env, backups to B2, staging/sample/production promotion, CI in `.github/`), its resource footprint and operational lessons. Do not contact any host; read files only. Don't copy secrets or real hostnames/IPs into your doc (use placeholders).
2. Propose the v2 deployment for a small VPS with Docker Compose + Traefik: modular monolith; app server options (php-fpm+nginx vs FrankenPHP/Octane for Laravel PHP; single binary for Laravel Rust — leave the stack choice open, cover both); queue worker + scheduler; PostgreSQL version and tuning for small RAM; database-backed queue/cache/session vs Redis (justify); file storage (local volume vs S3-compatible e.g. B2/MinIO/Garage), image optimisation & thumbnails (on upload vs on demand, libvips); backups (pgBackRest / wal-g / pg_dump + restic) with point-in-time recovery, automated **restore verification**; logging/monitoring/health checks; security hardening; dependency updates (Renovate/Dependabot); dev/staging/prod separation; estimated RAM/CPU budget per container.
3. **Coexistence**: can v2 run beside the current ERPNext install on the same VPS during development and migration without compromising production stability (memory headroom, ports/routers in Traefik, separate DBs, resource limits)? Also WSL2 dev requirements when 3+ agents run in parallel (PostgreSQL per worktree vs shared with per-worker databases, container memory caps).

## Do — I
1. Inventory the data that exists (dev DB as proxy; aggregates only): items, item groups, warehouses/locations tree, bins/quantities, batches + expiry, serials, SLEs/stock entries by type and date span, reconciliations, outstanding loans (how loans are represented today — find it in the code: loan warehouses? borrower metadata?), activities/projects/people, files/images (count, total size, where stored, private/public), users/roles/User Permissions, item codes and any printed labels/barcodes (which identifiers are physically printed and must survive).
2. Compare strategies: (a) full historical migration of every movement; (b) verified opening balances at cutover + read-only historical archive (export or kept ERPNext read-only); (c) hybrid (opening balances + selected history, e.g. open loans and last N months). For each: what is lost, effort, risk, verification method.
3. Design repeatable migration rehearsals: extraction (from MariaDB / Frappe REST / backups), transform to a neutral intermediate format, load, **verification report** (per item/location/batch quantity reconciliation, loan counts, file checksums), idempotency, rollback, freeze window, cutover checklist, post-cutover parallel-run/read-only period. Note that the target schema is not yet designed: specify the intermediate format at the level of real-world entities.
4. Risks: identifier changes breaking printed labels, timezones (site tz America/New_York), UOM conversions, cancelled/amended documents, backdated entries, private files.
