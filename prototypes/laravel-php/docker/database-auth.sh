#!/usr/bin/env bash

# The published loopback fixture port is reached through this network gateway.
# Only the host-side oracle may connect as fixture_owner without a password.
kufang_gateway_hex=$(awk '$2 == "00000000" { print $3; exit }' /proc/net/route)
[[ $kufang_gateway_hex =~ ^[0-9A-Fa-f]{8}$ ]] || exit 1
printf -v kufang_gateway '%d.%d.%d.%d' \
    "0x${kufang_gateway_hex:6:2}" "0x${kufang_gateway_hex:4:2}" \
    "0x${kufang_gateway_hex:2:2}" "0x${kufang_gateway_hex:0:2}"

(
    set -eu
    umask 077
    kufang_fixture_password=$(od -An -N32 -tx1 /dev/urandom | tr -d '[:space:]')
    kufang_operator_password=$(od -An -N32 -tx1 /dev/urandom | tr -d '[:space:]')
    printf '%s\n' "$kufang_fixture_password" > "$PGDATA/kufang-fixture-password"
    printf '%s\n' "$kufang_operator_password" > "$PGDATA/kufang-operator-password"
    psql -X -q -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
ALTER ROLE fixture_owner PASSWORD '$kufang_fixture_password';
ALTER ROLE php_operator PASSWORD '$kufang_operator_password';
SQL
    cat > "$PGDATA/pg_hba.conf" <<EOF
local all fixture_owner trust
host kufang fixture_owner $kufang_gateway/32 trust
host kufang fixture_owner,php_operator all scram-sha-256
host kufang php_runtime,php_worker,php_draft_worker,oracle_reader all trust
host all all all reject
EOF
)
