\set ON_ERROR_STOP on

BEGIN;
SELECT format('CREATE ROLE %I NOLOGIN', wanted.name)
FROM (VALUES ('kufang_app'), ('kufang_worker'), ('kufang_runtime'), ('kufang_migration'),
    ('kufang_operator'), ('kufang_backup'), ('kufang_worker_runtime'), ('kufang_draft_worker')) AS wanted(name)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = wanted.name)
\gexec

\getenv runtime kufang_runtime
\getenv migration kufang_migration
\getenv operator kufang_operator
\getenv backup kufang_backup
\getenv worker kufang_worker
\getenv draft_worker kufang_draft_worker
ALTER ROLE kufang_runtime LOGIN NOINHERIT PASSWORD :'runtime';
ALTER ROLE kufang_migration LOGIN NOINHERIT PASSWORD :'migration';
ALTER ROLE kufang_operator LOGIN NOINHERIT PASSWORD :'operator';
ALTER ROLE kufang_backup LOGIN NOINHERIT PASSWORD :'backup';
ALTER ROLE kufang_worker_runtime LOGIN NOINHERIT PASSWORD :'worker';
ALTER ROLE kufang_draft_worker LOGIN INHERIT PASSWORD :'draft_worker';

GRANT kufang_app TO kufang_runtime WITH INHERIT FALSE, SET TRUE;
GRANT kufang_worker TO kufang_worker_runtime WITH INHERIT FALSE, SET TRUE;
GRANT kufang_app, kufang_worker TO kufang_draft_worker WITH INHERIT TRUE, SET TRUE;

\if :disposable
SELECT format('CREATE ROLE %I NOLOGIN', wanted.name)
FROM (VALUES ('fixture_owner'), ('oracle_reader')) AS wanted(name)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = wanted.name)
\gexec

\getenv fixture kufang_fixture
\getenv oracle kufang_oracle
ALTER ROLE fixture_owner LOGIN INHERIT PASSWORD :'fixture';
ALTER ROLE oracle_reader LOGIN NOINHERIT PASSWORD :'oracle';
GRANT kufang_migration TO fixture_owner WITH INHERIT TRUE, SET TRUE;
GRANT kufang_app, kufang_worker TO fixture_owner WITH INHERIT FALSE, SET TRUE;
GRANT pg_read_all_stats, pg_signal_backend TO fixture_owner;
GRANT SET ON PARAMETER deadlock_timeout TO fixture_owner;
ALTER ROLE oracle_reader SET default_transaction_read_only TO on;
\endif

ALTER ROLE kufang_backup SET default_transaction_read_only TO on;

-- Terse logging suppresses DETAIL, but a primary ERROR can still hold an
-- operator value. Application query failures use the app's allowlisted logger.
SELECT format('ALTER ROLE %I SET log_min_messages TO log', rolname)
FROM pg_roles
WHERE rolname IN ('kufang_runtime', 'kufang_migration', 'kufang_operator',
                  'kufang_backup', 'kufang_worker_runtime', 'kufang_draft_worker', 'fixture_owner')
\gexec

SELECT format('ALTER ROLE %I SET timezone TO %L', rolname, 'UTC'),
       format('ALTER ROLE %I SET search_path TO kufang, public', rolname)
FROM pg_roles
WHERE left(rolname, 7) = 'kufang_' OR rolname IN ('fixture_owner', 'oracle_reader')
\gexec
COMMIT;
