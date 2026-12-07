<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE kufang.m4_export_job ADD COLUMN storage_generation uuid,
                ADD CHECK (storage_generation IS NULL OR manifest IS NOT NULL);
            GRANT UPDATE (storage_generation) ON kufang.m4_export_job TO kufang_worker;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
              IF EXISTS (SELECT FROM kufang.m4_export_job WHERE storage_generation IS NOT NULL) THEN
                RAISE EXCEPTION 'M6 export generations require a matched pre-M6 restore';
              END IF;
            END $$;
            ALTER TABLE kufang.m4_export_job DROP COLUMN storage_generation;
            SQL);
    }
};
