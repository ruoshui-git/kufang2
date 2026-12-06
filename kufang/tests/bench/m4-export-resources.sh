#!/usr/bin/env bash
# Run after KUFANG_STACK=kufang2-m4-g2 P3A_HTTP_PORT=8320 ./kufang/run up
# The disposable fixture database is reseeded for each format.
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../.."
stack=${KUFANG_STACK:-kufang2-m4-g2}
project=$stack-disposable
image=${KUFANG_M4_BENCH_IMAGE:-$stack-app:dev}
port=${P3A_HTTP_PORT:-8320}
[[ $stack == kufang2-m4-g2-* || $stack == kufang2-m4-g2 ]]
((port >= 8320 && port <= 8329))
awk '/MemAvailable/ { print; exit ($2 < 1048576) }' /proc/meminfo
if (($# == 0)); then set -- csv xlsx; fi

set -a
# shellcheck source=/dev/null
source "${XDG_CACHE_HOME:-$HOME/.cache}/kufang/m1/$project/credentials"
set +a
export APP_KEY=$KUFANG_APP_KEY DB_PASSWORD=$KUFANG_WORKER_DB_PASSWORD
export KUFANG_CURSOR_KEY_HEX
media=$project"_media:/var/lib/kufang/private"
mounts=()
if [[ ${KUFANG_M4_BENCH_WORKTREE:-0} == 1 ]]; then
    mounts+=(-v "$PWD/kufang/app/Domain:/app/app/Domain:ro")
fi
fixture() {
    local step=$1
    shift
    docker run --rm --name "$stack-bench-$step" --cpus=.75 --memory=384m --memory-swap=384m \
        --network "container:$project-app-1" --user www-data --pull=never --entrypoint php \
        -v "$media" -v "$PWD/kufang/tests:/app/tests:ro" -e DB_HOST=db -e DB_DATABASE=kufang \
        -e KUFANG_FIXTURE_DB_PASSWORD -e "KUFANG_TEST_BASE_URL=http://127.0.0.1:$port" \
        "$stack-app:dev" "$@"
}

for format in "$@"; do
    case "$format" in csv) rows=50000 ;; xlsx) rows=5000 ;; *) exit 2 ;; esac
    queued=$(fixture "queue-$format" tests/bench/m4-export-resources.php queue "$format")
    read -r id job admission <<< "$queued"
    before=$(fixture "before-$format" -r 'echo hash("sha256", serialize(glob("/var/lib/kufang/private/.exports/staging/*")));')
    printf '%s expected_rows=%s admission_seconds=%s\n' "$format" "$rows" "$admission"

    metrics=$(docker run --rm --name "$stack-bench-worker-$format" --network "$project"_default \
        --cpus=.25 --memory=160m --memory-swap=160m --read-only --cap-drop=ALL \
        --security-opt=no-new-privileges --pull=never --user www-data \
        --tmpfs /tmp:rw,size=32m,mode=1777 -v "$media" "${mounts[@]}" \
        -e APP_KEY -e DB_PASSWORD -e KUFANG_CURSOR_KEY_HEX -e DB_HOST=db -e DB_DATABASE=kufang \
        -e DB_USERNAME=kufang_worker_runtime -e APP_ENV=production -e LOG_CHANNEL=stderr \
        --entrypoint sh "$image" -ec '
            printf "cgroup memory.max="; cat /sys/fs/cgroup/memory.max
            status=0
            /usr/bin/time -f "wall_seconds=%e process_rss_kib=%M" php -r '\''
                register_shutdown_function(static fn () => fprintf(STDERR, "php_peak_bytes=%d\n", memory_get_peak_usage(true)));
                require "artisan";
            '\'' -- kufang:worker-once "$1" || status=$?
            printf "cgroup_peak_bytes="; cat /sys/fs/cgroup/memory.peak
            cat /sys/fs/cgroup/memory.events
            exit "$status"
        ' sh "$job" 2>&1) || { printf '%s\n' "$metrics"; exit 1; }
    printf '%s\n' "$metrics"
    grep -qx 'cgroup memory.max=167772160' <<< "$metrics"
    grep -qx 'oom_kill 0' <<< "$metrics"
    peak=$(awk -F= '/^cgroup_peak_bytes=/ { print $2 }' <<< "$metrics")
    [[ $peak =~ ^[0-9]+$ ]]

    outcome=$(fixture "verify-$format" tests/bench/m4-export-resources.php verify "$id" "$rows" "$before")
    printf '%s\n' "$outcome"
    if [[ $outcome == status=ready* ]] && ((peak > 120 * 1024 * 1024)); then
        echo 'Ready export exceeded the D-071 cgroup peak budget' >&2
        exit 1
    fi
done
