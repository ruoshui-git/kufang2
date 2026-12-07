<?php

namespace Tests\Feature\M4Exports;

use Tests\Feature\M2Blackbox\Fixture;

final class ResourceFixture
{
    public static function seed(int $rows, bool $longestRequestNote = false, bool $shortNotes = false): Fixture
    {
        $fixture = new Fixture;
        $fixture->reset();
        $db = $fixture->db;
        $db->beginTransaction();
        $db->exec("SET LOCAL statement_timeout = '90s'");
        $db->exec("SET LOCAL default_toast_compression = 'lz4'");
        $fixture->sql("UPDATE auth_session SET expires_at = greatest(expires_at, now() + interval '1 day')");
        $id = $fixture->sql("INSERT INTO event (kind,effective_at,recorded_at,actor_id)
            VALUES ('receipt',?,?,?) RETURNING id", [Fixture::EARLIER, Fixture::EARLIER, \uid(Fixture::WEST)])[0]['id'];
        $fixture->sql("INSERT INTO event_place (event_id,place_id,path_at_post) VALUES (?,?,'[]')", [$id, \uid(Fixture::ROOM)]);
        $fixture->sql("CREATE TEMP TABLE export_resource_rows ON COMMIT DROP AS
            SELECT ('00000000-0000-4000-8000-' || lpad(i::text, 12, '0'))::uuid AS item_id,
                i, 'EXPORT-RESOURCE-' || lpad(i::text, 6, '0') AS code
            FROM generate_series(100001, 100000 + ?::int) AS seeded(i)", [$rows]);
        $noteLength = $shortNotes ? 8 : 32767;
        $db->exec("INSERT INTO item (id,name,description,base_unit,tracking)
            SELECT item_id, '合成物品 ' || i, repeat('库',{$noteLength}), 'm2ea', 'none' FROM export_resource_rows");
        if ($longestRequestNote) {
            // Wire text has no independent length cap. Leave room for the
            // other fields of a catalog command in the 16 MiB JSON body.
            $db->exec("UPDATE item SET description = repeat('A', 16776960)
                WHERE id = (SELECT max(item_id::text)::uuid FROM export_resource_rows)");
        }
        $db->exec('INSERT INTO item_code SELECT code,item_id,true FROM export_resource_rows');
        $fixture->sql("INSERT INTO event_line (event_id,line_no,item_id,entry_unit,entered_qty,factor,base_qty,purpose)
            SELECT ?,i,item_id,'m2ea',1,1,1,'stock' FROM export_resource_rows", [$id]);
        $fixture->sql('INSERT INTO allocation (event_id,line_no,allocation_no,item_id,qty)
            SELECT ?,i,1,item_id,1 FROM export_resource_rows', [$id]);
        $fixture->sql("INSERT INTO holding (place_id,item_id,condition,qty)
            SELECT ?,item_id,'fit',1 FROM export_resource_rows", [\uid(Fixture::ROOM)]);
        $fixture->sql('INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
            SELECT ?,r.i,1,?,h.id,1 FROM export_resource_rows r JOIN holding h USING (item_id)', [$id, Fixture::EARLIER]);
        $db->commit();

        return $fixture;
    }

    /** @return array{0:string,1:string,2:float} */
    public static function queue(Fixture $fixture, string $format, bool $notes = true, string $view = 'stock', bool $grouped = true): array
    {
        $start = hrtime(true);
        [$status, $json] = \send('POST', '/exports', [
            'view' => $view, 'format' => $format, 'paper' => null, 'archive' => null,
            'query' => (object) ($view === 'stock' ? [
                'placeId' => \uid(Fixture::ROOM), 'columns' => $notes ? ['itemCode', 'note', 'available'] : ['itemCode', 'available'],
                'groupBy' => $grouped ? ['itemCode'] : [],
            ] : ['placeId' => \uid(Fixture::ROOM), 'columns' => ['recordId', 'note']]),
        ], Fixture::WEST, ['X-P3A-Clock' => Fixture::NOW]);
        if ($status !== 202) {
            throw new \RuntimeException('Expected queued export, got '.json_encode([$status, $json], JSON_THROW_ON_ERROR));
        }
        $id = $json['data']['id'];
        $job = $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$id])[0]['outbox_id'];

        return [$id, (string) $job, (hrtime(true) - $start) / 1_000_000_000];
    }
}
