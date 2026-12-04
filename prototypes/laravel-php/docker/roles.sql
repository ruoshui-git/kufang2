CREATE ROLE php_runtime LOGIN NOINHERIT;
GRANT kufang_app TO php_runtime;
CREATE ROLE php_worker LOGIN NOINHERIT;
GRANT kufang_worker TO php_worker;
CREATE ROLE php_draft_worker LOGIN INHERIT;
GRANT kufang_app, kufang_worker TO php_draft_worker;
CREATE ROLE oracle_reader LOGIN;
GRANT USAGE ON SCHEMA kufang TO oracle_reader;
GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO oracle_reader;
ALTER ROLE oracle_reader SET default_transaction_read_only = on;
ALTER ROLE oracle_reader SET search_path = kufang, public;
ALTER ROLE oracle_reader SET timezone = 'UTC';

-- The web keeps grant revision updates and session management for login/logout.
-- Operator-only lifecycle and password changes use a separate database login.
REVOKE UPDATE (enabled) ON kufang.account FROM kufang_app;
CREATE ROLE php_operator LOGIN NOINHERIT;
GRANT USAGE ON SCHEMA kufang TO php_operator;
GRANT SELECT (id, auth_rev), UPDATE (auth_rev, enabled, password_hash) ON kufang.account TO php_operator;
GRANT SELECT (account_id, token_digest), UPDATE (token_digest) ON kufang.auth_session TO php_operator;
GRANT DELETE ON kufang.auth_session TO php_operator;
GRANT INSERT (actor_id, at, object_type, object_key, action, evidence) ON kufang.audit TO php_operator;
GRANT USAGE ON SEQUENCE kufang.audit_id_seq TO php_operator;
