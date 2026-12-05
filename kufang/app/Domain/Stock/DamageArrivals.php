<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Database\Query\Builder;

final class DamageArrivals
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /**
     * @param  array<array-key, mixed>  $filter
     * @return array{rows: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function page(array $filter): array
    {
        if ($filter['placeId'] !== null) {
            $this->access->visiblePlace($filter['placeId']);
        }
        if ($filter['itemId'] !== null) {
            $this->access->visibleItem($filter['itemId']);
        }
        $rows = $this->rows($filter['placeId'], $filter['itemId']);

        return PageCursor::page($this->access, 'damage/pending:holding-arrival', $filter, $rows, static fn (array $row) => [
            ...array_map(static fn (?string $key) => $key ?? '', Wire::keyTuple($row['key'])), (int) $row['arrivalDeltaId'],
        ]);
    }

    /**
     * @param  list<string>|null  $arrivals
     * @return list<array<string, mixed>>
     */
    public function rows(?string $root = null, ?string $item = null, ?array $arrivals = null): array
    {
        $places = array_filter($this->access->descendants($root, storable: true, eligible: true), fn (string $id) => $this->access->placeVisible($id)
            && ($this->access->places[$this->access->places[$id]->room_id]->phase ?? null) === 'live');
        $used = $this->store->table('damage_use as u')->join('stock_delta as effect', 'effect.id', '=', 'u.effect_id')
            ->whereColumn('u.arrival_id', 'd.id')->where('effect.effective_at', '<=', $this->now)
            ->selectRaw('coalesce(sum(u.qty), 0) as qty');
        $restorations = $this->store->table('damage_use as undo')->whereColumn('undo.effect_id', 'd.id')->where('undo.qty', '<', 0);
        $visibility = new UnitVisibility($this->store, $this->access);
        $rows = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->join('item as i', 'i.id', '=', 'h.item_id')->joinLateral($used, 'used')
            ->whereIn('h.place_id', $places)->where('h.condition', 'damaged')
            ->where('i.retired', false)->where('d.qty', '>', 0)->where('d.effective_at', '<=', $this->now)
            ->whereColumn('d.qty', '>', 'used.qty')->whereNotExists($restorations)
            ->where(static function (Builder $query) use ($visibility): void {
                $query->whereNull('h.tracked_unit_id')->orWhere(static function (Builder $units) use ($visibility): void {
                    $visibility->apply($units, 'h.tracked_unit_id');
                });
            })
            ->when($item !== null, static fn (Builder $query) => $query->where('h.item_id', $item))
            ->when($arrivals !== null, static fn (Builder $query) => $query->whereIn('d.id', $arrivals))
            ->selectRaw('h.*, d.id as arrival_id, d.event_id, d.qty - used.qty as remaining, i.base_unit');

        return $rows->get()->map(static fn ($row) => [
            'key' => Store::key($row),
            'arrivalDeltaId' => (string) $row->arrival_id,
            'arrivalEventId' => (string) $row->event_id,
            'remaining' => Wire::decimal($row->remaining),
            'baseUnit' => $row->base_unit,
        ])->all();
    }
}
