#!/bin/sh
set -eu
psql --no-psqlrc -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<'SQL'
CREATE ROLE p3a_app LOGIN NOINHERIT;
CREATE ROLE p3a_worker LOGIN NOINHERIT;
CREATE ROLE p3b_queue LOGIN INHERIT;
CREATE ROLE p3b_operator LOGIN NOINHERIT;
CREATE ROLE p3a_reader LOGIN NOINHERIT;
GRANT kufang_app TO p3a_app;
GRANT kufang_worker TO p3a_worker;
GRANT kufang_app, kufang_worker TO p3b_queue;
GRANT USAGE ON SCHEMA kufang TO p3b_operator;
GRANT SELECT (id, auth_rev) ON kufang.account TO p3b_operator;
GRANT UPDATE (password_hash, auth_rev, enabled) ON kufang.account TO p3b_operator;
GRANT SELECT (token_digest, account_id) ON kufang.auth_session TO p3b_operator;
GRANT UPDATE (token_digest), DELETE ON kufang.auth_session TO p3b_operator;
GRANT INSERT ON kufang.audit TO p3b_operator;
GRANT USAGE ON SEQUENCE kufang.audit_id_seq TO p3b_operator;
GRANT USAGE ON SCHEMA kufang TO p3a_reader;
GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO p3a_reader;
ALTER ROLE p3a_reader SET default_transaction_read_only TO on;
ALTER ROLE p3b_operator SET search_path TO kufang, public;
ALTER ROLE p3a_reader SET search_path TO kufang, public;
ALTER ROLE p3a_reader SET timezone TO 'UTC';

-- Draft removal and cancellation must commit together. The trigger delegates
-- just this transition to the existing worker role without granting the web
-- role permission to update outbox rows.
CREATE FUNCTION kufang.cancel_removed_draft_jobs() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path TO pg_catalog AS $cancel$
BEGIN
  -- The canonical transition guard requires ready jobs to pass through
  -- leased. This intermediate state remains private to the deleting transaction.
  UPDATE kufang.outbox SET state='leased', lease_token=gen_random_uuid(),
      lease_until=statement_timestamp()
    WHERE topic='draft_post' AND schema_version=1 AND actor_id=NEW.owner_id
      AND payload->>'draftId'=NEW.id::text AND state='ready';
  UPDATE kufang.outbox SET state='failed', error_code='STALE_VERSION',
      lease_token=NULL, lease_until=NULL
    WHERE topic='draft_post' AND schema_version=1 AND actor_id=NEW.owner_id
      AND payload->>'draftId'=NEW.id::text AND state='leased';
  RETURN NEW;
END;
$cancel$;
ALTER FUNCTION kufang.cancel_removed_draft_jobs() OWNER TO kufang_worker;
REVOKE ALL ON FUNCTION kufang.cancel_removed_draft_jobs() FROM PUBLIC;
CREATE TRIGGER cancel_removed_draft_jobs AFTER UPDATE OF removed ON kufang.draft
  FOR EACH ROW WHEN (NEW.removed AND NOT OLD.removed)
  EXECUTE FUNCTION kufang.cancel_removed_draft_jobs();
SQL
