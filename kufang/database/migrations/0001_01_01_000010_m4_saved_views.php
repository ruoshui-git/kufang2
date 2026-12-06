<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL search_path = kufang, public;

            CREATE TABLE saved_view (
                id uuid PRIMARY KEY,
                owner_id uuid NOT NULL REFERENCES account,
                name text COLLATE "C" NOT NULL CHECK (char_length(name) BETWEEN 1 AND 120),
                view text NOT NULL CHECK (view IN ('stock','expiry','locations','damage','loans','movements','counts','activities','reconciliation')),
                query jsonb NOT NULL CHECK (jsonb_typeof(query) = 'object'),
                relative_period integer CHECK (relative_period BETWEEN 1 AND 366),
                version integer NOT NULL DEFAULT 1 CHECK (version > 0),
                removed boolean NOT NULL DEFAULT false
            );
            CREATE UNIQUE INDEX saved_view_active_name ON saved_view (owner_id, name) WHERE NOT removed;
            GRANT SELECT, INSERT ON saved_view TO kufang_app;
            GRANT UPDATE (name, view, query, relative_period, version, removed) ON saved_view TO kufang_app;
            GRANT SELECT ON saved_view TO kufang_backup;
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
                    GRANT ALL ON saved_view TO fixture_owner;
                END IF;
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'oracle_reader') THEN
                    GRANT SELECT ON saved_view TO oracle_reader;
                END IF;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE kufang.saved_view;
            SQL);
    }
};
