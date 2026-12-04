#!/usr/bin/env bash
# Synthetic physical WAL cutoff and checked media restore on PostgreSQL 18.7.
set -euo pipefail

repo=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
container="kufang2-p3b-s0-pitr-$$"
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$container" >/dev/null 2>&1 || true
    rm -rf -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

uv run --locked --project "$repo/prototypes/shared" python - "$work" <<'PY'
import sys
from pathlib import Path

from p3a.seeds import png

for n in (1, 2):
    (Path(sys.argv[1]) / f"original-{n}.png").write_bytes(png(n))
PY
first=$(sha256sum "$work/original-1.png")
first=${first%% *}
second=$(sha256sum "$work/original-2.png")
second=${second%% *}

docker run --detach --rm --name "$container" --network none --cpus 1.5 --memory 640m \
    --env POSTGRES_HOST_AUTH_METHOD=trust postgres:18.7-bookworm \
    -c archive_mode=on -c 'archive_command=mkdir -p /tmp/p3b-wal && cp %p /tmp/p3b-wal/%f' >/dev/null

for ((n=0; n<100; n++)); do
    if docker exec --user postgres "$container" pg_isready -q -U postgres &&
       docker exec --user postgres "$container" test -e /tmp/p3b-wal-ready; then
        break
    fi
    if docker exec --user postgres "$container" pg_isready -q -U postgres &&
       docker exec --user postgres "$container" sh -ec 'mkdir -p /tmp/p3b-wal /tmp/p3b-socket /tmp/p3b-live-media'; then
        # The image's temporary initialization server can also accept socket connections.
        if docker exec "$container" test -f /proc/1/comm &&
           [[ $(docker exec "$container" cat /proc/1/comm) == postgres ]]; then
            docker exec --user postgres "$container" touch /tmp/p3b-wal-ready
            break
        fi
    fi
    sleep 0.1
done
docker exec --user postgres "$container" test -e /tmp/p3b-wal-ready

source_psql() {
    docker exec -i --user postgres "$container" psql -X -v ON_ERROR_STOP=1 -U postgres "$@"
}

source_psql -q < "$repo/docs/project/contract/schema.sql"
source_psql -q <<'SQL'
SET search_path TO kufang, public;
INSERT INTO account VALUES ('00000000-0000-4000-8000-000000000001','synthetic-pitr','fixture',true,1);
INSERT INTO unit VALUES ('ea', 'Each', 0);
INSERT INTO place (id,code,label,kind,storable)
VALUES ('00000000-0000-4000-8000-000000000007','PITR-TEMPLE','Synthetic temple','temple',false);
INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at)
VALUES ('00000000-0000-4000-8000-000000000002','00000000-0000-4000-8000-000000000007',
        '00000000-0000-4000-8000-000000000002',
        'PITR','Synthetic recovery room','room',true,'live','2026-08-01T00:00:00Z');
INSERT INTO item (id,name,base_unit,tracking)
VALUES ('00000000-0000-4000-8000-000000000003','Synthetic retained item','ea','none'),
       ('00000000-0000-4000-8000-000000000004','Synthetic later item','ea','none');
SQL

docker exec --user postgres "$container" pg_basebackup -U postgres -D /tmp/p3b-restore -X stream --checkpoint fast
docker cp "$work/original-1.png" "$container:/tmp/p3b-live-media/$first"
docker cp "$work/original-2.png" "$container:/tmp/p3b-live-media/$second"

seed_receipt() {
    source_psql -q -v rid="$1" -v iid="$2" -v hash="$3" -v amount="$4" <<'SQL'
BEGIN;
SET LOCAL search_path TO kufang, public;
INSERT INTO event (kind,effective_at,recorded_at,actor_id)
VALUES ('receipt','2026-10-15T16:00:00Z','2026-10-15T16:00:00Z','00000000-0000-4000-8000-000000000001')
RETURNING id AS eid \gset
INSERT INTO event_place VALUES (:eid,'00000000-0000-4000-8000-000000000002','[]');
INSERT INTO event_line VALUES (:eid,1,:'iid','ea',:amount,1,:amount,'receipt',false);
INSERT INTO allocation VALUES (:eid,1,1,:'iid',NULL,NULL,NULL,:amount);
INSERT INTO holding (item_id,place_id,condition,qty)
VALUES (:'iid','00000000-0000-4000-8000-000000000002','fit',:amount)
RETURNING id AS hid \gset
INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
VALUES (:eid,1,1,'2026-10-15T16:00:00Z',:hid,:amount);
INSERT INTO blob VALUES (:'hash',72,'image/png','2026-10-15T16:00:00Z');
INSERT INTO attachment (id,digest,event_id,role,required,filename)
VALUES (:'rid',:'hash',:eid,'evidence',true,'synthetic.png');
INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
VALUES ('00000000-0000-4000-8000-000000000001','2026-10-15T16:00:00Z','event',:'eid','post',:eid,'{}');
INSERT INTO request_receipt VALUES ('00000000-0000-4000-8000-000000000001','POST /receipts',:'rid',
  :'hash','{}',jsonb_build_object('data',jsonb_build_object('eventId',:'eid')),201);
COMMIT;
SQL
}

