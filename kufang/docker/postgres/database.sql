\set ON_ERROR_STOP on

BEGIN;
ALTER DATABASE :"DBNAME" OWNER TO kufang_migration;
ALTER DATABASE :"DBNAME" SET timezone TO 'UTC';
REVOKE ALL ON DATABASE :"DBNAME" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"DBNAME" TO kufang_runtime, kufang_operator, kufang_backup,
    kufang_worker_runtime, kufang_draft_worker;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public;
CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;
\if :disposable
-- The bootstrap-owned namespace is the hook admission marker.
CREATE SCHEMA IF NOT EXISTS kufang_disposable AUTHORIZATION kufang_bootstrap;
GRANT CONNECT ON DATABASE :"DBNAME" TO fixture_owner, oracle_reader;
GRANT TEMPORARY ON DATABASE :"DBNAME" TO fixture_owner;
\endif
COMMIT;
