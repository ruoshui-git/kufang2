#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

repo=$PWD
reports=$repo/scratch/p3a-gate
mkdir -p "$reports"
export P3A_HTTP_PORT=8340 P3A_DB_PORT=8341 KUFANG_P3A_TEST_HOOKS=1

run() {
    local status=0
    printf '+'
    printf ' %q' "$@"
    printf '\n'
    "$@" || status=$?
    printf 'exit %s\n' "$status"
    return "$status"
}

builder=kufang2-p3a-gate-builder
build_images() (
    local container_created=false builder_created=false
    # ShellCheck does not trace the nested EXIT trap.
    # shellcheck disable=SC2317
    cleanup_builder() {
        if "$builder_created"; then docker buildx rm "$builder"; fi
        if "$container_created"; then docker rm -fv "$builder"; fi
    }
    trap cleanup_builder EXIT
    run docker run -d --name "$builder" --memory=768m --memory-swap=768m --cpus=1 \
        --privileged moby/buildkit:v0.27.1
    container_created=true
    run docker buildx create --name "$builder" --driver remote "docker-container://$builder"
    builder_created=true
    while (( $# )); do
        run /usr/bin/time -f 'image-build wall=%e sec' docker buildx build --builder "$builder" \
            --progress=plain --load --target "$1" --tag "$2" .
        shift 2
    done
)

count_digest() {
    local expected=30ca1e34774c376007778ec590efb48ba49a63b5a0e8774605e8193ecaf642ec
    local actual
    actual=$(docker exec "$1" psql -XAt -v ON_ERROR_STOP=1 -U "$2" -d kufang -c \
        "SELECT review_digest FROM kufang.count_session WHERE id='00000000-0000-4000-8000-000000000007'")
    printf '%s\n' "$actual"
    [[ "$actual" == "$expected" ]]
}

case "${1:-}" in
    php)
        cd prototypes/laravel-php
        trap 'run ./run down' EXIT
        build_images app kufang2-p3a-s1-app
        run docker compose up --wait --no-build
        run env P3A_TEST_SEED_DSN=postgresql://fixture_owner@127.0.0.1:8341/kufang \
            P3A_TEST_READ_DSN=postgresql://oracle_reader@127.0.0.1:8341/kufang \
            uv run --locked --project ../shared python -m unittest discover -s ../shared/tests -v
        run ./run test
        run ./run test
        run ./run probes
        run ./run lint
        run ./run static
        run ./run format
        run ./run audit
        run docker compose exec -T app composer licenses --format=json
        run ./run down
        run docker compose up --wait --no-build
        run ./run contract --engine 'Laravel PHP 13.45.0' --report-dir "$reports/php"
        run count_digest kufang2-p3a-s1-db oracle_reader
        ;;
    rust)
        cd prototypes/laravel-rust
        cleanup_rust() { run ./scripts/run.sh down; }
        trap cleanup_rust EXIT
        build_images toolchain kufang2-p3a-s2-toolchain runtime kufang2-p3a-s2-runtime \
            test-client kufang2-p3a-s2-tests
        rust=(docker compose run --rm --no-deps --name kufang2-p3a-s2-compile toolchain)
        run "${rust[@]}" /usr/bin/time -v cargo build --locked
        run "${rust[@]}" /usr/bin/time -v cargo test --locked
        run ./scripts/run.sh lint
        run docker compose up -d --wait --no-build db app
        run docker compose exec -T db psql -X -v ON_ERROR_STOP=1 -U p3a_owner -d kufang <tests/seed.sql
        run docker compose run --rm --no-deps --pull never --name kufang2-p3a-s2-tests tests
        run docker compose exec -T db psql -X -v ON_ERROR_STOP=1 -U p3a_owner -d kufang <tests/reconcile.sql
        run ./scripts/run.sh probes
        run docker compose down --remove-orphans
        run docker volume rm kufang2-p3a-s2-pg
        run docker compose up -d --wait --no-build db app
        run ./scripts/run.sh contract --engine 'Laravel Rust 0.2.0' --report-dir "$reports/rust"
        run count_digest kufang2-p3a-s2-db p3a_reader
        run docker compose exec -T db psql -X -v ON_ERROR_STOP=1 -U p3a_reader -d kufang <tests/reconcile.sql
        run "${rust[@]}" cargo tree --locked --target x86_64-unknown-linux-gnu -e normal,build -i libsqlite3-sys
        ;;
    django)
        cd prototypes/django
        trap 'run ./scripts/stack.sh down' EXIT
        run uv sync --locked
        run uv lock --check
        run uv run --locked ruff check p3a_django scripts tests
        run uv run --locked ruff format --check p3a_django scripts tests
        run uv run --locked mypy p3a_django scripts tests
        run uv run --locked python -m unittest -v tests.test_wire
        run ./scripts/audit.sh
        run ./scripts/stack.sh measure
        run ./scripts/stack.sh up
        run ./scripts/stack.sh contract --engine 'Django 5.2.20' --report-dir "$reports/django"
        run count_digest kufang2-p3a-s3-db p3a_reader
        run ./scripts/stack.sh reconcile
        ;;
    *)
        printf 'Usage: %s {php|rust|django}\n' "$0" >&2
        exit 2
        ;;
esac
