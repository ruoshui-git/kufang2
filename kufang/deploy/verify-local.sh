#!/usr/bin/env bash
set -euo pipefail
umask 077
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"

m4_media=0
ingress_only=0
if [[ ${1:-} == --ingress-only ]]; then
    ingress_only=1
    shift
fi
if [[ ${1:-} == --m4-media ]]; then
    m4_media=1
    shift
fi
if [[ $# != 2 && ( $# != 1 || $m4_media == 1 ) ]]; then
    echo "Usage: $0 [--ingress-only | --m4-media] PRODUCTION_IMAGE [PREVIOUS_IMAGE]" >&2
    exit 2
fi
image=$1
previous=${2:-}
prefix=kufang2-m2-s4-verify
if ((m4_media)); then prefix=kufang2-m4-media-verify; fi
if ((ingress_only)); then prefix=kufang2-m6-s4-ingress; fi
case "${KUFANG_STACK:-}" in
    kufang2-m6-*[!a-z0-9_-]*|kufang2-m6-)
        echo 'Invalid M6 staging fixture namespace' >&2
        exit 2
        ;;
    kufang2-m6-*) prefix=$KUFANG_STACK ;;
esac
project=$prefix-stage
restore_project=$prefix-restore
edge=$prefix-edge
restore_edge=$prefix-restore-edge
public_edge=$prefix-public
traefik=$prefix-traefik
host=stage.kufang.test
sibling_host=sibling.kufang.test
origin=https://$host
port=${KUFANG_VERIFY_PORT:-8350}
if [[ ${KUFANG_STACK:-} == kufang2-m6-* ]]; then
    port=${KUFANG_VERIFY_PORT:-8340}
    [[ $port =~ ^83[34][0-9]$ ]] || { echo 'Choose an assigned M6 staging fixture port from 8330–8349' >&2; exit 2; }
elif ((ingress_only)); then
    port=${KUFANG_VERIFY_PORT:-8330}
    [[ $port =~ ^833[0-9]$ ]] || { echo 'Choose a local port from 8330–8339' >&2; exit 2; }
else
    [[ $port =~ ^83[45][0-9]$ ]] || { echo 'Choose a local port from 8340–8359' >&2; exit 2; }
fi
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
export KUFANG_EDGE_NETWORK=$edge KUFANG_EDGE_CIDR=10.235.85.0/24 KUFANG_EDGE_TRAEFIK=$traefik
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
    docker rm -f "$prefix-peer" "$traefik" "$prefix-sibling" >/dev/null 2>&1
    local net
    for net in "$edge" "$restore_edge" "$public_edge"; do
        if docker network inspect "$net" >/dev/null 2>&1; then docker network rm "$net" >/dev/null || result=1; fi
    done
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
if ((ingress_only)); then
    previous_id=$candidate_id
    docker tag "$image" "$KUFANG_IMAGE_REPOSITORY:previous"
elif [[ -n $previous ]]; then
    docker tag "$previous" "$KUFANG_IMAGE_REPOSITORY:previous"
else
    # Keep the schema and code identical while giving rollback a distinct image ID.
    mkdir "$scratch/build"
    printf 'FROM %s:candidate\nLABEL net.kufang.verify-release=previous\n' "$KUFANG_IMAGE_REPOSITORY" |
        DOCKER_BUILDKIT=0 docker build --force-rm -f - -t "$KUFANG_IMAGE_REPOSITORY:previous" "$scratch/build"
    previous_id=$(docker image inspect -f '{{.Id}}' "$KUFANG_IMAGE_REPOSITORY:previous")
fi
((ingress_only)) || [[ $candidate_id != "$previous_id" ]]

"${stage[@]}" init
[[ $(stat -c %a "$KUFANG_DEPLOY_DIR/.env") == 600 ]]
for invalid in '' 0.0.0.0/0 10.235.85.2/24 "$KUFANG_DB_SUBNET"; do
    status=0
    KUFANG_DEPLOY_DIR=$scratch/invalid KUFANG_EDGE_CIDR=$invalid "${stage[@]}" init \
        >"$scratch/refusal" 2>&1 || status=$?
    [[ $status == 2 && ! -e $scratch/invalid/.env ]]
