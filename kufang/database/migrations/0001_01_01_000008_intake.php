<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000008_intake.sql'));
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE SELECT (enabled) ON kufang.account FROM kufang_operator;
            DROP TABLE kufang.intake_media, kufang.intake_evidence_link, kufang.intake_opening_observation,
                kufang.intake_opening, kufang.intake_observation_revision, kufang.intake_observation,
                kufang.intake_collection_revision, kufang.intake_collection, kufang.intake_plan_approval,
                kufang.intake_plan_version, kufang.intake_plan, kufang.intake_token;
            DROP INDEX IF EXISTS kufang.intake_stage_actor_digest;
            DROP FUNCTION IF EXISTS kufang.revoke_intake_token_once(), kufang.retain_intake_references(), kufang.advance_intake_revision(), kufang.intake_text_key(text);
            DELETE FROM kufang.retained_reference WHERE owner_kind IN ('intake_plan_version', 'intake_observation_revision');
            ALTER TABLE kufang.opening_revision DROP CONSTRAINT opening_revision_room_id_event_id_key;
            ALTER TABLE kufang.attachment DROP CONSTRAINT attachment_role_check, DROP CONSTRAINT intake_manual_parent,
                ADD CHECK (role IN ('evidence','gallery','cover','report'));
            SQL);
    }
};
