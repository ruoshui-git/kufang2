#!/usr/bin/env bash
set -euo pipefail
umask 077
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"

[[ $# == 1 && $1 =~ ^kufang2-m[46]-[a-z0-9_-]+-disposable-db-1$ ]] || {
    echo "Usage: $0 DISPOSABLE_M4_OR_M6_POSTGRES_CONTAINER" >&2
    exit 2
}
source_db=$1
export FIXTURE_DOCKER
FIXTURE_DOCKER=$(command -v docker)
[[ $(docker inspect --format '{{index .Config.Labels "com.docker.compose.service"}}' "$source_db") == db ]]
[[ $(docker exec "$source_db" printenv KUFANG_DISPOSABLE) == 1 ]]
postgres_image=$(docker inspect --format '{{.Image}}' "$source_db")

scratch=$(mktemp -d)
export FIXTURE_CONTAINER=${source_db%-disposable-db-1}-rollback-db
export FIXTURE_CALLS=$scratch/calls
export KUFANG_DEPLOY_DIR=$scratch/deploy
export KUFANG_PROJECT=kufang2-m4-rollback-fixture KUFANG_PUBLIC_HOST=rollback.kufang.test
export KUFANG_EDGE_TRAEFIK=synthetic-traefik KUFANG_EDGE_CIDR=10.235.95.0/24 KUFANG_DB_SUBNET=10.235.96.0/24

cleanup() {
    local result=$?
    "$FIXTURE_DOCKER" rm -fv "$FIXTURE_CONTAINER" >/dev/null || result=1
    rm -rf -- "$scratch"
    exit "$result"
}
docker run -d --name "$FIXTURE_CONTAINER" --network none --memory=384m --memory-swap=384m --cpus=0.5 \
    -e POSTGRES_HOST_AUTH_METHOD=trust "$postgres_image" >/dev/null
trap cleanup EXIT

sql() {
    "$FIXTURE_DOCKER" exec -i "$FIXTURE_CONTAINER" psql -h 127.0.0.1 -U postgres -XqAt -v ON_ERROR_STOP=1 "$@"
}

for _ in {1..30}; do
    if docker exec "$FIXTURE_CONTAINER" pg_isready -h 127.0.0.1 -U postgres >/dev/null; then break; fi
    sleep 1
done
sql -c 'CREATE EXTENSION btree_gist; CREATE EXTENSION pg_trgm; CREATE ROLE kufang_migration;'
docker exec "$source_db" sh -ec '
    export PGPASSWORD=$POSTGRES_PASSWORD
    exec pg_dump --no-password -U "$POSTGRES_USER" -d kufang --schema-only --schema=kufang --no-owner --no-acl
' | sql
sql -c 'GRANT USAGE ON SCHEMA kufang TO kufang_migration;
        GRANT SELECT ON kufang.attachment TO kufang_migration;
        GRANT SELECT, INSERT ON kufang.m4_media_item_attachment, kufang.m4_media_scope TO kufang_migration;'

# Stub container/image operations. Guard queries reach the real fixture schema.
mkdir "$scratch/bin"
cat > "$scratch/bin/docker" <<'DOCKER'
#!/usr/bin/env bash
set -euo pipefail
case "$1 $2" in
    'image inspect') printf 'P3B_PROFILE=production\n' ;;
    'network ls') printf 'edge-id\n' ;;
    'network inspect')
        cat <<'JSON'
[{"Id":"edge-id","Name":"kufang-v2-edge","Driver":"bridge","Scope":"local","Internal":true,"EnableIPv6":false,"Labels":{"net.kufang.edge-project":"kufang2-m4-rollback-fixture"},"IPAM":{"Config":[{"Subnet":"10.235.95.0/24"}]},"Containers":{"traefik-id":{"IPv4Address":"10.235.95.2/24","IPv6Address":""}}}]
JSON
        ;;
    'container inspect')
        printf '%s\n' '[{"Id":"traefik-id","Name":"/synthetic-traefik","State":{"Running":true},"Config":{}}]'
        ;;
    'run --rm')
        case " $* " in
            *:m3\ *) printf '0 0 0\n' ;;
            *:m4\ *) printf '1 0 0\n' ;;
            *:m6\ *) printf '1 1 1\n' ;;
            *) exit 1 ;;
        esac ;;
    'compose --env-file')
        shift 7
        printf '%s\n' "$*" >> "$FIXTURE_CALLS"
        case "$1" in
            exec)
                [[ ${FIXTURE_SQL_FAILURE:-0} == 0 ]]
                "$FIXTURE_DOCKER" exec -i "$FIXTURE_CONTAINER" psql -h 127.0.0.1 -U postgres -XqAt -v ON_ERROR_STOP=1 ;;
            stop)
                if [[ ${FIXTURE_LATE_WRITE:-0} == 1 ]]; then
                    "$FIXTURE_DOCKER" exec "$FIXTURE_CONTAINER" psql -h 127.0.0.1 -U postgres -XqAt -v ON_ERROR_STOP=1 \
                        -c 'UPDATE kufang.m4_media_scan SET horizon_seconds = 60'
                fi ;;
            ps) printf 'synthetic-db-id\n' ;;
            up|run) ;;
            *) exit 1 ;;
        esac ;;
    *) exit 1 ;;
