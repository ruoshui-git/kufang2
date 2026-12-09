<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE kufang.display_preference ADD COLUMN display_density text
                CHECK (display_density IN ('xcompact', 'compact', 'balanced', 'spacious'));
            GRANT UPDATE (display_density) ON kufang.display_preference TO kufang_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE kufang.display_preference DROP COLUMN display_density');
    }
};
