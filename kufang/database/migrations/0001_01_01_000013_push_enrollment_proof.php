<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE kufang.push_device ADD COLUMN enrollment_digest char(64) UNIQUE;
            GRANT SELECT (enrollment_digest), UPDATE (enrollment_digest) ON kufang.push_device TO kufang_app;
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE kufang.push_device DROP COLUMN enrollment_digest');
    }
};
