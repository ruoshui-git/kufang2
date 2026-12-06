<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL search_path = kufang, public;
            GRANT SELECT ON allocation, loan, loan_allocation, loan_delta, serial_presence, custody_recovery,
                event_line, event_place, opening_revision, member, activity, activity_place, activity_type,
                event_attribution, count_session, count_row, count_scope TO kufang_worker;
            GRANT SELECT (token_digest, account_id, expires_at) ON auth_session TO kufang_worker;
            GRANT UPDATE (token_digest) ON auth_session TO kufang_worker;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL search_path = kufang, public;
            REVOKE SELECT ON allocation, loan, loan_allocation, loan_delta, serial_presence, custody_recovery,
                event_line, event_place, opening_revision, member, activity, activity_place, activity_type,
                event_attribution, count_session, count_row, count_scope FROM kufang_worker;
            REVOKE SELECT (token_digest, account_id, expires_at) ON auth_session FROM kufang_worker;
            REVOKE UPDATE (token_digest) ON auth_session FROM kufang_worker;
            SQL);
    }
};
