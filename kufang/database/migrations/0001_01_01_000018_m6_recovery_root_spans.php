<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000018_m6_recovery_root_spans.sql'));
    }

    public function down(): void
    {
        throw new LogicException('Restore the matched pre-upgrade recovery set to remove recovery root spans.');
    }
};
