<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE kufang.notification_preference (
                account_id uuid PRIMARY KEY REFERENCES kufang.account,
                push_events boolean NOT NULL DEFAULT false,
                daily_expiry_digest boolean NOT NULL DEFAULT false
            );
            CREATE TABLE kufang.push_device (
                id uuid PRIMARY KEY,
                account_id uuid NOT NULL REFERENCES kufang.account,
                label text NOT NULL CHECK (length(label) BETWEEN 1 AND 120),
                endpoint text NOT NULL CHECK (length(endpoint) <= 2048),
                endpoint_hash kufang.sha256 NOT NULL,
                keys_hash kufang.sha256 NOT NULL,
                public_key text NOT NULL,
                auth_secret text NOT NULL,
                enabled boolean NOT NULL DEFAULT true
            );
            CREATE UNIQUE INDEX push_device_active_endpoint ON kufang.push_device (endpoint_hash) WHERE enabled;
            CREATE INDEX push_device_owner ON kufang.push_device (account_id, id);
            CREATE TABLE kufang.expiry_digest (
                account_id uuid NOT NULL REFERENCES kufang.account,
                site_day date NOT NULL,
                required_places uuid[] NOT NULL,
                expired_rows bigint NOT NULL CHECK (expired_rows >= 0),
                soon_rows bigint NOT NULL CHECK (soon_rows >= 0),
                PRIMARY KEY (account_id, site_day),
                CHECK ((cardinality(required_places) = 0) = (expired_rows = 0 AND soon_rows = 0))
            );
            CREATE TABLE kufang.inbox_notice (
                id uuid PRIMARY KEY,
                account_id uuid NOT NULL REFERENCES kufang.account,
                kind text NOT NULL CHECK (kind IN ('movement', 'correction', 'count', 'export', 'digest')),
                source_key text NOT NULL,
                export_status text CHECK (export_status IN ('ready', 'failed')),
                created_at timestamptz NOT NULL CHECK (isfinite(created_at)),
                read_at timestamptz CHECK (isfinite(read_at)),
                UNIQUE (account_id, kind, source_key),
                CHECK ((kind = 'export') = (export_status IS NOT NULL))
            );
            CREATE INDEX inbox_notice_page ON kufang.inbox_notice (account_id, created_at DESC, id DESC);

            CREATE FUNCTION kufang.enqueue_notification(
                job_topic text, job_key text, actor uuid, scheduled_at timestamptz, body jsonb
            ) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
            BEGIN
                IF job_topic NOT IN ('notification_fanout', 'notification_digest', 'notification_push') THEN
                    RAISE EXCEPTION 'Unsupported notification topic' USING ERRCODE = '23514';
                END IF;
                INSERT INTO outbox (topic, schema_version, effect_key, actor_id, payload, state, run_after)
                    VALUES (job_topic, 1, job_key, actor, body, 'ready', scheduled_at)
                    ON CONFLICT (topic, effect_key) DO NOTHING;
            END;
            $$;
            REVOKE ALL ON FUNCTION kufang.enqueue_notification(text, text, uuid, timestamptz, jsonb) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION kufang.enqueue_notification(text, text, uuid, timestamptz, jsonb) TO kufang_app, kufang_worker;

            GRANT SELECT ON kufang.notification_preference, kufang.inbox_notice, kufang.expiry_digest TO kufang_app, kufang_worker;
            GRANT SELECT (id, account_id, label, endpoint_hash, keys_hash, enabled)
                ON kufang.push_device TO kufang_app;
            GRANT SELECT ON kufang.push_device TO kufang_worker;
            GRANT INSERT ON kufang.notification_preference, kufang.push_device TO kufang_app;
            GRANT UPDATE (push_events, daily_expiry_digest) ON kufang.notification_preference TO kufang_app;
            GRANT UPDATE (account_id) ON kufang.notification_preference TO kufang_worker;
            CREATE TRIGGER notification_preference_owner_immutable
                BEFORE UPDATE OF account_id ON kufang.notification_preference
                FOR EACH ROW EXECUTE FUNCTION kufang.pending_workflow_only();
            GRANT UPDATE (label, enabled) ON kufang.push_device TO kufang_app;
            GRANT UPDATE (read_at) ON kufang.inbox_notice TO kufang_app;
            GRANT INSERT ON kufang.expiry_digest, kufang.inbox_notice TO kufang_worker;
            GRANT UPDATE (enabled) ON kufang.push_device TO kufang_worker;
            GRANT SELECT (token_digest, account_id, expires_at) ON kufang.auth_session TO kufang_worker;
            GRANT SELECT ON kufang.event_place, kufang.allocation,
                kufang.count_session, kufang.count_row, kufang.opening_revision,
                kufang.loan_allocation, kufang.loan_delta, kufang.serial_presence, kufang.custody_recovery TO kufang_worker;
            GRANT UPDATE (token_digest) ON kufang.auth_session TO kufang_worker;

            GRANT SELECT ON kufang.notification_preference, kufang.push_device, kufang.expiry_digest, kufang.inbox_notice TO kufang_backup;
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
                    GRANT ALL ON kufang.notification_preference, kufang.push_device, kufang.expiry_digest, kufang.inbox_notice TO fixture_owner;
                END IF;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION kufang.enqueue_notification(text, text, uuid, timestamptz, jsonb);
            DROP TABLE kufang.inbox_notice, kufang.expiry_digest, kufang.push_device, kufang.notification_preference;
            SQL);
    }
};
