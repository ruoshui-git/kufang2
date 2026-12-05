<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE UPDATE (enabled) ON kufang.account FROM kufang_app;
            GRANT INSERT (id, login, password_hash) ON kufang.account TO kufang_operator;

            CREATE FUNCTION kufang.create_first_admin(
                account_id uuid, account_login text, account_hash text, audit_reason text
            ) RETURNS boolean
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'First administrator requires read committed isolation';
                END IF;
                IF account_login IS NULL OR account_login = '' OR account_login <> lower(account_login COLLATE "C")
                    OR account_hash IS NULL OR account_hash NOT LIKE '$argon2id$%'
                    OR audit_reason IS NULL OR btrim(audit_reason) = '' THEN
                    RAISE EXCEPTION 'Invalid first administrator input';
                END IF;

                -- Conflicts with itself and with the row-exclusive lock of an ordinary INSERT.
                -- At read committed, the volatile function sees the winner after acquiring the lock.
                LOCK TABLE kufang.account IN SHARE ROW EXCLUSIVE MODE;
                IF EXISTS (SELECT 1 FROM kufang.account) THEN
                    RETURN false;
                END IF;

                INSERT INTO kufang.account (id, login, password_hash)
                    VALUES (account_id, account_login, account_hash);
                INSERT INTO kufang.capability (account_id, name, place_id, mode)
                    SELECT account_id, grant_name, NULL, 'direct'
                    FROM (VALUES ('catalog_read'), ('catalog_write'), ('manage_grants'), ('manage_people'),
                        ('read'), ('receipt'), ('issue'), ('dispose'), ('transfer'), ('lend'), ('settle'),
                        ('damage'), ('repair'), ('count'), ('adjust'), ('correct'), ('recover_custody'),
                        ('backdate'), ('commission'), ('retire_place'), ('approve'), ('report'), ('attach'),
                        ('manage_places'), ('open_stock')) AS grants(grant_name);
                INSERT INTO kufang.audit (actor_id, at, object_type, object_key, action, evidence)
                    VALUES (NULL, clock_timestamp(), 'account', account_id::text, 'account_create',
                            jsonb_build_object('operator', session_user, 'reason', audit_reason));
                RETURN true;
            END;
            $$;
            REVOKE ALL ON FUNCTION kufang.create_first_admin(uuid, text, text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION kufang.create_first_admin(uuid, text, text, text) TO kufang_operator;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION kufang.create_first_admin(uuid, text, text, text);
            REVOKE INSERT (id, login, password_hash) ON kufang.account FROM kufang_operator;
            SQL);
    }
};
