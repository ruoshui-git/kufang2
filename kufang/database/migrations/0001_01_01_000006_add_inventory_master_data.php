<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000006_inventory_master_data.sql'));
    }

    public function down(): void
    {
        throw new RuntimeException('M2 master data requires a database backup to roll back to M1.');
    }
};
