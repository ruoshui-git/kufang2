<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE UPDATE (enabled) ON kufang.account FROM kufang_app;
            GRANT USAGE ON SCHEMA kufang TO kufang_operator, kufang_backup;
            GRANT SELECT (id, auth_rev), UPDATE (auth_rev, enabled, password_hash) ON kufang.account TO kufang_operator;
            GRANT SELECT (account_id, token_digest), UPDATE (token_digest), DELETE ON kufang.auth_session TO kufang_operator;
            GRANT INSERT (actor_id, at, object_type, object_key, action, evidence) ON kufang.audit TO kufang_operator;
            GRANT USAGE ON SEQUENCE kufang.audit_id_seq TO kufang_operator;

            GRANT USAGE ON SCHEMA public TO kufang_runtime, kufang_worker_runtime, kufang_backup;
            GRANT SELECT, INSERT, UPDATE, DELETE ON public.sessions, public.cache, public.cache_locks TO kufang_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE ON public.cache_locks TO kufang_worker_runtime;
            GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO kufang_backup;
            GRANT SELECT ON ALL SEQUENCES IN SCHEMA kufang TO kufang_backup;
            GRANT SELECT ON public.migrations, public.sessions, public.cache, public.cache_locks TO kufang_backup;

            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
                    GRANT USAGE ON SCHEMA kufang TO fixture_owner;
                    GRANT ALL ON ALL TABLES IN SCHEMA kufang TO fixture_owner;
                    GRANT ALL ON ALL SEQUENCES IN SCHEMA kufang TO fixture_owner;
                END IF;
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'oracle_reader') THEN
                    GRANT USAGE ON SCHEMA kufang TO oracle_reader;
                    GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO oracle_reader;
                END IF;
            END
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE SELECT, INSERT, UPDATE, DELETE ON public.sessions, public.cache, public.cache_locks FROM kufang_runtime;
            REVOKE SELECT, INSERT, UPDATE, DELETE ON public.cache_locks FROM kufang_worker_runtime;
            REVOKE SELECT ON public.migrations, public.sessions, public.cache, public.cache_locks FROM kufang_backup;
            REVOKE ALL ON ALL TABLES IN SCHEMA kufang FROM kufang_operator, kufang_backup;
            REVOKE ALL ON ALL SEQUENCES IN SCHEMA kufang FROM kufang_operator, kufang_backup;
            REVOKE USAGE ON SCHEMA kufang FROM kufang_operator, kufang_backup;
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
                    REVOKE ALL ON ALL TABLES IN SCHEMA kufang FROM fixture_owner;
                    REVOKE ALL ON ALL SEQUENCES IN SCHEMA kufang FROM fixture_owner;
                    REVOKE USAGE ON SCHEMA kufang FROM fixture_owner;
                END IF;
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'oracle_reader') THEN
                    REVOKE SELECT ON ALL TABLES IN SCHEMA kufang FROM oracle_reader;
                    REVOKE USAGE ON SCHEMA kufang FROM oracle_reader;
                END IF;
            END
            $$;
            SQL);
    }
};
