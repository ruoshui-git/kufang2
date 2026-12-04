#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

repo=$PWD
client=$repo/prototypes/client
case "${1:-all}" in
    all) engines=(php rust) ;;
    php|rust) engines=("$1") ;;
    *) engines=() ;;
esac
case "${2:-all}" in
    all) profiles=(dev production-test production) ;;
    dev|production-test|production) profiles=("$2") ;;
    *) profiles=() ;;
esac
if (( $# > 2 || ${#engines[@]} == 0 || ${#profiles[@]} == 0 )); then
    printf 'Usage: %s [all|php|rust] [all|dev|production-test|production]\n' "$0" >&2
    exit 2
fi

lock_dir=$(git rev-parse --path-format=absolute --git-common-dir)
exec {gate_lock}>"$lock_dir/kufang2-p3b-gate.lock"
if ! flock -n "$gate_lock"; then
    printf 'A P3b integration gate is already running.\n' >&2
    exit 1
fi
stack_prefix() {
    case "$1" in
        php) printf '%s' kufang2-p3b-s1 ;;
        rust) printf '%s' '(kufang2-p3b-s2|buildx_buildkit_kufang2-p3b-s2[0-9]+)' ;;
    esac
}
containers=$(docker ps -a --format '{{.Names}}')
volumes=$(docker volume ls --format '{{.Name}}')
for engine in "${engines[@]}"; do
    prefix=$(stack_prefix "$engine")
    if [[ "$containers $volumes" =~ (^|[[:space:]])$prefix([-_[:space:]]|$) ]]; then
        printf 'Docker resources for the selected %s stack already exist.\n' "$engine" >&2
        exit 1
    fi
done

reports=${P3B_GATE_REPORTS:-$repo/scratch/p3b-gate}
mkdir -p -- "$reports"
reports=$(mktemp -d -- "$(realpath -- "$reports")/run.XXXXXXXX")
printf 'Reports for %s are in %s\n' "$(git rev-parse HEAD)" "$reports"

run() {
    local status=0
    {
        printf '+'
        printf ' %q' "$@"
        printf '\n'
    } | tee -a "$log"
    "$@" 2>&1 | tee -a "$log" || status=$?
    printf 'exit %s\n' "$status" | tee -a "$log"
    return "$status"
}

timed() {
    local name=$1
    shift
    run /usr/bin/time -f "$name wall=%e sec launcher-peak-rss=%M KiB" "$@"
}

log=$reports/client.log
printf 'P3b client %s\n' "$(git rev-parse HEAD)" >"$log"
failed=0
run pnpm --dir "$client" install --frozen-lockfile
run pnpm --dir "$client" run check || failed=1
run pnpm --dir "$client" run audit || failed=1
run pnpm --dir "$client" run licenses --json || failed=1
timed client-build pnpm --dir "$client" run build
run pnpm --dir "$client" exec playwright install chromium
run sha256sum "$client/pnpm-lock.yaml" "$client/dist/version.txt" \
    docs/project/CONTRACTS.md docs/project/contract/schema.sql docs/project/contract/probes.sql

export P3B_CLIENT_DIST=$client/dist
export P3A_HTTP_PORT=8340 P3A_DB_PORT=8341

run_engine() (
    local engine=$1 profile=$2 seed_role read_role engine_label dependency_lock
    local out=$reports/$engine/$profile
    local status=0
    export P3B_PROFILE=$profile
    case "$engine" in
        php)
            export P3B_ENGINE_RUN=$repo/prototypes/laravel-php/run
            seed_role=fixture_owner
            read_role=oracle_reader
            engine_label='Laravel PHP 13'
            dependency_lock=$repo/prototypes/laravel-php/composer.lock
            ;;
        rust)
            export P3B_ENGINE_RUN=$repo/prototypes/laravel-rust/scripts/run.sh
            seed_role=p3a_owner
            read_role=p3a_reader
            engine_label='Laravel Rust 0.2.0'
            dependency_lock=$repo/prototypes/laravel-rust/Cargo.lock
            ;;
    esac
    export BASE_URL=http://127.0.0.1:$P3A_HTTP_PORT
    export SEED_DSN=postgresql://$seed_role@127.0.0.1:$P3A_DB_PORT/kufang
    export READ_DSN=postgresql://$read_role@127.0.0.1:$P3A_DB_PORT/kufang

    mkdir -p -- "$out" || return
    log=$out/gate.log
    printf 'P3b %s %s at %s\n' "$engine" "$profile" "$(git rev-parse HEAD)" >"$log" || return
    cleanup() {
        local exit_status=$1
        run "$P3B_ENGINE_RUN" down || exit_status=1
        printf 'gate exit %s\n' "$exit_status" | tee -a "$log"
        exit "$exit_status"
    }
    trap 'cleanup "$?"' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM

    run sha256sum "$dependency_lock" || status=1
    if [[ "$profile" == production ]]; then
        unset KUFANG_P3A_TEST_HOOKS
        run uv run --locked --project prototypes/shared python -m p3a production-smoke refusal \
            --stack-prefix "$(stack_prefix "$engine")" || return
        timed stack-up "$P3B_ENGINE_RUN" up || return
        timed production-http-smoke uv run --locked --project prototypes/shared python -m p3a production-smoke http \
            --base-url "$BASE_URL" --read-dsn "$READ_DSN" --seed-dsn "$SEED_DSN" || status=1
        return "$status"
    fi

    export KUFANG_P3A_TEST_HOOKS=1
    timed stack-up "$P3B_ENGINE_RUN" up || return
    timed engine-tests "$P3B_ENGINE_RUN" test || status=1
    run "$P3B_ENGINE_RUN" check || status=1
    run "$P3B_ENGINE_RUN" audit || status=1
    run "$P3B_ENGINE_RUN" probes || status=1
    if ! grep -Eq '^[[:space:]]*87[[:space:]]*[|][[:space:]]*87[[:space:]]*[|][[:space:]]*0[[:space:]]*[|]' "$log"; then
        printf 'Missing the 87/87 canonical probe summary.\n' | tee -a "$log" >&2
        status=1
    fi
    # The shared PostgreSQL tests require a fresh canonical-schema database.
    timed reset-for-shared-tests "$P3B_ENGINE_RUN" reset || return
    run env P3A_TEST_READ_DSN="$READ_DSN" P3A_TEST_SEED_DSN="$SEED_DSN" \
        uv run --locked --project prototypes/shared python -m unittest discover -s prototypes/shared/tests -v \
        || status=1

    timed reset-for-contract "$P3B_ENGINE_RUN" reset || return
    timed functional-runner "$P3B_ENGINE_RUN" contract --phase p3b --engine "$engine_label" \
        --report-dir "$out/contract" || status=1

    timed reset-for-browser "$P3B_ENGINE_RUN" reset || return
    run env P3B_BROWSER_URL="$BASE_URL" P3B_BROWSER_SEED_DSN="$SEED_DSN" \
        P3B_BROWSER_REPORT_DIR="$out/browser" pnpm --dir "$client" run test:browser || status=1
    return "$status"
)

for engine in "${engines[@]}"; do
    for profile in "${profiles[@]}"; do
        run_engine "$engine" "$profile" || failed=1
    done
done
log=$reports/recovery.log
timed physical-recovery-smoke prototypes/shared/p3b-pitr-smoke.sh || failed=1
printf 'Gate reports are in %s\n' "$reports"
exit "$failed"
