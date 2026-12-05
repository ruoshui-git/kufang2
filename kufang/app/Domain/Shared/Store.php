<?php

namespace App\Domain\Shared;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class Store
{
    public readonly Connection $db;

    public function __construct(string $connection = 'pgsql')
    {
        $this->db = DB::connection($connection);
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

    public function physicalLossOrigin(string $event, string $unit): ?string
    {
        return $this->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->join('event_line as l', static fn ($j) => $j->on('l.event_id', 'd.event_id')->on('l.line_no', 'd.line_no'))
            ->where('d.event_id', $event)->where('h.tracked_unit_id', $unit)->where('l.purpose', 'loss')
            ->where('d.qty', '<', 0)->value('h.place_id');
    }

    public function reversedRecovery(string $event, string $unit): ?stdClass
    {
        return $this->table('event as e')->join('custody_recovery as r', 'r.event_id', '=', 'e.original_id')
            ->where('e.id', $event)->where('e.kind', 'reverse')->where('r.tracked_unit_id', $unit)
            ->first(['r.*']);
    }

    /** @param array<array-key, mixed> $key */
    public function holding(array $key): Builder
    {
        return $this->table('holding')->where([
            'place_id' => $key['placeId'], 'item_id' => $key['itemId'], 'condition' => $key['condition'],
            'lot_id' => $key['lotId'], 'tracked_unit_id' => $key['unitId'],
        ]);
    }

    /** @return array<array-key, mixed> */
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

    public function preview(callable $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            return $operation();
        } finally {
            $this->db->rollBack();
        }
    }

    /** @param array<array-key, mixed> $payload */
    public function enqueue(string $topic, string $effect, string $actor, string $now, array $payload, ?string $event = null, ?string $report = null): string
    {
        $this->table('outbox')->insertOrIgnore([
            'topic' => $topic, 'schema_version' => 1, 'effect_key' => $effect, 'event_id' => $event, 'report_id' => $report,
            'actor_id' => $actor, 'payload' => Wire::canonical($payload), 'state' => 'ready', 'run_after' => $now,
        ]);

        return (string) $this->table('outbox')->where('topic', $topic)->where('effect_key', $effect)->value('id');
    }

    /** @param array<array-key, mixed> $evidence */
    public function audit(string $actor, string $now, string $type, string $key, string $action, array $evidence, ?string $event = null): void
    {
        $this->table('audit')->insert([
            'actor_id' => $actor, 'at' => $now, 'object_type' => $type, 'object_key' => $key,
            'action' => $action, 'event_id' => $event, 'evidence' => Wire::canonical((object) $evidence),
        ]);
    }
}