done
pass 'Missing, wildcard, noncanonical and backend-overlapping CIDRs refuse initialization'
refuses_edge() {
    local expected=$1 status=0
    "${stage[@]}" up previous >"$scratch/refusal" 2>&1 || status=$?
    [[ $status == 2 ]]
    grep -Fq "$expected" "$scratch/refusal"
    [[ ! -e $KUFANG_DEPLOY_DIR/image-tag ]]
}
create_edge() {
    docker network create --driver bridge --internal --ipv6=false --subnet "$1" \
        --label "net.kufang.edge-project=$2" "$3" >/dev/null
}

refuses_edge 'Create the dedicated Kufang edge network'
docker network create --internal --subnet "$KUFANG_EDGE_CIDR" "$edge" >/dev/null
refuses_edge 'configured owner and CIDR'
docker network rm "$edge" >/dev/null
create_edge 10.235.84.0/24 "$project" "$edge"
refuses_edge 'configured owner and CIDR'
docker network rm "$edge" >/dev/null
create_edge "$KUFANG_EDGE_CIDR" "$project" "$edge"
refuses_edge 'may contain only the authorized Traefik'
pass 'An absent, unlabelled, mismatched or empty dedicated edge refuses activation'

KUFANG_IMAGE_TAG=previous "${compose[@]}" --profile tools config --format json |
    python3 verify-compose.py "$host" "$KUFANG_ROUTER_NAME" "$edge" "$sibling_host" "$scratch/dynamic.yml"
pass 'Mode-600 credentials, pinned database, network isolation, zero published ports and aggregate caps'

openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 \
    -subj "/CN=$host" -addext "subjectAltName=DNS:$host,DNS:$sibling_host" \
    -keyout "$scratch/edge.key" -out "$scratch/edge.crt" >/dev/null 2>&1
mkdir "$scratch/edge"
mv -- "$scratch"/{dynamic.yml,edge.key,edge.crt} "$scratch/edge/"
docker network create "$public_edge" >/dev/null
docker run -d --name "$prefix-sibling" --network "$public_edge" --network-alias sibling \
    --cpus=0.15 --memory=32m --memory-swap=32m \
    traefik/whoami:v1.10@sha256:1699d99cb4b9acc17f74ca670b3d8d0b7ba27c948b3445f0593b58ebece92f04 >/dev/null
docker run -d --name "$traefik" --network "$public_edge" \
    --cpus=0.25 --memory=128m --memory-swap=128m -p "127.0.0.1:$port:8443" \
    --mount "type=bind,source=$scratch/edge,target=/verify,readonly" "$traefik_image" \
    --entrypoints.websecure.address=:8443 --providers.file.filename=/verify/dynamic.yml \
    --providers.file.watch=false --accesslog --accesslog.format=json >/dev/null

sibling_route() {
    curl --noproxy '*' --silent --show-error --fail --connect-timeout 2 --max-time 5 \
        --retry 4 --retry-all-errors --retry-delay 1 \
        --cacert "$scratch/edge/edge.crt" --connect-to "$sibling_host:443:127.0.0.1:$port" \
        --output "$scratch/sibling-body" "https://$sibling_host/"
    grep -Fq "Host: $sibling_host" "$scratch/sibling-body"
}

sibling_route
docker network connect --gw-priority=-1 --ip 10.235.85.2 "$edge" "$traefik"
sibling_route
pass 'Attaching the dedicated edge preserves the sibling router on the original bridge'
docker run -d --name "$prefix-peer" --network "$edge" \
    --cpus=0.15 --memory=64m --memory-swap=64m --entrypoint sleep "$image" 600 >/dev/null
refuses_edge 'unauthorized container'
docker rm -f "$prefix-peer" >/dev/null
pass 'A third-party container on the dedicated edge refuses activation'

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
if ((! ingress_only)); then "${stage[@]}" migrate; fi
"${stage[@]}" status
"${stage[@]}" logs db >/dev/null
pass 'Fresh database migrated and services passed startup, status and log checks'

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
        exec psql -Xqw -v ON_ERROR_STOP=1 -At -U "$POSTGRES_USER" -d "$POSTGRES_DB" "$@"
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

docker network disconnect "$edge" "$traefik"
docker network connect --gw-priority=-1 --ip 10.235.85.10 "$edge" "$traefik"
# Reset backend connections that were established from the previous address.
docker restart "$traefik" >/dev/null
sibling_route
check_login
[[ $(login "$(openssl rand -hex 24)") == 401 ]]
[[ $(db_sql stage -c "SELECT bucket FROM kufang.auth_limit WHERE bucket LIKE 'network:%'") == "$network" ]]
pass 'A second Traefik address retains HTTPS login and the true ingress throttle bucket'

