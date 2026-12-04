#!/usr/bin/env bash
set -euo pipefail

psql -X --set ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<'SQL'
\getenv runtime_password P3A_RUNTIME_PASSWORD
\getenv read_password P3A_READ_PASSWORD
CREATE ROLE p3a_runtime LOGIN NOINHERIT PASSWORD :'runtime_password';
GRANT kufang_app TO p3a_runtime;
CREATE ROLE p3a_reader LOGIN PASSWORD :'read_password';
GRANT USAGE ON SCHEMA kufang TO p3a_reader;
GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO p3a_reader;
ALTER ROLE p3a_reader SET default_transaction_read_only = on;
ALTER ROLE p3a_reader SET search_path TO kufang, public;
ALTER ROLE p3a_reader SET timezone TO 'UTC';
ALTER ROLE p3a_owner SET search_path TO kufang, public;
ALTER ROLE p3a_owner SET timezone TO 'UTC';
SQL
