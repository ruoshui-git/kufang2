<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The M4 scheduler runs as kufang_worker_runtime; schedule:run reads and clears its interrupt signal in public.cache.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('GRANT SELECT, INSERT, UPDATE, DELETE ON public.cache TO kufang_worker_runtime;');
    }

    public function down(): void
    {
        DB::unprepared('REVOKE SELECT, INSERT, UPDATE, DELETE ON public.cache FROM kufang_worker_runtime;');
    }
};
