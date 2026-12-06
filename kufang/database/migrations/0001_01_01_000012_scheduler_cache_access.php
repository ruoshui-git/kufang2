<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The M4 scheduler runs as kufang_worker_runtime. Each schedule:run reads the pause signal from public.cache, and a
// database cache read deletes an expired entry. The worker never writes cache entries, so it gets no INSERT or UPDATE.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('GRANT SELECT, DELETE ON public.cache TO kufang_worker_runtime;');
    }

    public function down(): void
    {
        DB::unprepared('REVOKE SELECT, DELETE ON public.cache FROM kufang_worker_runtime;');
    }
};
