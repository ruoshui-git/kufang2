<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000021_m8_category_archive.sql'));
    }

    public function down(): void
    {
        throw new LogicException('Category archival requires a forward migration.');
    }
};
