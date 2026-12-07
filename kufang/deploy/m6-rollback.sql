-- Resolve the column without requiring it to exist on a fresh or pre-M6 database.
\set QUIET 1
BEGIN READ ONLY;
SET LOCAL statement_timeout = '15s';

SELECT CASE WHEN EXISTS (
    SELECT FROM pg_catalog.pg_attribute
    WHERE attrelid = to_regclass('kufang.m4_export_job')
      AND attname = 'storage_generation' AND NOT attisdropped
) THEN 'SELECT EXISTS (SELECT FROM kufang.m4_export_job WHERE storage_generation IS NOT NULL)'
  ELSE 'SELECT false' END
\gexec

COMMIT;
