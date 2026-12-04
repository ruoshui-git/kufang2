#!/bin/sh
set -eu
psql --no-psqlrc -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<'SQL'
CREATE ROLE p3a_app LOGIN NOINHERIT;
CREATE ROLE p3a_worker LOGIN NOINHERIT;
CREATE ROLE p3a_reader LOGIN NOINHERIT;
GRANT kufang_app TO p3a_app;
GRANT kufang_worker TO p3a_worker;
GRANT USAGE ON SCHEMA kufang TO p3a_reader;
GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO p3a_reader;
ALTER ROLE p3a_reader SET default_transaction_read_only TO on;
ALTER ROLE p3a_reader SET search_path TO kufang, public;
ALTER ROLE p3a_reader SET timezone TO 'UTC';
SQL
