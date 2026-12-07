<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000013_m6_recovery.sql'));
    }

    public function down(): void
    {
        throw new LogicException('Restore the matched pre-upgrade recovery set to remove the recovery journal.');
    }
};
