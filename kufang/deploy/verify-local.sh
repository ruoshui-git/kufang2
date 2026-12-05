#!/usr/bin/env bash
set -euo pipefail
umask 077
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"

if [[ $# != 1 && $# != 2 ]]; then
    echo "Usage: $0 PRODUCTION_IMAGE [PREVIOUS_IMAGE]" >&2
    exit 2
fi
image=$1
previous=${2:-}
prefix=kufang2-m2-s4-verify
project=$prefix-stage
restore_project=$prefix-restore
edge=$prefix-edge
traefik=$prefix-traefik
host=stage.kufang.test
origin=https://$host
port=${KUFANG_VERIFY_PORT:-8350}
[[ $port =~ ^83[45][0-9]$ ]] || { echo 'Choose a local port from 8340–8359' >&2; exit 2; }
traefik_image=traefik:v3.7@sha256:c8a121e4bb1347e8fd52657fab12f2cb70b68f8a018895e2068f92c9e519b9c2
candidate_id=$(docker image inspect -f '{{.Id}}' "$image")
if [[ -n $previous ]]; then
    previous_id=$(docker image inspect -f '{{.Id}}' "$previous")
fi
[[ -z $(docker ps -aq --filter "name=$prefix") &&
   -z $(docker network ls -q --filter "name=^$prefix") &&
   -z $(docker volume ls -q --filter "name=^$prefix") &&
   -z $(docker image ls -q --filter "reference=$prefix-*") ]] ||
    { echo "Clean up existing $prefix resources before running" >&2; exit 2; }

scratch=$(mktemp -d)
export KUFANG_DEPLOY_DIR=$scratch/stage
export KUFANG_PROJECT=$project KUFANG_PUBLIC_HOST=$host KUFANG_ROUTER_NAME=$prefix
export KUFANG_EDGE_NETWORK=$edge KUFANG_EDGE_PEER=10.235.85.2
export KUFANG_DB_SUBNET=10.235.86.0/24 KUFANG_IMAGE_REPOSITORY=$prefix-app
unset KUFANG_P3A_TEST_HOOKS
stage=(./deploy.sh)
recovered=(env "KUFANG_DEPLOY_DIR=$scratch/recovered" ./deploy.sh)
compose=(docker compose --env-file "$KUFANG_DEPLOY_DIR/.env" -p "$project" -f compose.staging.yml)
passes=0

pass() {
    ((++passes))
    printf 'PASS %02d %s\n' "$passes" "$*"
}

cleanup() {
    local result=$?
    trap - EXIT
    set +e
    if [[ -f $scratch/recovered/.env ]]; then "${recovered[@]}" down --volumes || result=1; fi
    if [[ -f $KUFANG_DEPLOY_DIR/.env ]]; then "${stage[@]}" down --volumes || result=1; fi
    docker rm -f "$prefix-peer" "$traefik" >/dev/null 2>&1
    if docker network inspect "$edge" >/dev/null 2>&1; then docker network rm "$edge" >/dev/null || result=1; fi
    for tag in candidate previous; do
        if docker image inspect "$KUFANG_IMAGE_REPOSITORY:$tag" >/dev/null 2>&1; then
            docker image rm "$KUFANG_IMAGE_REPOSITORY:$tag" >/dev/null || result=1
        fi
    done
    rm -rf -- "$scratch" || result=1
    if [[ -n $(docker ps -aq --filter "name=$prefix") ||
          -n $(docker network ls -q --filter "name=^$prefix") ||
          -n $(docker volume ls -q --filter "name=^$prefix") ||
          -n $(docker image ls -q --filter "reference=$prefix-*") ]]; then
        echo "Verification left $prefix resources" >&2
        result=1
    elif ((result == 0)); then
        pass 'All fixture containers, networks, volumes, image tags and private files removed'
    fi
    printf 'Staging verification exit %s (%d passed)\n' "$result" "$passes"
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

docker tag "$image" "$KUFANG_IMAGE_REPOSITORY:candidate"
if [[ -n $previous ]]; then
    docker tag "$previous" "$KUFANG_IMAGE_REPOSITORY:previous"
else
    # Keep the schema and code identical while giving rollback a distinct image ID.
    mkdir "$scratch/build"
    printf 'FROM %s:candidate\nLABEL net.kufang.verify-release=previous\n' "$KUFANG_IMAGE_REPOSITORY" |
        DOCKER_BUILDKIT=0 docker build --force-rm -f - -t "$KUFANG_IMAGE_REPOSITORY:previous" "$scratch/build"
    previous_id=$(docker image inspect -f '{{.Id}}' "$KUFANG_IMAGE_REPOSITORY:previous")
fi
[[ $candidate_id != "$previous_id" ]]

docker network create --subnet 10.235.85.0/24 "$edge" >/dev/null
"${stage[@]}" init
[[ $(stat -c %a "$KUFANG_DEPLOY_DIR/.env") == 600 ]]
KUFANG_IMAGE_TAG=previous "${compose[@]}" --profile tools config --format json |
    python3 verify-compose.py "$host" "$KUFANG_ROUTER_NAME" "$edge" "$scratch/dynamic.yml"
pass 'Mode-600 credentials, pinned database, network isolation, zero published ports and aggregate caps'

openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 \
    -subj "/CN=$host" -addext "subjectAltName=DNS:$host" \
    -keyout "$scratch/edge.key" -out "$scratch/edge.crt" >/dev/null 2>&1
mkdir "$scratch/edge"
mv -- "$scratch"/{dynamic.yml,edge.key,edge.crt} "$scratch/edge/"
docker run -d --name "$traefik" --network "$edge" --ip "$KUFANG_EDGE_PEER" \
    --cpus=0.25 --memory=128m --memory-swap=128m -p "127.0.0.1:$port:8443" \
    --mount "type=bind,source=$scratch/edge,target=/verify,readonly" "$traefik_image" \
    --entrypoints.websecure.address=:8443 --providers.file.filename=/verify/dynamic.yml \
    --providers.file.watch=false --accesslog --accesslog.format=json >/dev/null

if KUFANG_P3A_TEST_HOOKS='' "${stage[@]}" up previous >"$scratch/refusal" 2>&1; then
    echo 'The launcher accepted the test flag' >&2
    exit 1
fi
grep -Fxq 'production refuses KUFANG_P3A_TEST_HOOKS' "$scratch/refusal"
status=0
KUFANG_IMAGE_TAG=previous "${compose[@]}" run --rm --no-deps -T -e KUFANG_P3A_TEST_HOOKS=1 web \
    >"$scratch/refusal" 2>&1 || status=$?
[[ $status == 2 ]]
grep -Fxq 'production refuses KUFANG_P3A_TEST_HOOKS' "$scratch/refusal"
pass 'Both deploy.sh and the optimized image refuse test hooks'

"${stage[@]}" up previous
"${stage[@]}" migrate
"${stage[@]}" status
"${stage[@]}" logs db >/dev/null
pass 'Fresh database migrated and services passed startup checks, with migrate, status and logs exercised'

password=$(openssl rand -hex 24)
admin=$(printf '%s\n' "$password" |
    "${stage[@]}" operator account-create --login stage-admin --reason 'Local staging verification' --first-admin)
if printf '%s\n' "$password" |
    "${stage[@]}" operator account-create --login stage-other-admin --reason 'Local staging verification' --first-admin \
        >"$scratch/refusal" 2>&1; then
    echo 'A second first administrator was accepted' >&2
    exit 1
fi
grep -Fxq 'First administrator requires an empty account table' "$scratch/refusal"
pass 'Operator first-admin bootstrap succeeds once and refuses a second account'

edge_curl() {
    curl --noproxy '*' --silent --show-error --connect-timeout 5 --max-time 20 \
        --cacert "$scratch/edge/edge.crt" --connect-to "$host:443:127.0.0.1:$port" "$@"
}

login() {
    printf '{"login":"stage-admin","password":"%s"}' "$1" |
        edge_curl --header "Origin: $origin" --header 'Content-Type: application/json' \
            --header 'X-P3A-Clock: 2000-01-01T00:00:00.000000Z' --header 'X-P3A-Source-IP: 198.51.100.99' \
            --header 'X-Forwarded-Proto: http' --header 'X-Forwarded-For: 203.0.113.99' \
            --cookie-jar "$scratch/cookies" --dump-header "$scratch/headers" \
            --output "$scratch/body" --write-out '%{http_code}' \
            --data-binary @- "$origin/api/v1/session"
}

check_login() {
    [[ $(login "$password") == 200 ]]
    edge_curl --fail --cookie "$scratch/cookies" "$origin/api/v1/session" >"$scratch/session"
    python3 - "$scratch/body" "$scratch/headers" "$scratch/session" "$admin" <<'PY'
import json
import sys
from datetime import datetime, timedelta, timezone
from pathlib import Path

data = json.loads(Path(sys.argv[1]).read_text())["data"]
assert data["accountId"] == sys.argv[4]
assert data["csrfToken"]
assert json.loads(Path(sys.argv[3]).read_text()) == {
    "data": {key: data[key] for key in ("accountId", "expiresAt")},
}
remaining = datetime.fromisoformat(data["expiresAt"]) - datetime.now(timezone.utc)
assert timedelta(hours=7, minutes=59) < remaining <= timedelta(hours=8), remaining
cookie, = [h.lower() for h in Path(sys.argv[2]).read_text().splitlines()
           if h.lower().startswith("set-cookie: kufang_session=")]
assert all(f"; {attribute}" in cookie for attribute in ("secure", "httponly", "samesite=lax"))
PY
}

edge_curl --fail "$origin/login" >"$scratch/login.html"
grep -Fq "$origin/build/assets/" "$scratch/login.html"
check_login
pass 'TLS edge login and HTTPS asset URLs work, cookie is secure and the forged clock is ignored'

db_sql() {
    local target=$1 target_project=$project
    shift
    if [[ $target == recovered ]]; then target_project=$restore_project; fi
    docker compose --env-file "$scratch/$target/.env" -p "$target_project" -f compose.staging.yml exec -T db sh -ec '
        export PGPASSWORD=$POSTGRES_PASSWORD
        exec psql -Xw -v ON_ERROR_STOP=1 -At -U "$POSTGRES_USER" -d "$POSTGRES_DB" "$@"
    ' psql "$@"
}

[[ $(login "$(openssl rand -hex 24)") == 401 ]]
network=$(docker logs "$traefik" | python3 -c '
import ipaddress
import json
import sys
rows = [json.loads(line) for line in sys.stdin if line.startswith("{")]
client, = (row["ClientHost"] for row in rows if row.get("RequestPath") == "/api/v1/session"
           and row.get("DownstreamStatus") == 401)
packed = ipaddress.ip_address(client).packed
print("network:" + packed[:3 if len(packed) == 4 else 8].hex())
')
[[ $(db_sql stage -c "SELECT bucket || ':' || attempts FROM kufang.auth_limit WHERE bucket LIKE 'network:%'") == "$network:1" ]]
pass 'Login throttling uses the real edge client address despite forged forwarding and test headers'

docker run --rm -i --name "$prefix-peer" --network "${project}_default" \
    --cpus=0.15 --memory=64m --memory-swap=64m --env "KUFANG_FIXTURE_HOST=$host" \
    --entrypoint php "$image" < verify-non-edge.php
pass 'A private-network peer cannot forge HTTPS or acquire another upload slot with a forged IP'

backup=$("${stage[@]}" backup)
[[ $(stat -c %a "$backup") == 600 && $(head -c 5 "$backup") == PGDMP ]]
if "${stage[@]}" restore "$backup" >"$scratch/refusal" 2>&1; then
    echo 'Restore accepted an active deployment' >&2
    exit 1
fi
grep -Fxq 'Restore requires a fresh deployment state directory and project' "$scratch/refusal"
digest_sql="
    SELECT md5(concat_ws('|',
        (SELECT string_agg(to_jsonb(a)::text, ',' ORDER BY a.id) FROM kufang.account a),
        (SELECT string_agg(to_jsonb(c)::text, ',' ORDER BY c.account_id, c.name) FROM kufang.capability c),
        (SELECT string_agg(to_jsonb(a)::text, ',' ORDER BY a.id) FROM kufang.audit a)))"
backup_digest=$(db_sql stage -c "$digest_sql")
[[ -n $backup_digest ]]
printf '%s\n' "$password" |
    "${stage[@]}" operator account-create --login stage-after-backup --reason 'Local restore boundary' >/dev/null
[[ $(db_sql stage -c "$digest_sql") != "$backup_digest" ]]
pass 'Read-only role produced a private custom-format backup and restore refused an active deployment'

assert_release() {
    local service container
    for service in web worker scheduler; do
        container=$("${compose[@]}" ps -q "$service")
        [[ $(docker inspect -f '{{.Image}}:{{.State.Running}}' "$container") == "$1:true" ]] || return 1
    done
}

migrations_sql="SELECT md5(string_agg(to_jsonb(m)::text, ',' ORDER BY m.id)) FROM public.migrations m"
before=$(db_sql stage -c "$migrations_sql")
"${stage[@]}" up candidate
assert_release "$candidate_id"
check_login
"${stage[@]}" rollback previous
assert_release "$previous_id"
[[ $(db_sql stage -c "$migrations_sql") == "$before" ]]
[[ $(db_sql stage -c "SELECT count(*) FROM kufang.account WHERE login = 'stage-after-backup'") == 1 ]]
check_login
pass 'Upgrade and rollback changed all three running image IDs, preserved migrations and data, and kept TLS login working'

"${stage[@]}" down
docker volume inspect "${project}_postgres" "${project}_media" >/dev/null
KUFANG_PROJECT=$restore_project KUFANG_DB_SUBNET=10.235.87.0/24 "${recovered[@]}" init
"${recovered[@]}" restore "$backup"
[[ $(db_sql recovered -c "$digest_sql") == "$backup_digest" ]]
[[ $(db_sql recovered -c "SELECT count(*) FROM kufang.account WHERE login = 'stage-after-backup'") == 0 ]]
"${recovered[@]}" up previous
check_login
pass 'Backup restored into a separate fresh project, with matching accounts, grants, audit and working TLS login'