docker run --rm -i --name "$prefix-peer" --network "${project}_default" \
    --cpus=0.15 --memory=64m --memory-swap=64m --env "KUFANG_FIXTURE_HOST=$host" \
    --entrypoint php "$image" < verify-non-edge.php
pass 'A private-network peer cannot forge HTTPS or acquire another upload slot with a forged IP'

verify_intake_decoder() {
    local credential token digest key holder elapsed status
    credential=$("${stage[@]}" operator intake-token-create --account="$admin" --reason='Local decoder fixture')
    token=$(python3 -c 'import json,sys; print(json.load(sys.stdin)["token"])' <<< "$credential")
    # shellcheck disable=SC2016
    KUFANG_IMAGE_TAG=previous "${compose[@]}" exec -T web php -r '
        $image = imagecreatetruecolor(8, 8);
        imagefill($image, 0, 0, 0x336699);
        imagepng($image);
    ' > "$scratch/decoder.png"
    digest=$(sha256sum "$scratch/decoder.png" | cut -d' ' -f1)
    key=00000000-0000-4000-8000-000000000042

    # shellcheck disable=SC2016
    KUFANG_IMAGE_TAG=previous "${compose[@]}" exec -T web php -r '
        $file = fopen("/var/lib/kufang/private/.decode-lock", "c");
        if (!flock($file, LOCK_EX | LOCK_NB)) exit(1);
        echo "locked\n";
        usleep(5_000_000);
    ' > "$scratch/permit" &
    holder=$!
    for _ in {1..30}; do
        if grep -Fxq locked "$scratch/permit"; then break; fi
        sleep 0.1
    done
    grep -Fxq locked "$scratch/permit"

    local args=(
        --header "Authorization: Bearer $token" --header "X-Content-Sha256: $digest"
        --header 'Content-Type: image/png' --header "Idempotency-Key: $key"
        --data-binary "@$scratch/decoder.png" "$origin/api/v1/intake/evidence"
    )
    read -r status elapsed < <(edge_curl "${args[@]}" --output "$scratch/decoder-error" \
        --dump-header "$scratch/decoder-headers" --write-out '%{http_code} %{time_total}\n')
    [[ $status == 503 ]]
    python3 - "$scratch/decoder-error" "$scratch/decoder-headers" "$elapsed" <<'PY'
import json
import re
import sys
from pathlib import Path

assert 0.9 <= float(sys.argv[3]) < 2.5
assert json.loads(Path(sys.argv[1]).read_text())["error"]["code"] == "RETRYABLE"
headers = Path(sys.argv[2]).read_text().lower()
assert re.search(r"(?m)^retry-after: 1$", headers)
assert re.search(r"(?m)^x-request-id: [0-9a-f-]{36}$", headers)
PY
    [[ $(db_sql stage -c "SELECT count(*) FROM kufang.request_receipt WHERE request_key = '$key'") == 0 ]]
    [[ $(db_sql stage -c "SELECT count(*) FROM kufang.staged_upload WHERE digest = '$digest'") == 0 ]]
    wait "$holder"
    [[ $(edge_curl "${args[@]}" --output "$scratch/evidence" --write-out '%{http_code}') == 201 ]]
    [[ $(edge_curl "${args[@]}" --output "$scratch/evidence-replay" \
        --dump-header "$scratch/evidence-headers" --write-out '%{http_code}') == 201 ]]
    python3 - "$scratch/evidence" "$scratch/evidence-replay" "$digest" <<'PY'
import json
import sys
from pathlib import Path

first, replay = (json.loads(Path(path).read_text()) for path in sys.argv[1:3])
assert first == replay
assert first["data"]["digest"] == sys.argv[3]
PY
    grep -iq '^idempotency-replayed: true' "$scratch/evidence-headers"
    [[ $(db_sql stage -c "SELECT count(*) FROM kufang.staged_upload WHERE digest = '$digest'") == 1 ]]
    "${stage[@]}" logs web > "$scratch/decoder-log"
    grep -Fq 'Image decoder permit exhausted' "$scratch/decoder-log"
    pass "Native intake decoder returned RETRYABLE in ${elapsed}s, logged the wait and accepted one exact-key stage"
}

