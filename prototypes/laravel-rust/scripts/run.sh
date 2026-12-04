#!/usr/bin/env bash
set -euo pipefail
if [[ "${P3B_PROFILE:-dev}" == production && -v KUFANG_P3A_TEST_HOOKS ]]; then
    case "${1:-}" in
        up|reset|worker-once|password-reset|account-disable|account-enable)
            printf '%s\n' 'production refuses KUFANG_P3A_TEST_HOOKS' >&2
            exit 2
            ;;
    esac
fi
if [[ -n "${P3B_CLIENT_DIST:-}" && "${1:-}" != down ]]; then
    P3B_CLIENT_DIST="$(realpath -e "$P3B_CLIENT_DIST")"
    export P3B_CLIENT_DIST
fi
cd "$(dirname "${BASH_SOURCE[0]}")/.."

builder=kufang2-p3b-s2
profile_args=()
case "${P3B_PROFILE:-dev}" in
    dev) export P3B_TARGET=debug P3B_APP_ENV=local ;;
    production-test|production)
        export P3B_TARGET=release P3B_APP_ENV=production
        profile_args=(--release)
        ;;
    *) printf '%s\n' 'P3B_PROFILE must be dev, production-test or production' >&2; exit 2 ;;
esac

export P3B_PROFILE="${P3B_PROFILE:-dev}"
if [[ "$P3B_PROFILE" == production-test ]]; then
    export KUFANG_P3A_TEST_HOOKS=1
fi

export KUFANG_PUBLIC_ORIGIN="${KUFANG_PUBLIC_ORIGIN:-http://127.0.0.1:${P3A_HTTP_PORT:-8320}}"
compose_files=(-f compose.yaml)
if [[ -n "${P3B_CLIENT_DIST:-}" && "${1:-}" != down ]]; then
    compose_files+=(-f compose.client.yaml)
fi

compose() { docker compose "${compose_files[@]}" "$@"; }
rust() {
    image toolchain toolchain
    compose run --rm --no-deps --name kufang2-p3b-s2-compile toolchain "$@"
}
owner() { compose exec -T db "$@" -U p3a_owner; }
sql() { owner psql --no-psqlrc -v ON_ERROR_STOP=1 -d "$1"; }

image() {
    if ! docker image inspect "kufang2-p3b-s2-$2" >/dev/null 2>&1; then
        if ! docker buildx inspect "$builder" >/dev/null 2>&1; then
            docker buildx create --name "$builder" --driver docker-container \
                --driver-opt memory=2800m,memory-swap=2800m,cpu-period=100000,cpu-quota=200000 >/dev/null
        fi
        docker buildx build --builder "$builder" --target "$1" --load -t "kufang2-p3b-s2-$2" .
    fi
}

build() {
    image runtime runtime
    rust cargo build --locked "${profile_args[@]}"
}

stack() {
    image test-client tests
    if [[ "$P3B_PROFILE" != production ]]; then
        sql kufang < tests/seed.sql
        compose run --rm --no-deps --name kufang2-p3b-s2-tests tests
        sql kufang < tests/reconcile.sql
    fi
    sql kufang < tests/seed.sql
    compose run --rm --no-deps --name kufang2-p3b-s2-tests tests python -u p3b_r1.py
    sql kufang < tests/reconcile.sql
    sql kufang < tests/seed.sql
    compose run --rm --no-deps --name kufang2-p3b-s2-tests tests python -u p3b_r2.py
    sql kufang < tests/reconcile.sql
}

test_hooks() {
    [[ "$P3B_PROFILE" != production && "${KUFANG_P3A_TEST_HOOKS:-0}" == 1 ]] || {
        printf '%s\n' 'This command requires KUFANG_P3A_TEST_HOOKS=1' >&2
        exit 2
    }
}

licenses() {
    rust cargo metadata --locked --filter-platform x86_64-unknown-linux-gnu --format-version 1 \
        | python3 scripts/licenses.py
}

