#!/usr/bin/env bash
# Gate steps are called through run, launch and shell traps.
# shellcheck disable=SC2317,SC2329
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

usage() {
    cat >&2 <<EOF
Usage: $0 worker [check|pest|browser] [TEST_ARGS...]
       $0 milestone
       $0 staging PRODUCTION_IMAGE [PREVIOUS_IMAGE]
EOF
    exit 2
}

mode=${1:-milestone}
if (($#)); then shift; fi
case "$mode" in
    worker)
        slice=${1:-check}
        if (($#)); then shift; fi
        case "$slice" in
            check) (($# == 0)) || usage ;;
            pest|browser) ;;
            *) usage ;;
        esac
        slice_args=("$@")
        stacks=(dev)
        ;;
    all|milestone)
        (($# == 0)) || usage
        mode=milestone
        [[ -z $(git status --porcelain) ]] ||
            { echo 'Run the milestone gate from a clean clone of the commit to verify.' >&2; exit 2; }
        stacks=(dev dev-2 dev-3 production-test production)
        ;;
    staging) exec kufang/deploy/verify-local.sh "$@" ;;
    *) usage ;;
esac

launcher=$PWD/kufang/run
prefix=${KUFANG_STACK:-kufang2-m8-gate-$$}
if [[ ! $prefix =~ ^kufang2-m[1-8]-[a-z0-9_-]+$ || $prefix =~ [-_]disposable(-prod)?$ ]]; then
    echo 'Invalid KUFANG_STACK (use a disposable gate namespace starting with kufang2-m1- through kufang2-m8-)' >&2
    exit 2
fi
if [[ $mode == milestone && $prefix != kufang2-m[78]-* ]]; then
    echo 'The milestone gate uses kufang2-m7- or kufang2-m8- stack names.' >&2
    exit 2
fi

declare -A ports=([dev]=8380 [dev-2]=8382 [dev-3]=8384 [production-test]=8390 [production]=8396)
# The frozen refusal probe matches the production name followed by '-' or '_'.
declare -A stack_suffixes=([production-test]=test-production)
if [[ $mode == worker ]]; then
    ports[dev]=8300
fi
if [[ $mode == worker && $slice != check ]]; then
    ports[dev]=${P3A_HTTP_PORT:-8300}
    if [[ ! ${ports[dev]} =~ ^83[0-6][0-8]$ ]]; then
        echo 'Use the first of two consecutive assigned worker or integration ports.' >&2
        exit 2
    fi
fi
export KUFANG_DISPOSABLE=1 KUFANG_USE_EXISTING_IMAGE=1 KUFANG_GATE_MIN_AVAILABLE_MIB=1536
# Take network and credentials only from the local disposable stack.
unset KUFANG_P3A_TEST_HOOKS KUFANG_SECRETS_FILE BASE_URL READ_DSN SEED_DSN KUFANG_PUBLIC_ORIGIN \
    KUFANG_NETWORK_PREFIX KUFANG_TRUSTED_PROXIES KUFANG_PROXY_PORT KUFANG_TLS_PROXY_PORT \
    P3A_TEST_READ_DSN P3A_TEST_SEED_DSN BROWSER_SYNTHETIC BROWSER_WORKER_CONFIG KUFANG_A11Y_REQUIRE_CSP

lock_dir=${XDG_RUNTIME_DIR:-${TMPDIR:-/tmp}/kufang-gates-$(id -u)}
(umask 077; mkdir -p -- "$lock_dir")
exec {namespace_lock}>"$lock_dir/$prefix.lock"
flock -n "$namespace_lock" || { echo "Another gate owns $prefix." >&2; exit 2; }
if [[ $mode == milestone ]]; then
    lock_ports=(8380 8381 8382 8383 8384 8385 8390 8391 8392 8393 8396 8397)
elif [[ $slice != check ]]; then
    lock_ports=("${ports[dev]}" "$((ports[dev] + 1))")
else
    lock_ports=()
fi
for port in "${lock_ports[@]}"; do
    exec {port_lock}>"$lock_dir/kufang-m7-port-$port.lock"
    flock -n "$port_lock" || { echo "Another gate owns port $port." >&2; exit 2; }
done

milestone=${prefix#kufang2-}
milestone=${milestone%%-*}
destination=${KUFANG_GATE_REPORTS:-${TMPDIR:-/tmp}}
mkdir -p -- "$destination"
reports=$(mktemp -d -- "$(realpath "$destination")/kufang-$milestone-$mode.XXXXXXXX")
# Keep generated endpoint credentials outside report and build directories.
scratch=$(mktemp -d -- "${TMPDIR:-/tmp}/kufang-$milestone-fixtures.XXXXXXXX")
export UV_PROJECT_ENVIRONMENT=$scratch/shared
printf '%s %s gate at %s\nReports in %s\n' "${milestone^^}" "$mode" "$(git rev-parse HEAD)" "$reports"
log=$reports/quality.log

select_stack() {
    local key=$1
    export KUFANG_STACK=$prefix-${stack_suffixes[$key]:-$key} P3B_PROFILE=${key%%-[23]}
    export P3A_HTTP_PORT=${ports[$key]} P3A_DB_PORT=$((ports[$key] + 1))
    mkdir -p -- "$reports/$key"
    log=$reports/$key/gate.log
}

run() {
    local label=$1 status=0 start=$SECONDS
    shift
    {
        printf '+'
        printf ' %q' "$@"
        printf '\n'
    } >> "$log"
    "$@" >> "$log" 2>&1 || status=$?
    printf '%s wall=%s sec exit=%s [%s]\n' "$label" "$((SECONDS - start))" "$status" "$log" | tee -a "$log"
    return "$status"
}

project_resources() {
    local project=$1 label="label=com.docker.compose.project=$1"
    docker ps -aq --filter "$label" || return
    docker network ls -q --filter "$label" || return
    docker volume ls -q --filter "$label"
}

clean_namespace() {
    local key=$1 stack=$prefix-${stack_suffixes[$1]:-$1} project resources
    for project in "$stack" "$stack-disposable" "$stack-disposable-prod"; do
        resources=$(project_resources "$project") || return
        if [[ -n $resources ]]; then
            echo "Docker resources already exist for $project." >&2
            return 1
        fi
    done
    local images volumes containers
    images=$(docker image ls -q --filter "reference=$stack-*") || return
    volumes=$(docker volume ls -q --filter "name=^$stack-quality$") || return
    containers=$(docker ps -aq --filter "name=^/${stack}-(php-tool|frontend-tool|production-files|test-vapid|publication)$") || return
    if [[ -n $images$volumes$containers ]]; then
        echo "Docker gate images, tools or volumes already exist for $stack ($key)." >&2
        return 1
    fi
}

owned=()
jobs=()
cleanup() {
    local result=$? key name image pid
    trap - EXIT
    trap '' INT TERM
    set +e
    # All launched steps own a process group. Descendants share that group.
    if ((${#jobs[@]})); then
        for pid in "${jobs[@]}"; do kill -TERM -- "-$pid" 2>/dev/null; done
        for pid in "${jobs[@]}"; do wait "$pid" 2>/dev/null; done
    fi
    for key in "${owned[@]}"; do
        select_stack "$key"
        for name in php-tool frontend-tool production-files test-vapid publication; do
            if docker container inspect "$KUFANG_STACK-$name" >/dev/null 2>&1; then
                docker container rm -f "$KUFANG_STACK-$name" >> "$log" 2>&1 || result=1
            fi
        done
        if [[ $mode == milestone || $slice != check ]]; then
            run cleanup "$launcher" down || result=1
        fi
        if docker volume inspect "$KUFANG_STACK-quality" >/dev/null 2>&1; then
            docker volume rm "$KUFANG_STACK-quality" >> "$log" 2>&1 || result=1
        fi
        for image in "app:dev" "app:production-test" "app:production" "frontend:local"; do
            if docker image inspect "$KUFANG_STACK-$image" >/dev/null 2>&1; then
                docker image rm --no-prune "$KUFANG_STACK-$image" >> "$log" 2>&1 || result=1
            fi
        done
    done
    for key in "${owned[@]}"; do clean_namespace "$key" || result=1; done
    rm -rf -- "$scratch" || result=1
    printf '%s %s gate exit %s. Reports in %s\n' "${milestone^^}" "$mode" "$result" "$reports"
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Port locks serialize gates. Check external listeners before taking ownership
# and before creating credentials or Docker resources.
python3 - "${lock_ports[@]}" <<'PY'
import socket
import sys

for port in map(int, sys.argv[1:]):
    with socket.socket() as sock:
        try:
            sock.bind(("127.0.0.1", port))
        except OSError as error:
            sys.exit(f"Cannot reserve loopback port {port}: {error}")
PY
for stack in "${stacks[@]}"; do clean_namespace "$stack"; done
owned=("${stacks[@]}")

# Enable job control only in the parent so interrupts reach the command trees.
set -m
launch() {
    (set +m; "$@") &
    jobs+=("$!")
}

wait_for_jobs() {
    local status=0 pid
    for pid in "${jobs[@]}"; do wait "$pid" || status=1; done
    jobs=()
    return "$status"
}

# Invoked through run() to capture the command's output and status.
# shellcheck disable=SC2317
publication() (
    git diff --check HEAD || return
    # Scan the published tree, excluding any ignored local dependencies and data.
    archive=$scratch/publication
    mkdir -- "$archive" || return
    git archive HEAD | tar -x -C "$archive" || return
    git ls-files -z | python3 -c '
import sys
from pathlib import PurePosixPath

failed = False
for name in sys.stdin.buffer.read().decode().split("\0"):
    if not name:
        continue
    path = PurePosixPath(name)
    if ((path.name.startswith(".env") and path.name != ".env.example")
        or path.name in {"auth.json", "id_rsa", "id_ed25519"}
        or path.suffix.lower() in {".key", ".pem", ".p12", ".dump"}
        or path.name.endswith((".local.md", ".sql.gz"))
        or {"credentials", "backups"}.intersection(path.parts)):
        print(f"Publication path needs review: {name}", file=sys.stderr)
        failed = True
sys.exit(failed)
' || return
    docker run --rm --name "$KUFANG_STACK-publication" --cpus=0.5 --memory=256m --memory-swap=256m \
        --mount "type=bind,source=$archive,target=/scan,readonly" \
        ghcr.io/gitleaks/gitleaks:v8.24.3@sha256:e1b35e12a8c6fa8901f060459cfb6b2fc4c484d3afbe3b029733a3bbfab07055 \
        dir --no-banner --redact --config /scan/kufang/docker/gitleaks.toml /scan
)

# shellcheck disable=SC2317
parity() {
    python3 - "$1" <<'PY'
import json
import sys

with open(sys.argv[1], encoding="utf-8") as report:
    result = json.load(report)
expected = {
    "passed": 84, "failed": 0, "skipped": 3, "allowed": 5146, "denied": 1073,
    "assertions": 39747, "retries": 14, "reconciliationFailures": 0,
}
observed = {key: result[key] for key in expected}
if observed != expected:
    raise SystemExit(f"Independent runner parity mismatch: {observed}, expected {expected}")
print("PASS independent runner parity")
PY
}


start_stack() {
    run stack-up "$launcher" up
}

cold_build() (
    select_stack "$1"
    local options=()
    if [[ $P3B_PROFILE != dev ]]; then options=(--runtime-only); fi
    run cold-build "$launcher" build "${options[@]}" --no-cache
)

publication_gate() (
    select_stack dev
    log=$reports/publication.log
    run publication publication
)

disposable_gate() (
    select_stack dev
    log=$reports/disposable.log
    run verify-disposable "$launcher" verify-disposable
)

build_aliases() {
    # Shards consume the exact same dev image. The audit uses the shipping image
    # built by the production profile, and production's native tests use dev tools.
    local dev=$prefix-dev-app:dev shipping=$prefix-production-app:production
    docker image tag "$dev" "$prefix-dev-2-app:dev" || return
    docker image tag "$dev" "$prefix-dev-3-app:dev" || return
    docker image tag "$dev" "$prefix-production-app:dev" || return
    docker image tag "$shipping" "$prefix-dev-app:production"
}

pest() (
    select_stack "$1"
    shift
    run pest "$launcher" test --colors=never --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete "$@"
)

start_dev() (
    select_stack "$1"
    start_stack
)

reset_dev() (
    select_stack "$1"
    run reset-for-browser "$launcher" reset
)

dev_gate() (
    local status=0 reset_status=0
    local dev_stacks=(dev dev-2 dev-3) key shard=0
    local dev_jobs=() pid
    for key in "${dev_stacks[@]}"; do
        ((++shard))
        (start_dev "$key" && pest "$key" "--shard=$shard/${#dev_stacks[@]}") &
        dev_jobs+=("$!")
    done
    for pid in "${dev_jobs[@]}"; do wait "$pid" || status=1; done

    # Daemon, database and files remain private to each Playwright worker.
    dev_jobs=()
    for key in "${dev_stacks[@]}"; do
        reset_dev "$key" &
        dev_jobs+=("$!")
    done
    for pid in "${dev_jobs[@]}"; do wait "$pid" || reset_status=1; done
    ((reset_status == 0)) || return 1
    for key in "${dev_stacks[@]}"; do
        (select_stack "$key"; "$launcher" browser-endpoint) || return
    done > "$scratch/endpoints.jsonl"
    python3 - "$scratch/endpoints.jsonl" "$scratch/browser.json" <<'PY' || return
import json
import sys

with open(sys.argv[1], encoding="utf-8") as source, open(sys.argv[2], "w", encoding="utf-8") as output:
    json.dump([json.loads(line) for line in source], output)
PY
    select_stack dev
    export BROWSER_WORKER_CONFIG=$scratch/browser.json BROWSER_REPORT_DIR=$reports/browser
    run browser "$launcher" browser || status=1
    for key in "${dev_stacks[@]}"; do
        select_stack "$key"
        run metrics "$launcher" metrics || status=1
    done
    return "$status"
)

production_test_gate() (
    select_stack production-test
    local status=0
    start_stack || return
    run verify-roles "$launcher" verify-roles || status=1
    run probes "$launcher" probes || status=1
    if ! awk -F'|' '$1 ~ /^[[:space:]]*87[[:space:]]*$/ && $2+0 == 87 && $3+0 == 0 {passed=1} END {exit !passed}' "$log"; then
        echo "Missing 87/87 probe summary in $log" >&2
        status=1
    fi
    run verify-ingress "$launcher" verify-ingress || status=1
    run reset-for-shared "$launcher" reset || return
    run shared-database "$launcher" shared-tests --database || status=1
    if ! grep -Eq '^Ran 45 tests? in ' "$log" || ! grep -qx 'OK' "$log"; then
        echo "Missing 45 passing shared database tests in $log" >&2
        status=1
    fi
    run reset-for-contract "$launcher" reset || return
    run independent-contract "$launcher" contract --report-dir "$reports/contract" || status=1
    run parity parity "$reports/contract/contract.json" || status=1
    run metrics "$launcher" metrics || status=1
    return "$status"
)

production_gate() (
    select_stack production
    local status=0
    run production-refusal "$launcher" production-smoke refusal || return
    start_stack || return
    run production-http-smoke "$launcher" production-smoke http || status=1
    pest production || status=1
    run metrics "$launcher" metrics || status=1
    return "$status"
)

quality_gate() (
    select_stack dev
    log=$reports/quality.log
    local status=0
    run check "$launcher" check || status=1
    if [[ $mode == milestone ]]; then
        run audit "$launcher" audit || status=1
    fi
    return "$status"
)

milestone_counts() {
    python3 - "$reports" "$milestone" <<'PY'
import json
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
baseline, minimum_tests, minimum_assertions, minimum_browser = (
    ("M7", 590, 19_807, 210) if sys.argv[2] == "m8" else ("M6", 474, 15_816, 150)
)
totals = [0, 0]
for profile in ("dev", "dev-2", "dev-3", "production"):
    log = (root / profile / "gate.log").read_text()
    matches = re.findall(r"^\s*Tests:\s+(\d+) passed \((\d+) assertions?\)", log, re.MULTILINE)
    if len(matches) != 1:
        sys.exit(f"Missing passing Pest counts for {profile}: {matches}")
    tests, assertions = map(int, matches[0])
    print(f"Pest {profile}: {tests} tests, {assertions} assertions")
    if profile != "production":
        totals[0] += tests
        totals[1] += assertions
    elif sys.argv[2] == "m8" and (tests < 3 or assertions < 20):
        sys.exit("Pest production regression counts are below the M7 baseline.")
print(f"Pest native regression: {totals[0]} tests, {totals[1]} assertions")
if totals[0] < minimum_tests or totals[1] < minimum_assertions:
    sys.exit(f"Pest native regression counts are below the {baseline} baseline.")

stats = json.loads((root / "browser" / "results.json").read_text())["stats"]
print(f"Playwright: {stats['expected']} passed, {stats['skipped']} skipped, "
      f"{stats['unexpected']} failed, {stats['flaky']} flaky")
if stats["expected"] < minimum_browser or stats["skipped"] != 4 or stats["unexpected"] or stats["flaky"]:
    sys.exit(f"Playwright counts differ from the passing {baseline} baseline.")
PY
}


start_dev_and_test() {
    start_dev dev && pest dev "${slice_args[@]}"
}

worker_browser() {
    select_stack dev
    start_stack || return
    export BROWSER_REPORT_DIR=$reports/browser
    run browser "$launcher" browser "${slice_args[@]}"
}

if [[ $mode == worker ]]; then
    select_stack dev
    run build "$launcher" build
    launch quality_gate
    if [[ $slice == pest ]]; then
        launch start_dev_and_test
    elif [[ $slice == browser ]]; then
        launch worker_browser
    fi
    wait_for_jobs
    exit
fi

export KUFANG_GATE_RUNNER_CAP=1
export KUFANG_GATE_SHARE_JOB_NETWORK=1
failed=0
select_stack dev
log=$reports/quality.log
run lock-hashes sha256sum kufang/composer.lock kufang/pnpm-lock.yaml docs/project/CONTRACTS.md \
    docs/project/contract/schema.sql docs/project/contract/probes.sql || failed=1
launch publication_gate
launch disposable_gate
for profile in dev production-test production; do launch cold_build "$profile"; done
wait_for_jobs || exit 1
run image-aliases build_aliases

launch quality_gate
launch dev_gate
launch production_test_gate
launch production_gate
wait_for_jobs || failed=1
run suite-counts milestone_counts || failed=1
exit "$failed"