if ((ingress_only)); then
    verify_intake_decoder
    [[ $(db_sql stage < m6-rollback.sql) == f ]]
    db_sql stage <<'SQL'
ALTER TABLE kufang.m4_export_job ADD COLUMN storage_generation uuid;
WITH actor AS (SELECT id FROM kufang.account WHERE login = 'stage-admin'),
     job AS (
         INSERT INTO kufang.outbox (topic, schema_version, effect_key, actor_id, payload, state, run_after)
         SELECT 'm4_export', 1, 'synthetic-rollback-generation', id, '{}',
             'ready', now() + interval '1 day' FROM actor
         RETURNING id, actor_id
     )
INSERT INTO kufang.m4_export_job (id, owner_id, requested_at, request, scope, admission, outbox_id)
SELECT '00000000-0000-4000-8000-000000000043', actor_id, now(), '{}', '{}', '{}', id FROM job;
SQL
    [[ $(db_sql stage < m6-rollback.sql) == f ]]
    db_sql stage -c "UPDATE kufang.m4_export_job SET progress=100, snapshot='synthetic',
        published_dependencies='{}', manifest='{}', totals='{}', primary_size=1,
        storage_generation='00000000-0000-4000-8000-000000000044'"
    [[ $(db_sql stage < m6-rollback.sql) == t ]]
    web_id=$("${compose[@]}" ps -q web)
    started=$(docker inspect -f '{{.State.StartedAt}}' "$web_id")
    status=0
    "${stage[@]}" rollback previous >"$scratch/refusal" 2>&1 || status=$?
    [[ $status == 2 ]]
    grep -Fq 'M6 export generations exist. Use a matched restore or forward repair.' "$scratch/refusal"
    [[ $(docker inspect -f '{{.State.StartedAt}}:{{.State.Running}}' "$web_id") == "$started:true" ]]
    pass 'Export-generation preflight allows absent and null markers and blocks an old image before stopping web'
    exit 0
fi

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
if ((m4_media)); then
    before=$(db_sql stage -c "$migrations_sql")
    [[ $(db_sql stage -c "SELECT count(*) FROM public.migrations WHERE migration LIKE '%m4_media'") == 1 ]]
fi
"${stage[@]}" rollback previous
assert_release "$previous_id"
[[ $(db_sql stage -c "$migrations_sql") == "$before" ]]
[[ $(db_sql stage -c "SELECT count(*) FROM kufang.account WHERE login = 'stage-after-backup'") == 1 ]]
check_login
pass 'Upgrade and rollback changed all three running image IDs, preserved migrations and data, and kept TLS login working'

if ((m4_media)); then
    item=00000000-0000-4000-8000-000000000001
    place=00000000-0000-4000-8000-000000000002
    gallery=00000000-0000-4000-8000-000000000003
    old_cover=00000000-0000-4000-8000-000000000004
    new_cover=00000000-0000-4000-8000-000000000005
    csrf=$(python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["csrfToken"])' < "$scratch/body")
    # Upload genuine image bytes through M3, then reproduce the legacy intake
    # association writes while the M4 migration is still recorded.
    for color in 1 2; do
        # shellcheck disable=SC2016
        KUFANG_IMAGE_TAG=previous "${compose[@]}" exec -T web php -r '
            $image = imagecreatetruecolor(8, 8);
            imagefill($image, 0, 0, (int) $argv[1]);
            imagepng($image);
        ' "$color" > "$scratch/image-$color.png"
        digest=$(sha256sum "$scratch/image-$color.png" | cut -d' ' -f1)
        [[ $(edge_curl --cookie "$scratch/cookies" --header "X-CSRF-Token: $csrf" \
            --header "X-Content-Sha256: $digest" --header 'Content-Type: image/png' \
            --header "Idempotency-Key: 00000000-0000-4000-8000-00000000000$color" \
            --data-binary "@$scratch/image-$color.png" --output "$scratch/upload" \
            --write-out '%{http_code}' "$origin/api/v1/uploads") == 201 ]]
        if [[ $color == 1 ]]; then old_digest=$digest; else new_digest=$digest; fi
    done
    db_sql stage <<SQL