esac
DOCKER
chmod 700 "$scratch/bin/docker"
export PATH=$scratch/bin:$PATH
deploy=${KUFANG_VERIFY_DEPLOY_SCRIPT:-./deploy.sh}
"$deploy" init

sql <<'SQL'
INSERT INTO kufang.m4_media_scan DEFAULT VALUES;
INSERT INTO kufang.account (id, login, password_hash)
VALUES ('00000000-0000-4000-8000-000000000001', 'synthetic-rollback', 'synthetic-verifier');
SQL

activate_m4() {
    printf 'm4\n' > "$KUFANG_DEPLOY_DIR/image-tag"
    : > "$FIXTURE_CALLS"
}

refuses() {
    local reason=$1 status=0
    shift
    "$deploy" "$@" > "$scratch/output" 2>&1 || status=$?
    if [[ $status != 2 ]] || ! grep -Fq "$reason" "$scratch/output" ||
        ! grep -Fq 'Restore the matched pre-M4 release' "$scratch/output" ||
        [[ $(cat "$KUFANG_DEPLOY_DIR/image-tag") != m4 ]] || grep -q '^up .* web$' "$FIXTURE_CALLS"; then
        printf 'Expected refusal for %s (exit %s)\n' "$*" "$status" >&2
        cat "$scratch/output" >&2
        exit 1
    fi
}

activate_m4
"$deploy" rollback m3
[[ $(cat "$KUFANG_DEPLOY_DIR/image-tag") == m3 ]]
grep -q '^up .* web$' "$FIXTURE_CALLS"
echo 'PASS image-only rollback with just the inert scan singleton'

activate_m4
sql <<'SQL'
INSERT INTO kufang.expiry_digest (account_id, site_day, required_places, expired_rows, soon_rows)
VALUES ('00000000-0000-4000-8000-000000000001', '2026-10-15', '{}', 0, 0);
SQL
refuses 'M4-only data exists' rollback m3
if grep -q '^stop ' "$FIXTURE_CALLS"; then
    echo 'Preflight refusal stopped app services' >&2
    exit 1
fi
echo 'PASS scheduler-only digest row blocks rollback before stopping live writers'

sql -c 'DELETE FROM kufang.expiry_digest'
activate_m4
sql >/dev/null <<'SQL'
SELECT kufang.m4_enqueue_media('m4_media_derivative', 'synthetic-preview',
    '00000000-0000-4000-8000-000000000001', now(), '{"profile":"preview"}', NULL);
SQL
refuses 'M4-only data exists' rollback m3
refuses 'M4-only data exists' up m3
"$deploy" rollback m4
echo 'PASS scheduler-only outbox row blocks both pre-M4 activation commands and permits an M4 target'

sql -c "DELETE FROM kufang.outbox WHERE effect_key = 'synthetic-preview'"
activate_m4
sql <<'SQL'
BEGIN;
INSERT INTO kufang.unit_category VALUES ('legacy', 'Synthetic unit category');
INSERT INTO kufang.unit VALUES ('synthetic-each', '合成', 0);
INSERT INTO kufang.item (id, name, base_unit, tracking)
VALUES ('00000000-0000-4000-8000-000000000002', 'Synthetic legacy item', 'synthetic-each', 'none');
INSERT INTO kufang.item_code VALUES ('SYN-ROLLBACK', '00000000-0000-4000-8000-000000000002', true);
INSERT INTO kufang.blob VALUES (repeat('a', 64), 1, 'image/png', now());
INSERT INTO kufang.attachment (id, digest, item_id, role, required, filename)
VALUES ('00000000-0000-4000-8000-000000000003', repeat('a', 64),
    '00000000-0000-4000-8000-000000000002', 'gallery', false, 'synthetic.png');
INSERT INTO kufang.m4_media_item_attachment (attachment_id, position)
VALUES ('00000000-0000-4000-8000-000000000003', 1);
COMMIT;
SQL
refuses 'M4-only data exists' rollback m3
echo 'PASS migration-backfilled gallery order blocks rollback on its own'

sql -c 'DELETE FROM kufang.m4_media_item_attachment'
activate_m4
FIXTURE_LATE_WRITE=1 refuses 'M4-only data exists' rollback m3
grep -Fxq 'stop web worker scheduler' "$FIXTURE_CALLS"
echo 'PASS second check detects data committed during shutdown'

activate_m4
FIXTURE_SQL_FAILURE=1 refuses 'Cannot verify M4 rollback safety' rollback m3
echo 'PASS database check failure leaves the image unchanged'
