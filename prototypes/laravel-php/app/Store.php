<?php

namespace App;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class Store
{
    public readonly Connection $db;

    public function __construct()
    {
        $this->db = DB::connection();
        $this->db->statement('SET ROLE kufang_app');
    }

    public function table(string $table): Builder
    {
        return $this->db->table($table);
    }

    public function guard(string $type, string $id, bool $shared = false): void
    {
        $function = $shared ? 'pg_advisory_xact_lock_shared' : 'pg_advisory_xact_lock';
        $this->db->select("SELECT {$function}(hashtextextended(?, 0))", [$type.':'.$id]);
    }

    public function loan(): Builder
    {
        return $this->table('loan_allocation as la')
            ->join('allocation as a', static fn ($join) => $join->on('a.event_id', 'la.checkout_id')
                ->on('a.line_no', 'la.line_no')->on('a.allocation_no', 'la.allocation_no'))
            ->join('loan as l', 'l.checkout_id', '=', 'la.checkout_id')
            ->join('event as e', 'e.id', '=', 'la.checkout_id')
            ->select('la.*', 'a.item_id', 'a.lot_id', 'a.tracked_unit_id', 'a.lot_revision',
                'l.member_id', 'l.due_on', 'e.effective_at');
    }

    public function holding(array $key): Builder
    {
        return $this->table('holding')->where([
            'place_id' => $key['placeId'], 'item_id' => $key['itemId'], 'condition' => $key['condition'],
            'lot_id' => $key['lotId'], 'tracked_unit_id' => $key['unitId'],
        ]);
    }

    public static function key(stdClass $row): array
    {
        return [
            'placeId' => $row->place_id, 'itemId' => $row->item_id, 'condition' => $row->condition,
            'lotId' => $row->lot_id, 'unitId' => $row->tracked_unit_id,
        ];
    }

    public function lot(string $id): ?stdClass
    {
        return $this->table('lot as l')->join('lot_revision as r', 'r.lot_id', '=', 'l.id')
            ->where('l.id', $id)->orderByDesc('r.revision')->first();
    }

    public function audit(string $actor, string $now, string $type, string $key, string $action, array $evidence, ?string $event = null): void
    {
        $this->table('audit')->insert([
            'actor_id' => $actor, 'at' => $now, 'object_type' => $type, 'object_key' => $key,
            'action' => $action, 'event_id' => $event, 'evidence' => Wire::canonical((object) $evidence),
        ]);
    }
}
