<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL search_path = kufang, public;

            ALTER TABLE attachment DROP CONSTRAINT attachment_role_check;
            ALTER TABLE attachment ADD CONSTRAINT attachment_role_check
                CHECK (role IN ('evidence', 'gallery', 'cover', 'report', 'manual', 'document'));
            ALTER TABLE attachment ADD COLUMN media_optional boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT m4_media_optional CHECK (NOT media_optional OR (NOT required AND (event_id IS NOT NULL OR item_id IS NOT NULL))),
                ADD CONSTRAINT m4_media_document CHECK (role <> 'document' OR item_id IS NOT NULL);
            CREATE TABLE m4_media_item_attachment (
                attachment_id uuid PRIMARY KEY REFERENCES attachment,
                position bigint CHECK (position > 0),
                superseded boolean NOT NULL DEFAULT false,
                CHECK ((position IS NOT NULL) <> superseded)
            );
            INSERT INTO m4_media_item_attachment (attachment_id, superseded)
                SELECT id, true FROM attachment WHERE item_id IS NOT NULL AND role = 'cover' AND detached;
            INSERT INTO m4_media_item_attachment (attachment_id, position)
                SELECT id, row_number() OVER (PARTITION BY item_id, place_id ORDER BY id)
                FROM attachment WHERE item_id IS NOT NULL AND role = 'gallery' AND NOT detached;

            CREATE TABLE m4_media_scope (
                item_id uuid NOT NULL REFERENCES item,
                place_id uuid REFERENCES place,
                version integer NOT NULL CHECK (version > 0),
                UNIQUE NULLS NOT DISTINCT (item_id, place_id)
            );
            INSERT INTO m4_media_scope (item_id, place_id, version)
                SELECT DISTINCT item_id, place_id, 1 FROM attachment WHERE item_id IS NOT NULL;

            CREATE TABLE m4_media_derivation (
                original_digest sha256 NOT NULL REFERENCES blob,
                profile text NOT NULL CHECK (profile IN ('thumbnail', 'preview')),
                outbox_id bigint NOT NULL REFERENCES outbox,
                PRIMARY KEY (original_digest, profile)
            );
            CREATE TABLE m4_media_orphan (
                digest sha256 PRIMARY KEY REFERENCES blob,
                since timestamptz NOT NULL CHECK (isfinite(since)),
                reclaimed boolean NOT NULL DEFAULT false
            );
            CREATE TABLE m4_media_scan (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                after_digest sha256,
                horizon_seconds integer CHECK (horizon_seconds > 0)
            );
            INSERT INTO m4_media_scan DEFAULT VALUES;
            CREATE TABLE m4_media_archive_pin (
                export_id uuid NOT NULL,
                digest sha256 NOT NULL REFERENCES blob,
                PRIMARY KEY (export_id, digest)
            );

            CREATE INDEX m4_attachment_digest ON attachment (digest);
            CREATE INDEX m4_attachment_item ON attachment (item_id, place_id) WHERE item_id IS NOT NULL;
            CREATE INDEX m4_attachment_event ON attachment (event_id) WHERE event_id IS NOT NULL;
            CREATE INDEX m4_derivative_digest ON derivative (digest);
            CREATE INDEX m4_stage_digest ON staged_upload (digest, expires_at);
            CREATE INDEX m4_print_digest ON record_pdf (artifact_digest) WHERE artifact_digest IS NOT NULL;
            CREATE INDEX m4_archive_pin_digest ON m4_media_archive_pin (digest);
            CREATE INDEX m4_outbox_cleanup_digest ON outbox ((payload->>'digest'))
                WHERE state IN ('ready','leased') AND topic = 'm4_media_cleanup';
            CREATE INDEX m4_outbox_media_digest ON outbox ((payload->>'originalDigest'))
                WHERE state IN ('ready','leased') AND topic IN ('thumbnail','m4_media_derivative');

            GRANT SELECT, INSERT ON m4_media_scope, m4_media_derivation, m4_media_item_attachment TO kufang_app;
            GRANT UPDATE (position) ON m4_media_item_attachment TO kufang_app;
            GRANT UPDATE (version) ON m4_media_scope TO kufang_app;
            GRANT SELECT, DELETE ON m4_media_orphan TO kufang_app;
            GRANT SELECT, UPDATE (after_digest, horizon_seconds) ON m4_media_scan TO kufang_app, kufang_worker;

            GRANT SELECT ON staged_upload, intake_media, intake_evidence_link, signed_receipt_evidence TO kufang_worker;
            GRANT SELECT (id, version, input) ON draft TO kufang_worker;
            GRANT SELECT ON m4_media_derivation, m4_media_orphan, m4_media_item_attachment TO kufang_worker;
            GRANT INSERT ON m4_media_derivation TO kufang_worker;
            GRANT INSERT, UPDATE (reclaimed) ON m4_media_orphan TO kufang_worker;
            GRANT DELETE ON derivative, m4_media_orphan, m4_media_derivation TO kufang_worker;
            GRANT SELECT, INSERT, DELETE ON m4_media_archive_pin TO kufang_app, kufang_worker;
            GRANT SELECT ON m4_media_scope, m4_media_derivation, m4_media_orphan, m4_media_scan, m4_media_archive_pin, m4_media_item_attachment TO kufang_backup;

            CREATE FUNCTION m4_enqueue_media(topic_name text, effect text, actor uuid, at_time timestamptz, body jsonb, event_ref bigint)
            RETURNS bigint LANGUAGE plpgsql SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
            DECLARE job_id bigint;
            BEGIN
                IF topic_name NOT IN ('m4_media_cleanup', 'm4_media_derivative') OR body IS NULL THEN
                    RAISE EXCEPTION 'Invalid media job' USING ERRCODE = '22023';
                END IF;
                INSERT INTO outbox (topic, schema_version, effect_key, actor_id, event_id, payload, state, run_after)
                VALUES (topic_name, 1, effect, actor, event_ref, body, 'ready', at_time)
                RETURNING id INTO job_id;
                RETURN job_id;
            END;
            $$;
            REVOKE ALL ON FUNCTION m4_enqueue_media(text, text, uuid, timestamptz, jsonb, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION m4_enqueue_media(text, text, uuid, timestamptz, jsonb, bigint) TO kufang_app, kufang_worker;
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
                    GRANT ALL ON m4_media_scope, m4_media_derivation, m4_media_orphan, m4_media_scan, m4_media_archive_pin, m4_media_item_attachment TO fixture_owner;
                END IF;
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'oracle_reader') THEN
                    GRANT SELECT ON m4_media_scope, m4_media_derivation, m4_media_orphan, m4_media_scan, m4_media_archive_pin, m4_media_item_attachment TO oracle_reader;
                END IF;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL search_path = kufang, public;
            DROP TABLE m4_media_archive_pin, m4_media_scan, m4_media_orphan, m4_media_derivation, m4_media_scope, m4_media_item_attachment;
            DROP INDEX m4_attachment_digest, m4_attachment_item, m4_attachment_event, m4_derivative_digest,
                m4_stage_digest, m4_print_digest, m4_outbox_cleanup_digest, m4_outbox_media_digest;
            DROP FUNCTION m4_enqueue_media(text, text, uuid, timestamptz, jsonb, bigint);
            ALTER TABLE attachment DROP COLUMN media_optional,
                DROP CONSTRAINT attachment_role_check, DROP CONSTRAINT m4_media_document,
                ADD CONSTRAINT attachment_role_check
                    CHECK (role IN ('evidence', 'gallery', 'cover', 'report', 'manual'));
            REVOKE DELETE ON derivative FROM kufang_worker;
            SQL);
    }
};
