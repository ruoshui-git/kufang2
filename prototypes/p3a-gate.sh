#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

repo=$PWD
engine=${1:-}
case "$engine" in
    php|rust|django) ;;
    *)
        printf 'Usage: %s {php|rust|django}\n' "$0" >&2
        exit 2
        ;;
esac

running=$(docker ps --format '{{.Names}}')
if [[ "$running" =~ (^|[[:space:]])kufang2-p3a-(gate|s) ]]; then
    printf 'A P3a builder or stack is already running.\n' >&2
    exit 1
fi

reports=${P3A_GATE_REPORTS:-$repo/scratch/p3a-gate}
mkdir -p "$reports/$engine"
reports=$(realpath "$reports")
command_log=$reports/$engine/gate.log
printf 'P3a %s gate at %s\n' "$engine" "$(git rev-parse HEAD)" >"$command_log"
export P3A_HTTP_PORT=8340 P3A_DB_PORT=8341 KUFANG_P3A_TEST_HOOKS=1

retain_summaries() {
    awk -v repo="$repo" -v summary_log="$command_log" '
        { print; fflush(); gsub(/\033\[[0-9;]*m/, "") }
        /^[[:space:]]*total[[:space:]]*\|.*passed.*failed.*allowed.*denied.*assertions/ ||
        /^[[:space:]]*[0-9]+[[:space:]]*\|[[:space:]]*[0-9]+[[:space:]]*\|[[:space:]]*[0-9]+[[:space:]]*\|[[:space:]]*[0-9]+[[:space:]]*\|[[:space:]]*[0-9]+[[:space:]]*\|[[:space:]]*[0-9]+[[:space:]]*$/ ||
        /^[[:space:]]*Tests:.*assertions/ || /^Ran [0-9]+ tests? in / ||
        /^(OK|FAILED( \(.*\))?)$/ || /^test result: / || /^stack (groups|wall_seconds)=/ ||
        /^(image-build|docker-build|test|shared-runner) wall=/ || /max-process-rss=[0-9]+ KiB/ ||
        /^[[:space:]]*(User time|System time|Elapsed \(wall clock\) time|Maximum resident set size)/ ||
        /^\{"command":.*"wallSeconds":.*"peakRssKiBByContainer":/ ||
        /^\{"passed":.*"reconciliationFailures":/ {
            line = $0
            sub(/[[:space:]]+$/, "", line)
            safe = ""
            while (start = index(line, repo)) {
                safe = safe substr(line, 1, start - 1) "<repo>"
                line = substr(line, start + length(repo))
            }
            print safe line >> summary_log
            fflush(summary_log)
        }
    '
}

run() {
    local status=0 argument
    printf '+'
    printf ' %q' "$@"
    printf '\n'
    {
        printf 'cwd .%s\n+' "${PWD#"$repo"}"
        for argument in "$@"; do
            printf ' %q' "${argument//"$repo"/<repo>}"
        done
        printf '\n'
    } >>"$command_log"
    "$@" 2>&1 | retain_summaries || status=$?
    printf 'exit %s\n' "$status" | tee -a "$command_log"
    return "$status"
}

finish() {
    local status=$? cleanup_status=0
    run "$@" || cleanup_status=$?
    if (( status == 0 )); then status=$cleanup_status; fi
    printf 'gate exit %s\n' "$status" | tee -a "$command_log"
    exit "$status"
}

builder=kufang2-p3a-gate-builder
build_images() (
    local container_created=false builder_created=false
    # ShellCheck does not trace the nested EXIT trap.
    # shellcheck disable=SC2317
    cleanup_builder() {
        local status=$? cleanup_status=0
        if "$builder_created"; then run docker buildx rm "$builder" || cleanup_status=$?; fi
        if "$container_created"; then run docker rm -fv "$builder" || cleanup_status=$?; fi
        if (( status == 0 )); then status=$cleanup_status; fi
        exit "$status"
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

rust_sql() {
    local input=$1
    docker compose exec -T db psql -X -v ON_ERROR_STOP=1 -U "$2" -d kufang <"$input"
}

case "$engine" in
    php)
        cd prototypes/laravel-php
        trap 'finish ./run down' EXIT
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
        run /usr/bin/time -f 'shared-runner wall=%e sec' ./run contract --engine 'Laravel PHP 13.45.0' --report-dir "$reports/php"
        run count_digest kufang2-p3a-s1-db oracle_reader
        ;;
    rust)
        cd prototypes/laravel-rust
        trap 'finish ./scripts/run.sh down' EXIT
        build_images toolchain kufang2-p3a-s2-toolchain runtime kufang2-p3a-s2-runtime \
            test-client kufang2-p3a-s2-tests
        rust=(docker compose run --rm --no-deps --name kufang2-p3a-s2-compile toolchain)
        run "${rust[@]}" /usr/bin/time -v cargo build --locked
        run "${rust[@]}" /usr/bin/time -v cargo test --locked
        run ./scripts/run.sh lint
        run docker compose up -d --wait --no-build db app
        run rust_sql tests/seed.sql p3a_owner
        run docker compose run --rm --no-deps --pull never --name kufang2-p3a-s2-tests tests
        run rust_sql tests/reconcile.sql p3a_owner
        run ./scripts/run.sh probes
        run docker compose down --remove-orphans
        run docker volume rm kufang2-p3a-s2-pg
        run docker compose up -d --wait --no-build db app
        run /usr/bin/time -f 'shared-runner wall=%e sec' ./scripts/run.sh contract --engine 'Laravel Rust 0.2.0' --report-dir "$reports/rust"
        run count_digest kufang2-p3a-s2-db p3a_reader
        run rust_sql tests/reconcile.sql p3a_reader
        run "${rust[@]}" cargo tree --locked --target x86_64-unknown-linux-gnu -e normal,build -i libsqlite3-sys
        ;;
    django)
        cd prototypes/django
        trap 'finish ./scripts/stack.sh down' EXIT
        run uv sync --locked
        run uv lock --check
        run uv run --locked ruff check p3a_django scripts tests
        run uv run --locked ruff format --check p3a_django scripts tests
        run uv run --locked mypy p3a_django scripts tests
        run uv run --locked python -m unittest -v tests.test_wire
        run ./scripts/audit.sh
        run ./scripts/stack.sh measure
        run ./scripts/stack.sh up
        run /usr/bin/time -f 'shared-runner wall=%e sec' ./scripts/stack.sh contract --engine 'Django 5.2.20' --report-dir "$reports/django"
        run count_digest kufang2-p3a-s3-db p3a_reader
        run ./scripts/stack.sh reconcile
        ;;
esac
