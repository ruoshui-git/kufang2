<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT SELECT (id, parent_id, label) ON kufang.category TO kufang_worker;
            GRANT SELECT (code, target_kind, target_id, kind) ON kufang.scan_identifier TO kufang_worker;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE SELECT (code, target_kind, target_id, kind) ON kufang.scan_identifier FROM kufang_worker;
            REVOKE SELECT (id, parent_id, label) ON kufang.category FROM kufang_worker;
            SQL);
    }
};