task=${1:-}
if [[ -n "$task" ]]; then shift; fi
case "$task" in
    build) build ;;
    up)
        build
        compose up -d --wait --no-build db
        compose up -d --wait --no-build --no-deps --force-recreate app
        ;;
    reset)
        compose rm --stop --force app db
        docker volume rm kufang2-p3b-s2-pg kufang2-p3b-s2-media
        compose up -d --wait --no-build db app
        ;;
    unit) rust cargo test --locked "${profile_args[@]}" ;;
    stack) stack ;;
    test) rust cargo test --locked "${profile_args[@]}"; stack ;;
    check|lint)
        rust cargo fmt --check
        rust cargo clippy --locked "${profile_args[@]}" --all-targets -- -D warnings
        ;;
    format) rust cargo fmt ;;
    licenses) licenses ;;
    audit)
        licenses
        # Cargo installs into the container's private cache.
        # shellcheck disable=SC2016
        rust sh -ec '
            export PATH="$CARGO_HOME/bin:$PATH"
            command -v cargo-audit >/dev/null || cargo install --locked cargo-audit --version 0.22.1
            if cargo audit; then
                exit 0
            fi
            sqlite=$(cargo tree --locked --target x86_64-unknown-linux-gnu -e normal,build -i libsqlite3-sys)
            if [ -n "$sqlite" ]; then
                exit 1
            fi
            printf "%s\n" "The compiled PostgreSQL graph excludes libsqlite3-sys. Rechecking with RUSTSEC-2026-0459 classified outside that graph."
            cargo audit --ignore RUSTSEC-2026-0459
        '
        ;;
    timings) rust bash scripts/timings.sh "${profile_args[@]}" ;;
    probes)
        owner createdb probe_contract
        trap 'owner dropdb probe_contract' EXIT
        cat ../../docs/project/contract/schema.sql ../../docs/project/contract/probes.sql | sql probe_contract
        ;;
    contract)
        export P3B_ENGINE_RUN="${P3B_ENGINE_RUN:-$PWD/scripts/run.sh}"
        cd ../..
        "${UV:-uv}" run --locked --project prototypes/shared python -m p3a contract \
            --base-url "${BASE_URL:-http://127.0.0.1:${P3A_HTTP_PORT:-8320}}" \
            --read-dsn "${READ_DSN:-postgresql://p3a_reader@127.0.0.1:${P3A_DB_PORT:-8321}/kufang}" \
            --seed-dsn "${SEED_DSN:-postgresql://p3a_owner@127.0.0.1:${P3A_DB_PORT:-8321}/kufang}" "$@"
        ;;
    worker-once)
        [[ $# == 1 && $1 =~ ^[1-9][0-9]*$ ]] || exit 2
        image runtime runtime
        compose run -T --rm --no-deps --name "kufang2-p3b-s2-worker-$1-$$" \
            -e KUFANG_WORKER_URL=postgres://p3a_worker@db/kufang \
            -e KUFANG_QUEUE_URL=postgres://p3b_queue@db/kufang \
            -e P3B_WORKER_CLOCK -e P3B_WORKER_FAULT -e P3B_WORKER_GATE_BEFORE_PUBLISH \
            -e P3B_WORKER_GATE_AFTER_COMMIT app worker-once "$1"
        ;;
    password-reset|account-disable|account-enable)
        image runtime runtime
        compose run --rm --no-deps --name "kufang2-p3b-s2-operator-$$" \
            -e "KUFANG_OPERATOR_URL=${KUFANG_OPERATOR_URL:-postgres://p3b_operator@db/kufang}" \
            -e P3B_RESET_GATE_BEFORE_COMMIT app "$task" "$@"
        ;;
    test-media)
        test_hooks
        [[ $# == 2 && $2 =~ ^[0-9a-f]{64}$ ]] || exit 2
        case "$1" in
            read) compose exec -T app cat "/media/$2" ;;
            remove) compose exec -T app rm -- "/media/$2" ;;
            restore)
                # The container shell expands its own positional parameter.
                # shellcheck disable=SC2016
                compose exec -T app sh -ec 'umask 077; cat > "$1"; sync "$1" /media' sh "/media/$2"
                ;;
            *) exit 2 ;;
        esac
        ;;
    down)
        compose down --volumes --remove-orphans
        if docker buildx inspect "$builder" >/dev/null 2>&1; then
            docker buildx rm "$builder"
        fi
        ;;
    *)
        printf '%s\n' 'Usage: scripts/run.sh {build|up|reset|unit|stack|test|check|format|audit|licenses|timings|probes|contract|worker-once|password-reset|account-disable|account-enable|test-media|down}' >&2
        exit 2
        ;;
esac
