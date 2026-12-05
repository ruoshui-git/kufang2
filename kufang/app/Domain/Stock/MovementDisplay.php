<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Shared\Store;

final class MovementDisplay
{
    /**
     * Resolve display text only after the caller checks scope for the rows.
     *
     * @param  list<array<array-key, mixed>>  $keys
     * @return array<string, mixed>
     */
    public static function forKeys(Store $store, Access $access, array $keys): array
    {
        $places = new Places($store, $access);
        $placeRows = [];
        foreach (array_unique(array_column($keys, 'placeId')) as $id) {
            $placeRows[$id] = $places->summary($id);
        }
        $items = $store->table('item as i')->join('item_code as c', 'c.item_id', '=', 'i.id')->where('c.canonical', true)
            ->whereIn('i.id', array_unique(array_column($keys, 'itemId')))->get(['i.id', 'i.name', 'i.base_unit', 'c.code']);
        $lots = $store->table('lot')->whereIn('id', array_unique(array_filter(array_column($keys, 'lotId'))))
            ->pluck('code', 'id')->all();
        $units = $store->table('tracked_unit')->whereIn('id', array_unique(array_filter(array_column($keys, 'unitId'))))
            ->pluck('asset_tag', 'id')->all();

        return [
            'places' => (object) $placeRows,
            'items' => (object) $items->mapWithKeys(static fn ($item) => [
                $item->id => ['name' => $item->name, 'code' => $item->code, 'baseUnit' => $item->base_unit],
            ])->all(),
            'lots' => (object) $lots,
            'units' => (object) $units,
        ];
    }
}
