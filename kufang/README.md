# Kufang

Kufang is a Laravel 13 application for temple inventory, asset management and equipment lending.
The [implementation plan](../docs/investigation/16-implementation-plan.md) defines its scope.

Use PHP 8.5 and Composer in Docker. Copy `.env.example` to `.env` if no local environment file
exists. The foundation test runs with `composer test` using an ephemeral app key and no database. Use `pnpm install --frozen-lockfile`, `pnpm build`, `pnpm check` and `pnpm lint`
for the frontend. The local Vite server uses `127.0.0.1:8341`.