BEGIN;
INSERT INTO kufang.unit (code, label, quantity_scale) VALUES ('synthetic-each', '合成', 0);
INSERT INTO kufang.item (id, name, base_unit, tracking) VALUES ('$item', 'Synthetic media item', 'synthetic-each', 'none');
INSERT INTO kufang.item_code VALUES ('SYN-M4-REACTIVATION', '$item', true);
INSERT INTO kufang.place (id, code, label, kind, storable) VALUES ('$place', 'SYN-M4', 'Synthetic temple', 'temple', false);
INSERT INTO kufang.attachment (id, digest, item_id, place_id, role, required, filename) VALUES
    ('$gallery', '$old_digest', '$item', '$place', 'gallery', false, 'gallery.png'),
    ('$old_cover', '$old_digest', '$item', NULL, 'cover', false, 'old.png');
UPDATE kufang.attachment SET detached = true WHERE id = '$old_cover';
INSERT INTO kufang.attachment (id, digest, item_id, role, required, filename)
    VALUES ('$new_cover', '$new_digest', '$item', 'cover', false, 'new.png');
COMMIT;
SQL
    [[ $(db_sql stage -c 'SELECT (SELECT count(*) FROM kufang.m4_media_scope) + (SELECT count(*) FROM kufang.m4_media_item_attachment)') == 0 ]]
    pass 'M4 activated, rolled back to the M3 image with migrations intact, and accepted M3 media writes'

    "${stage[@]}" up candidate
    assert_release "$candidate_id"
    check_login
    gallery_path=$origin/api/v1/items/$item/media
    retained_path=$origin/api/v1/attachments/$old_cover/retained/original
    gallery_status=$(edge_curl --cookie "$scratch/cookies" --output "$scratch/gallery" --write-out '%{http_code}' "$gallery_path")
    retained_status=$(edge_curl --cookie "$scratch/cookies" --output "$scratch/retained" --write-out '%{http_code}' "$retained_path")
    printf 'After forward activation: all-scopes HTTP %s, retained cover HTTP %s\n' "$gallery_status" "$retained_status"
    [[ $gallery_status == 200 ]]
    python3 - "$place" "$gallery" "$new_cover" "$old_cover" "$retained_status" "$scratch/gallery" <<'PYTHON'
import json
import sys
from pathlib import Path

place, gallery, new_cover, old_cover, retained_status, path = sys.argv[1:]
scopes = {scope["placeId"]: scope for scope in json.loads(Path(path).read_bytes())["data"]["scopes"]}
print(f"Scoped gallery present: {place in scopes}. Retained cover HTTP: {retained_status}.")
assert place in scopes, "M3 gallery scope missing from all-scopes media"
assert [row["id"] for row in scopes[place]["gallery"]] == [gallery]
assert scopes[None]["cover"]["id"] == new_cover
assert [row["id"] for row in scopes[None]["retained"]] == [old_cover]
assert retained_status == "200"
PYTHON
    cmp "$scratch/image-1.png" "$scratch/retained"
    [[ $(db_sql stage -c "SELECT position FROM kufang.m4_media_item_attachment WHERE attachment_id = '$gallery'") == 1 ]]
    pass 'Forward activation exposes the M3 gallery and the superseded cover original'

    "${stage[@]}" migrate
    edge_curl --fail --cookie "$scratch/cookies" "$gallery_path" > "$scratch/gallery-again"
    edge_curl --fail --cookie "$scratch/cookies" "$retained_path" > "$scratch/retained-again"
    cmp "$scratch/gallery" "$scratch/gallery-again"
    cmp "$scratch/retained" "$scratch/retained-again"
    pass 'Repeated activation preserves the media layout, scope versions and retained bytes'
fi

"${stage[@]}" down
docker volume inspect "${project}_postgres" "${project}_media" >/dev/null
restore_cidr=10.235.88.0/24
create_edge "$restore_cidr" "$restore_project" "$restore_edge"
docker network disconnect "$edge" "$traefik"
docker network connect --gw-priority=-1 "$restore_edge" "$traefik"
KUFANG_PROJECT=$restore_project KUFANG_DB_SUBNET=10.235.87.0/24 \
    KUFANG_EDGE_NETWORK=$restore_edge KUFANG_EDGE_CIDR=$restore_cidr "${recovered[@]}" init
"${recovered[@]}" restore "$backup"
[[ $(db_sql recovered -c "$digest_sql") == "$backup_digest" ]]
[[ $(db_sql recovered -c "SELECT count(*) FROM kufang.account WHERE login = 'stage-after-backup'") == 0 ]]
"${recovered[@]}" up previous
check_login
pass 'Backup restored into a separate fresh project, with matching accounts, grants, audit and working TLS login'
