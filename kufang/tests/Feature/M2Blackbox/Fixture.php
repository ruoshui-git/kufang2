<?php

namespace Tests\Feature\M2Blackbox;

use PDO;
use RuntimeException;

/** Synthetic fixtures for the disposable M1 HTTP and PostgreSQL harness. */
final class Fixture
{
    public const ADMIN = 150;

    public const WEST = 152;

    public const EAST = 154;

    public const OTHER_ADMIN = 156;

    public const GRANTEE = 158;

    public const WEST_TEMPLE = 210;

    public const EAST_TEMPLE = 220;

    public const ROOM = 211;

    public const OTHER_ROOM = 221;

    public const SHELF = 212;

    public const COMMISSIONING = 213;

    public const RETIRED = 214;

    public const PLAIN = 230;

    public const LOT = 231;

    public const SERIAL = 232;

    public const MEMBER = 240;

    public const NOW = '2026-10-15T16:00:00.000000Z';

    public const EARLIER = '2026-10-12T16:00:00.000000Z';

    public const LATER = '2026-10-15T16:01:00.000000Z';

    public readonly PDO $db;

    public function __construct()
    {
        $this->db = \fixtureDb();
        $this->db->exec('SET search_path = kufang, public');
    }

    public function reset(): void
    {
        if ($this->db->query("SELECT to_regnamespace('kufang_disposable')::text")->fetchColumn() !== 'kufang_disposable') {
            throw new RuntimeException('The M2 black-box suite requires a disposable PostgreSQL database.');
        }
        $this->db->exec('TRUNCATE scan_identifier, scan_reservation, deleted_identity, retained_reference');
        $this->db->exec(<<<'SQL'
            TRUNCATE account, place, unit, item, member, donor, auth_limit, blob, event, holding, audit, outbox
                RESTART IDENTITY CASCADE;
            INSERT INTO unit (code,label,quantity_scale) VALUES ('m2ea','M2 Each',0);
            SQL);

        foreach ([self::ADMIN, self::WEST, self::EAST, self::OTHER_ADMIN, self::GRANTEE] as $actor) {
            $this->sql("INSERT INTO account (id,login,password_hash) VALUES (?,?,'unused fixture')", [\uid($actor), 'm2-fixture-'.$actor]);
            [$session, $csrf] = \tokens($actor);
            $this->sql("INSERT INTO auth_session VALUES (?,?,1,?,'2027-01-01Z')", [
                hash('sha256', $session), \uid($actor), hash('sha256', $csrf),
            ]);
        }
        foreach ([self::ADMIN, self::OTHER_ADMIN] as $actor) {
            $this->grant($actor, [
                'catalog_read', 'catalog_write', 'manage_grants', 'read', 'backdate', 'receipt', 'issue',
                'transfer', 'dispose', 'lend', 'settle', 'count', 'adjust', 'correct', 'retire_place', 'report',
            ]);
        }
        $this->place(self::WEST_TEMPLE, null, 'temple');
        $this->place(self::EAST_TEMPLE, null, 'temple');
        $this->place(self::ROOM, self::WEST_TEMPLE, 'room');
        $this->place(self::OTHER_ROOM, self::EAST_TEMPLE, 'room');
        $this->place(self::SHELF, self::ROOM, 'shelf', self::ROOM);
        $this->place(self::COMMISSIONING, self::WEST_TEMPLE, 'room', live: false);
        $this->place(self::RETIRED, self::WEST_TEMPLE, 'room');
        $this->sql('UPDATE place SET retired = true, revision = revision + 1 WHERE id = ?', [\uid(self::RETIRED)]);
        $this->grant(self::WEST, ['catalog_read']);
        $this->grant(self::WEST, ['read', 'receipt', 'report'], self::WEST_TEMPLE);
        $this->grant(self::EAST, ['catalog_read']);
        $this->grant(self::EAST, ['read'], self::EAST_TEMPLE);

        foreach ([self::PLAIN => 'none', self::LOT => 'lot', self::SERIAL => 'serial'] as $id => $tracking) {
            $this->sql('INSERT INTO item (id,name,base_unit,tracking) VALUES (?,?,?,?)',
                [\uid($id), 'M2 item '.$id, 'm2ea', $tracking]);
            $this->sql('INSERT INTO item_code (code,item_id,canonical) VALUES (?,?,true)', ['M2-ITEM-'.$id, \uid($id)]);
        }
        $this->sql("INSERT INTO member (id,display_name,active) VALUES (?,'M2 fixture member',true)", [\uid(self::MEMBER)]);
    }

