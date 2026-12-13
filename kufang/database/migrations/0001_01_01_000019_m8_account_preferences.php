<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/sql/000019_m8_account_preferences.sql'));
    }

    public function down(): void
    {
        throw new LogicException('Account preferences require a forward migration.');
    }
};
