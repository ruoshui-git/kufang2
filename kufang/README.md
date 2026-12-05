# Kufang

Kufang is a Laravel 13 application for temple inventory, asset management and equipment lending.
The [implementation plan](../docs/investigation/16-implementation-plan.md) defines its scope.

## Local development

Run these commands from the repository root. PHP 8.5, Composer and PostgreSQL 18 run in Docker.
The default `dev` stack uses disposable credentials and binds the app to loopback port 8320.
The test commands use synthetic fixtures.

```sh
kufang/run up
kufang/run test
kufang/run check
kufang/run down
```

`kufang/run down` removes the disposable stack and its volumes. Use `P3A_HTTP_PORT` and
`P3A_DB_PORT` to choose unused local ports, and `KUFANG_STACK` to name an isolated stack.
Both test profiles require launcher-generated credentials and use the `-disposable` Compose
project suffix, with dedicated PostgreSQL and media volumes. A disposable run of the
`production` profile uses `-disposable-prod`.
The launcher checks the Compose owner and disposable label on existing volumes.
Volumes that lack the expected labels require operator review before reuse.
`kufang/run verify-ingress` also uses `KUFANG_PROXY_PORT` and `KUFANG_TLS_PROXY_PORT`,
which default to the app port plus two and three.

## Milestone gate

```sh
scripts/m-gate.sh
```

The gate builds and verifies `dev`, `production-test` and `production` in local disposable stacks.
It prints the report directory and releases its Docker resources on exit. To verify one profile,
pass its name to `scripts/m-gate.sh`. See the [M1 addendum](../docs/project/contracts/M1.md)
for the API and expected verification results.
