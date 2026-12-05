<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('GRANT SELECT ON SEQUENCE public.migrations_id_seq TO kufang_backup');
    }

    public function down(): void
    {
        DB::statement('REVOKE SELECT ON SEQUENCE public.migrations_id_seq FROM kufang_backup');
    }
};
