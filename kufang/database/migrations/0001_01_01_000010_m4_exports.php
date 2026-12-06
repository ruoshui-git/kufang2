<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE kufang.m4_export_job (
              id uuid PRIMARY KEY,
              owner_id uuid NOT NULL REFERENCES kufang.account,
              requested_at timestamptz NOT NULL CHECK (isfinite(requested_at)),
              request jsonb NOT NULL CHECK (jsonb_typeof(request) = 'object'),
              scope jsonb NOT NULL CHECK (jsonb_typeof(scope) = 'object'),
              admission jsonb NOT NULL CHECK (jsonb_typeof(admission) = 'object'),
              retry_of uuid REFERENCES kufang.m4_export_job,
              outbox_id bigint NOT NULL UNIQUE REFERENCES kufang.outbox,
              progress smallint NOT NULL DEFAULT 0 CHECK (progress IN (0,10,50,90,100)),
              progress_attempt integer NOT NULL DEFAULT 0 CHECK (progress_attempt BETWEEN 0 AND 5),
              snapshot text,
              published_dependencies jsonb,
              manifest jsonb,
              totals jsonb,
              primary_size integer CHECK (primary_size BETWEEN 1 AND 134217728),
              summary_digest kufang.sha256,
              summary_size integer CHECK (summary_size BETWEEN 1 AND 33554432),
              CHECK ((summary_digest IS NULL) = (summary_size IS NULL)),
              CHECK (num_nonnulls(snapshot, published_dependencies, manifest, totals, primary_size) IN (0,5)),
              CHECK ((progress = 100) = (manifest IS NOT NULL)),
              CHECK (summary_digest IS NULL OR manifest IS NOT NULL)
            );
            CREATE INDEX m4_export_owner_page ON kufang.m4_export_job (owner_id, requested_at DESC, id);

            GRANT SELECT ON kufang.m4_export_job TO kufang_app, kufang_worker, kufang_backup;
            GRANT INSERT (id, owner_id, requested_at, request, scope, admission, retry_of, outbox_id)
              ON kufang.m4_export_job TO kufang_app;
            GRANT UPDATE (progress, progress_attempt, snapshot, published_dependencies, manifest, totals,
              primary_size, summary_digest, summary_size) ON kufang.m4_export_job TO kufang_worker;

            GRANT SELECT (token_digest, account_id, expires_at) ON kufang.auth_session TO kufang_worker;
            GRANT UPDATE (token_digest) ON kufang.auth_session TO kufang_worker;
            GRANT SELECT ON kufang.event_place, kufang.event_line, kufang.allocation, kufang.member,
              kufang.loan, kufang.loan_allocation, kufang.loan_delta, kufang.custody_recovery,
              kufang.serial_presence, kufang.opening_revision, kufang.count_session, kufang.count_scope,
              kufang.count_row, kufang.activity, kufang.activity_type, kufang.activity_place,
              kufang.event_attribution, kufang.person, kufang.person_place, kufang.donor
              TO kufang_worker;

            CREATE FUNCTION kufang.keep_published_export() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF OLD.manifest IS NOT NULL THEN
                RAISE EXCEPTION 'published export is immutable' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END;
            $$;
            CREATE TRIGGER keep_published_export BEFORE UPDATE ON kufang.m4_export_job
              FOR EACH ROW EXECUTE FUNCTION kufang.keep_published_export();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE kufang.m4_export_job;
            DROP FUNCTION kufang.keep_published_export();
            REVOKE SELECT (token_digest, account_id, expires_at), UPDATE (token_digest) ON kufang.auth_session FROM kufang_worker;
            REVOKE SELECT ON kufang.event_place, kufang.event_line, kufang.allocation, kufang.member,
              kufang.loan, kufang.loan_allocation, kufang.loan_delta, kufang.custody_recovery,
              kufang.serial_presence, kufang.opening_revision, kufang.count_session, kufang.count_scope,
              kufang.count_row, kufang.activity, kufang.activity_type, kufang.activity_place,
              kufang.event_attribution, kufang.person, kufang.person_place, kufang.donor
              FROM kufang_worker;
            SQL);
    }
};