seed_receipt 00000000-0000-4000-8000-000000000005 00000000-0000-4000-8000-000000000003 "$first" 3
restore_lsn=$(source_psql -Atc "SELECT pg_create_restore_point('kufang2_p3b_smoke')")
docker exec "$container" tar -C /tmp/p3b-live-media -cf - "$first" > "$work/media.tar"
seed_receipt 00000000-0000-4000-8000-000000000006 00000000-0000-4000-8000-000000000004 "$second" 7
wal_file=$(source_psql -Atc "SELECT pg_walfile_name('$restore_lsn')")
source_psql -Atc "SELECT pg_switch_wal()" >/dev/null
for ((n=0; n<120; n++)); do
    if docker exec "$container" test -f "/tmp/p3b-wal/$wal_file"; then
        break
    fi
    sleep 0.1
done
docker exec "$container" test -f "/tmp/p3b-wal/$wal_file"
[[ $(source_psql -Atc "SELECT count(*) FROM kufang.request_receipt") == 2 ]]
[[ $(source_psql -Atc "SELECT sum(qty) FROM kufang.holding") == 10 ]]

docker exec -i --user postgres "$container" sh -e <<'CONFIG'
test ! -f /tmp/p3b-restore/postmaster.pid
cat >> /tmp/p3b-restore/postgresql.auto.conf <<'PG'
restore_command = 'cp /tmp/p3b-wal/%f %p'
recovery_target_name = 'kufang2_p3b_smoke'
recovery_target_action = 'promote'
archive_mode = off
listen_addresses = ''
unix_socket_directories = '/tmp/p3b-socket'
port = 5433
PG
touch /tmp/p3b-restore/recovery.signal
if ! pg_ctl -D /tmp/p3b-restore -l /tmp/p3b-restore.log -w -t 25 start; then
    cat /tmp/p3b-restore.log >&2
    exit 1
fi
CONFIG

restored_psql() {
    docker exec --user postgres "$container" psql -X -At -v ON_ERROR_STOP=1 -h /tmp/p3b-socket -p 5433 -U postgres "$@"
}
for ((n=0; n<120; n++)); do
    if [[ $(restored_psql -c 'SELECT pg_is_in_recovery()') == f ]]; then
        break
    fi
    sleep 0.1
done
restored=$(restored_psql -c "
    SELECT pg_is_in_recovery(), r.request_key, r.response #>> '{data,eventId}', r.http_status, h.qty,
           a.digest,b.byte_length,(SELECT count(*) FROM kufang.event),(SELECT count(*) FROM kufang.audit)
    FROM kufang.request_receipt r JOIN kufang.attachment a ON a.id=r.request_key AND a.required
    JOIN kufang.blob b ON b.digest=a.digest CROSS JOIN kufang.holding h
")
if [[ $restored != "f|00000000-0000-4000-8000-000000000005|1|201|3|$first|72|1|1" ]]; then
    printf 'Unexpected synthetic restored DB manifest: %s\n' "$restored" >&2
    exit 1
fi
mkdir "$work/restored-media"
tar -C "$work/restored-media" -xf "$work/media.tar"
printf '%s  %s\n' "$first" "$work/restored-media/$first" | sha256sum --check --status
[[ $(wc -c < "$work/restored-media/$first") == 72 ]]
[[ ! -e "$work/restored-media/$second" ]]
mv "$work/restored-media/$first" "$work/missing"
if printf '%s  %s\n' "$first" "$work/restored-media/$first" | sha256sum --check --status 2>/dev/null; then
    printf '%s\n' 'Missing required original unexpectedly verified' >&2
    exit 1
fi
tar -C "$work/restored-media" -xf "$work/media.tar"
printf '%s  %s\n' "$first" "$work/restored-media/$first" | sha256sum --check --status
printf 'PASS physical WAL smoke at %s (retained receipt and exact stock, later receipt excluded, missing original detected and repaired)\n' "$restore_lsn"