    public function clearRecoveryCatalog(): void
    {
        $this->sql('TRUNCATE m6_recovery_hold, m6_recovery_root_span, m6_recovery_point, m6_recovery_catalog');
    }

    public function publishRecoveryCatalog(): void
    {
        $this->sql(<<<'SQL'
            INSERT INTO m6_recovery_point (id, cutoff_at, before_snapshot, repository_id, base_label, manifest_digest, manifest_bytes)
            VALUES ('00000000-0000-4000-8000-000000000004', '2026-11-24Z', pg_current_snapshot(),
                    '00000000-0000-4000-8000-000000000006', '20261124-000000F', repeat('0', 64), 100);
            SQL);
        $this->sql(<<<'SQL'
            INSERT INTO m6_recovery_catalog (verified_at, oldest_at)
            SELECT clock_timestamp(), cutoff_at FROM m6_recovery_point;
            SQL);
    }

    /** @param list<string> $names */
    public function grant(int $actor, array $names, ?int $place = null): void
    {
        foreach ($names as $name) {
            $this->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,?,?,'direct')",
                [\uid($actor), $name, $place === null ? null : \uid($place)]);
        }
    }

    public function place(int $id, ?int $parent, string $kind, ?int $room = null, bool $live = true): void
    {
        $isRoom = $kind === 'room';
        $room = $isRoom ? $id : $room;
        $this->sql('INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at) VALUES (?,?,?,?,?,?,?,?,?)', [
            \uid($id), $parent === null ? null : \uid($parent), $room === null ? null : \uid($room), 'P'.$id,
            'M2 place '.$id, $kind, ($isRoom || $kind === 'shelf') ? 'true' : 'false',
            $isRoom ? ($live ? 'live' : 'commissioning') : null, $isRoom && $live ? '2026-09-01Z' : null,
        ]);
    }

    /** @param list<int|string|null> $params
     * @return list<array<string, mixed>>
     */
    public function sql(string $sql, array $params = []): array
    {
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, string> */
    public function snapshot(): array
    {
        $tables = [
            'place', 'capability', 'account', 'unit', 'unit_category', 'item', 'item_code', 'conversion', 'lot',
            'lot_revision', 'tracked_unit', 'serial_presence', 'event', 'event_place', 'event_line',
            'allocation', 'stock_delta', 'holding', 'damage_use', 'loan', 'loan_allocation', 'loan_delta',
            'draft', 'report', 'opening_revision', 'count_session', 'count_scope', 'count_row',
            'request_receipt', 'audit', 'outbox', 'outbox_effect', 'scan_identifier', 'scan_reservation',
            'deleted_identity', 'retained_reference', 'opening_declaration', 'draft_generated_lot',
        ];

        $snapshot = [];
        foreach ($tables as $table) {
            if ($this->sql('SELECT to_regclass(?) AS table_name', [$table])[0]['table_name'] === null) {
                continue;
            }
            $snapshot[$table] = $this->sql(
                "SELECT md5(coalesce(string_agg(row_text, E'\\n' ORDER BY row_text), '')) AS digest
                FROM (SELECT to_jsonb(t)::text AS row_text FROM \"$table\" t) rows"
            )[0]['digest'];
        }

        return $snapshot;
    }

    /** @return list<array<string, mixed>> */
    public function legs(string $event): array
    {
        return $this->sql('SELECT h.place_id AS place, h.item_id AS item, h.lot_id AS lot, h.tracked_unit_id AS unit,
                h.condition, d.allocation_no, trim_scale(d.qty)::text AS qty
            FROM stock_delta d JOIN holding h ON h.id = d.holding_id
            WHERE d.event_id = ? ORDER BY d.line_no, d.allocation_no, h.place_id', [$event]);
    }
}
