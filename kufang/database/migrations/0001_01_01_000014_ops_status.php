<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE kufang.scheduler_heartbeat (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                succeeded_at timestamptz NOT NULL
            );

            CREATE VIEW kufang.ops_queue AS
            SELECT count(*) FILTER (WHERE state = 'ready' AND run_after <= statement_timestamp()) AS ready,
                   count(*) FILTER (WHERE state = 'leased') AS leased,
                   count(*) FILTER (WHERE state = 'failed') AS failed,
                   count(*) FILTER (WHERE state = 'leased' AND lease_until <= statement_timestamp()) AS expired_leases,
                   floor(extract(epoch FROM statement_timestamp() - min(CASE
                       WHEN state = 'ready' AND run_after <= statement_timestamp() THEN run_after
                       WHEN state = 'leased' AND lease_until <= statement_timestamp() THEN lease_until
                   END)))::bigint AS oldest_eligible_age
            FROM kufang.outbox;

            GRANT SELECT ON public.migrations TO kufang_runtime, kufang_operator;
            GRANT SELECT ON kufang.ops_queue, kufang.scheduler_heartbeat TO kufang_runtime, kufang_operator;
            GRANT INSERT, SELECT, UPDATE ON kufang.scheduler_heartbeat TO kufang_worker;
            GRANT SELECT ON kufang.scheduler_heartbeat TO kufang_backup;
            GRANT USAGE ON SCHEMA kufang TO kufang_runtime;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP VIEW kufang.ops_queue;
            DROP TABLE kufang.scheduler_heartbeat;
            REVOKE SELECT ON public.migrations FROM kufang_runtime, kufang_operator;
            REVOKE USAGE ON SCHEMA kufang FROM kufang_runtime;
            SQL);
    }
};
