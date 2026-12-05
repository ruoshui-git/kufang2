<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000009_m3_intake_operations.sql'));
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL search_path = kufang, public;
            ALTER TABLE intake_plan_version DROP CONSTRAINT intake_plan_version_schema_version_check,
                ADD CHECK (schema_version = 1);
            DROP INDEX intake_evidence_parent_filename, intake_evidence_operation_parent_filename;
            ALTER TABLE intake_evidence_link DROP CONSTRAINT intake_evidence_one_parent, DROP COLUMN operation_id,
                ADD CHECK (num_nonnulls(collection_id, observation_id, room_id) = 1);
            CREATE UNIQUE INDEX intake_evidence_parent_filename ON intake_evidence_link
                (plan_id, version, collection_id, observation_id, room_id, digest, intake_text_key(filename)) NULLS NOT DISTINCT;
            DROP TABLE intake_operation_observation, intake_operation;

            CREATE OR REPLACE FUNCTION retain_intake_references() RETURNS trigger LANGUAGE plpgsql
            SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
            DECLARE identity text;
            BEGIN
                identity := NEW.plan_id::text || ':' || NEW.version::text;
                IF TG_TABLE_NAME = 'intake_plan_version' THEN
                    INSERT INTO retained_reference
                    SELECT TG_TABLE_NAME, identity, entity.key, id.value::uuid
                    FROM jsonb_each(NEW.scope) entity
                    CROSS JOIN LATERAL jsonb_array_elements_text(entity.value) id
                    ON CONFLICT DO NOTHING;
                ELSE
                    PERFORM capture_references(TG_TABLE_NAME, identity, NEW.snapshot);
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);
    }
};
