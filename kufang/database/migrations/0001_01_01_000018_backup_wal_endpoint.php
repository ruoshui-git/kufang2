<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE kufang.m6_recovery_point
                ADD COLUMN wal_end text CHECK (wal_end ~ '^[0-9A-F]{24}$');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE kufang.m6_recovery_point DROP COLUMN wal_end');
    }
};
