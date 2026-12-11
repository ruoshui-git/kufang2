\set ON_ERROR_STOP on
BEGIN;
SELECT 'CREATE ROLE kufang_physical LOGIN NOINHERIT'
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'kufang_physical')
\gexec
GRANT CONNECT, TEMPORARY ON DATABASE kufang TO kufang_physical;
GRANT USAGE ON SCHEMA kufang TO kufang_physical;
GRANT pg_read_all_settings TO kufang_physical WITH INHERIT TRUE;
GRANT EXECUTE ON FUNCTION pg_backup_start(text, boolean), pg_backup_stop(boolean),
    pg_switch_wal(), pg_create_restore_point(text), pg_control_system()
    TO kufang_physical;

GRANT SELECT, DELETE ON kufang.m6_media_requirement TO kufang_physical;
GRANT SELECT, INSERT, DELETE ON kufang.m6_recovery_point, kufang.m6_recovery_hold,
    kufang.m6_recovery_root_span TO kufang_physical;
GRANT UPDATE (until_cutoff) ON kufang.m6_recovery_root_span TO kufang_physical;
GRANT UPDATE (created_at) ON kufang.m6_recovery_hold TO kufang_physical;
GRANT SELECT, INSERT, UPDATE, DELETE ON kufang.m6_recovery_catalog TO kufang_physical;
-- The definer has exactly the same access as the journal inventory's owner.
CREATE OR REPLACE FUNCTION kufang.m6_control_inventory(at_time timestamptz)
RETURNS TABLE (path text, digest kufang.sha256, kind text, bytes bigint)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
    SELECT * FROM m6_media_inventory(at_time)
$$;
REVOKE ALL ON FUNCTION kufang.m6_control_inventory(timestamptz) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION kufang.m6_control_inventory(timestamptz) TO kufang_physical;
ALTER ROLE kufang_physical SET timezone = 'UTC';
COMMIT;
