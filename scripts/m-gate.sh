#!/usr/bin/env bash
# log is intentionally scoped separately in each profile's subshell.
# shellcheck disable=SC2030,SC2031
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

case "${1:-all}" in
    all) profiles=(dev production-test production) ;;
    dev|production-test|production) profiles=("$1") ;;
    staging) shift; exec kufang/deploy/verify-local.sh "$@" ;;
    *) echo "Usage: $0 [all|dev|production-test|production|staging PRODUCTION_IMAGE [PREVIOUS_IMAGE]]" >&2; exit 2 ;;
esac

repo=$PWD
launcher=$repo/kufang/run
export KUFANG_STACK=${KUFANG_STACK:-kufang2-m5-gate}
case "$KUFANG_STACK" in
    kufang2-m[123456]-*[!a-z0-9_-]*|kufang2-m[123456]-|*-disposable|*-disposable-prod|*_disposable|*_disposable-prod)
        echo 'Invalid KUFANG_STACK' >&2; exit 2 ;;
    kufang2-m[123456]-*) ;;
    *) echo 'KUFANG_STACK must start with kufang2-m1-, kufang2-m2-, kufang2-m3-, kufang2-m4-, kufang2-m5- or kufang2-m6-' >&2; exit 2 ;;
esac
export P3A_HTTP_PORT=${P3A_HTTP_PORT:-8340}
export P3A_DB_PORT=${P3A_DB_PORT:-$((P3A_HTTP_PORT + 1))}
export KUFANG_DISPOSABLE=1
export KUFANG_USE_EXISTING_IMAGE=1
# Each run owns fresh credentials and a local fixture origin.
unset KUFANG_P3A_TEST_HOOKS KUFANG_SECRETS_FILE BASE_URL READ_DSN SEED_DSN KUFANG_PUBLIC_ORIGIN
for project in "$KUFANG_STACK" "$KUFANG_STACK-disposable" "$KUFANG_STACK-disposable-prod"; do
    if [[ -n $(docker ps -aq --filter "label=com.docker.compose.project=$project") \
       || -n $(docker volume ls -q --filter "label=com.docker.compose.project=$project") \
       || -n $(docker network ls -q --filter "label=com.docker.compose.project=$project") ]]; then
        echo "Docker resources already exist for $project" >&2
        exit 1
    fi
done
# KUFANG_USE_EXISTING_IMAGE=1 below reuses this stack's images inside the run, so
# an image left by an earlier run at another commit must never survive into it.
stale_images=$(docker images -q --filter "reference=$KUFANG_STACK-*" | sort -u)
if [[ -n $stale_images ]]; then
    printf 'Removing images left by an earlier %s run\n' "$KUFANG_STACK"
    # shellcheck disable=SC2086
    docker image rm -f $stale_images >/dev/null
fi

destination=${KUFANG_GATE_REPORTS:-${TMPDIR:-/tmp}}
mkdir -p -- "$destination"
reports=$(mktemp -d -- "$(realpath "$destination")/kufang-m1-gate.XXXXXXXX")
printf 'M1 gate at %s\nReports in %s\n' "$(git rev-parse HEAD)" "$reports"
log=$reports/quality.log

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
    local label=$1
    shift
    run /usr/bin/time -f "$label wall=%e sec launcher-max-rss=%M KiB" "$@"
}

# Invoked through run() to capture the command's output and status.
# shellcheck disable=SC2317
publication() (
    git diff --check HEAD || return
    # Scan the published tree, excluding any ignored local dependencies and data.
    archive=$(mktemp -d) || return
    trap 'rm -rf -- "$archive"' EXIT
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

profile_gate() (
    export P3B_PROFILE=$1
    local out=$reports/$P3B_PROFILE status=0
    mkdir -p -- "$out"
    local log=$out/gate.log

    # shellcheck disable=SC2317
    cleanup() {
        local result=$1
        run "$launcher" down || result=1
        exit "$result"
    }
    trap 'cleanup "$?"' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM

    if [[ $P3B_PROFILE == production ]]; then
        run "$launcher" production-smoke refusal || return
    fi
    timed cold-build "$launcher" build --no-cache || return
    timed warm-build "$launcher" build || return
    timed stack-up "$launcher" up || return
    run "$launcher" verify-roles || status=1

    if [[ $P3B_PROFILE == production ]]; then
        timed cold-production-http-smoke "$launcher" production-smoke http || status=1
        run "$launcher" metrics || status=1
        timed reset-for-warm-production-smoke "$launcher" reset || return
        timed warm-production-http-smoke "$launcher" production-smoke http || status=1
        run "$launcher" metrics || status=1
        return "$status"
    fi

    timed cold-pest "$launcher" test || status=1
    timed reset-for-warm-pest "$launcher" reset || return
    timed warm-pest "$launcher" test || status=1
    run "$launcher" probes || status=1
    if ! awk -F'|' '$1 ~ /^[[:space:]]*87[[:space:]]*$/ && $2+0 == 87 && $3+0 == 0 {passed=1} END {exit !passed}' "$log"; then
        echo 'Missing 87/87 canonical probe summary' | tee -a "$log" >&2
        status=1
    fi
    run "$launcher" verify-ingress || status=1
    timed reset-for-shared-database-tests "$launcher" reset || return
    run "$launcher" shared-tests --database || status=1

    timed reset-for-contract "$launcher" reset || return
    timed independent-contract "$launcher" contract --report-dir "$out/contract" || status=1
    run parity "$out/contract/contract.json" || status=1
    run "$launcher" metrics || status=1

    if [[ $P3B_PROFILE == dev ]]; then
        timed reset-for-browser "$launcher" reset || return
        export BROWSER_REPORT_DIR=$out/browser
        timed browser "$launcher" browser || status=1
        run "$launcher" metrics || status=1
    fi
    return "$status"
)

failed=0
run sha256sum kufang/composer.lock kufang/pnpm-lock.yaml docs/project/CONTRACTS.md \
    docs/project/contract/schema.sql docs/project/contract/probes.sql || failed=1
run publication || failed=1
run "$launcher" verify-disposable || failed=1
run "$launcher" shared-tests || failed=1
if ! grep -Eq '^Ran 45 tests? in ' "$log"; then
    echo 'Missing 45-test offline runner summary' | tee -a "$log" >&2
    failed=1
fi
# Static checks and audit cover the same locked sources used in every image.
for profile in "${profiles[@]}"; do
    profile_gate "$profile" || failed=1
done
log=$reports/quality.log
run "$launcher" check || failed=1
run "$launcher" audit || failed=1
printf 'M1 gate exit %s. Reports in %s\n' "$failed" "$reports"
exit "$failed"
