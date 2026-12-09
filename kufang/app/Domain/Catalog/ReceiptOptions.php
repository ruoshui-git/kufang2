<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;

final class ReceiptOptions
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array<array-key, mixed> */
    public function items(?string $search): array
    {
        $items = $this->itemQuery($search)->limit(50)->get();
        $conversions = $this->store->table('conversion')->whereIn('item_id', $items->pluck('id'))
            ->orderByRaw('entry_unit COLLATE "C"')->get()->groupBy('item_id');

        return $items->map(static fn ($item) => [
            'id' => $item->id, 'code' => $item->code, 'name' => $item->name, 'baseUnit' => $item->base_unit,
            'entryUnits' => [$item->base_unit, ...($conversions->get($item->id)?->pluck('entry_unit')->all() ?? [])],
        ])->all();
    }

    public function itemQuery(?string $search): Builder
    {
        $items = $this->store->table('item as i')->join('item_code as c', 'c.item_id', '=', 'i.id')
            ->where('c.canonical', true)->where('i.retired', false)
            ->select('i.id', 'c.code', 'i.name', 'i.base_unit', 'i.tracking')->orderBy('c.code')->orderBy('i.id');
        if ($search !== null) {
            ItemSearch::apply($this->store, $items, $search);
        }
        if ($this->access->mode('catalog_read') !== 'direct') {
            $places = $this->access->readableStorablePlaces();
            $items->where(function ($query) use ($places): void {
                $query->whereExists($this->store->table('holding as h')->whereColumn('h.item_id', 'i.id')
                    ->whereIn('h.place_id', $places)->where('h.qty', '>', 0))
                    ->orWhereExists($this->store->loan()->whereColumn('a.item_id', 'i.id')
                        ->whereIn('la.source_place_id', $places)->where('la.remaining', '>', 0));
            });
        }

        return $items;
    }

    /** @return list<array{id: string, parentId: string|null, code: string, label: string, selectable: bool}> */
    public function places(): array
    {
        $options = [];
        foreach ($this->access->readableStorablePlaces() as $id) {
            $place = $this->access->places[$id];
            if ($this->access->mode('receipt', $id) !== 'direct' || ! $this->access->active($id)
                || $this->access->places[$place->room_id]->phase !== 'live') {
                continue;
            }
            $options[$id] = $this->option($id, true);
            foreach (array_slice($this->access->path($id), 1) as $ancestor) {
                if ($this->access->mode('read', $ancestor) !== 'direct') {
                    break;
                }
                $options[$ancestor] ??= $this->option($ancestor, false);
            }
        }
        ksort($options, SORT_STRING);

        return array_values($options);
    }

    /** @return array<array-key, mixed> */
    private function option(string $id, bool $selectable): array
    {
        $place = $this->access->places[$id];
        $parent = $place->parent_id;

        return [
            'id' => $id,
            'parentId' => $parent !== null && $this->access->mode('read', $parent) === 'direct' ? $parent : null,
            'code' => $place->code, 'label' => $place->label, 'selectable' => $selectable,
        ];
    }
}
