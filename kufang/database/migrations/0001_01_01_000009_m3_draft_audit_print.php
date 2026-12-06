<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000009_m3_draft_audit_print.sql'));
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE kufang.record_pdf, kufang.display_preference, kufang.signed_receipt_evidence,
                kufang.draft_approval_review, kufang.draft_count_review;
            DROP FUNCTION kufang.retain_print_references();
            DELETE FROM kufang.retained_reference WHERE owner_kind = 'record_pdf';
            ALTER TABLE kufang.draft DROP COLUMN last_saved_at, DROP COLUMN submitted_order;
            SQL);
    }
};
