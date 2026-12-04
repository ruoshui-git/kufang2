#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

compose() { docker compose "$@"; }
rust() { compose run --rm --no-deps --name kufang2-p3a-s2-compile toolchain "$@"; }
owner() { compose exec -T db "$@" -U p3a_owner; }
sql() { owner psql --no-psqlrc -v ON_ERROR_STOP=1 -d "$1"; }

build() {
    compose build toolchain app
    rust cargo build --locked
}

stack() {
    compose build tests
    sql kufang < tests/seed.sql
    compose run --rm --no-deps --name kufang2-p3a-s2-tests tests
    sql kufang < tests/reconcile.sql
}

task=${1:-}
if [[ -n "$task" ]]; then shift; fi
case "$task" in
    build) build ;;
    up) build; compose up -d --wait db app ;;
    unit) rust cargo test --locked ;;
    stack) stack ;;
    test) rust cargo test --locked; stack ;;
    lint) rust cargo clippy --locked --all-targets -- -D warnings; rust cargo fmt --check ;;
    format) rust cargo fmt ;;
    audit) rust sh -ec 'cargo install --locked cargo-audit --version 0.22.1; cargo audit' ;;
    timings) rust bash scripts/timings.sh ;;
    probes)
        owner createdb probe_contract
        trap 'owner dropdb probe_contract' EXIT
        cat ../../docs/project/contract/schema.sql ../../docs/project/contract/probes.sql | sql probe_contract
        ;;
    contract)
        cd ../..
        "${UV:-uv}" run --locked --project prototypes/shared python -m p3a contract \
            --base-url "${BASE_URL:-http://127.0.0.1:${P3A_HTTP_PORT:-8320}}" \
            --read-dsn "${READ_DSN:-postgresql://p3a_reader@127.0.0.1:${P3A_DB_PORT:-8321}/kufang}" \
            --seed-dsn "${SEED_DSN:-postgresql://p3a_owner@127.0.0.1:${P3A_DB_PORT:-8321}/kufang}" "$@"
        ;;
    down) compose down --volumes --remove-orphans ;;
    *)
        printf '%s\n' 'Usage: scripts/run.sh {build|up|unit|stack|test|lint|format|audit|timings|probes|contract|down}' >&2
        exit 2
        ;;
esac
