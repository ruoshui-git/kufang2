<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Stock\InventoryRead;
use stdClass;

final class CatalogQueries
{
    private readonly Identifiers $identifiers;

    public function __construct(private readonly Store $store, private readonly Access $access)
    {
        $this->identifiers = new Identifiers($store, $access);
    }

    /** @return array<array-key,mixed> */
    public function item(string $id): array
    {
        return (new Catalog($this->store, $this->access))->item($id) + $this->identifiers->displayCodes('item', $id)
            + ['categoryId' => $this->store->table('item')->where('id', $id)->value('category_id')];
    }

    /** @return array<array-key,mixed> */
    public function lot(string $id): array
    {
        ApiError::require($this->identifiers->lotVisible($id), 'NOT_FOUND');
        $lot = $this->store->lot($id);
        ApiError::require($lot !== null, 'NOT_FOUND');

        return ['id' => $id, 'itemId' => $lot->item_id, 'code' => $lot->code, 'version' => $lot->revision,
            'manufacturedOn' => $lot->manufactured_on, 'precision' => $lot->precision, 'first' => $lot->expiry_first,
            'last' => $lot->expiry_last, 'sourceNote' => $lot->source_note,
        ] + $this->identifiers->displayCodes('lot', $id);
    }

    /** @return array<array-key,mixed> */
    public function unit(string $id): array
    {
        $this->access->visibleUnit($id);
        $unit = $this->store->table('tracked_unit')->where('id', $id)->first();
        $custody = (new UnitVisibility($this->store, $this->access))->custody()->where('s.tracked_unit_id', $id)->first();
        $state = match (true) {
            $custody === null => 'never_stocked',
            $custody->to_event_id !== null => 'terminal',
            $custody->holding_id !== null => 'physical',
            default => 'on_loan',
        };
        $place = $custody?->place_id;

        return ['id' => $id, 'itemId' => $unit->item_id, 'assetTag' => $unit->asset_tag,
            'manufacturerSerial' => $unit->manufacturer_serial, 'version' => $unit->revision, 'state' => $state,
            'placeId' => $place, 'codePath' => $place === null ? null : (new Places($this->store, $this->access))->codePath($place),
        ] + $this->identifiers->displayCodes('unit', $id);
    }

    /** @param array<array-key,mixed> $filter
     * @return array<array-key,mixed>
     */
    public function history(string $id, array $filter, string $now): array
    {
        $this->access->visibleUnit($id);
        $events = $this->store->table('allocation as a')->join('event as e', 'e.id', '=', 'a.event_id')
            ->where('a.tracked_unit_id', $id)->where('e.effective_at', '<=', $now)
            ->distinct()->get(['e.id', 'e.effective_at']);
        $read = new InventoryRead($this->store, $this->access, $now);
        $rows = [];
        foreach ($events as $event) {
            $eventId = (string) $event->id;
            if (array_all($this->access->eventScope($eventId), $this->access->placeVisible(...))) {
                $rows[] = $read->posted($eventId);
            }
        }

        return PageCursor::page($this->access, 'unit-history:'.$id, $filter, $rows,
            static fn ($row) => [$row['effectiveAt'], (int) $row['eventId']]);
    }

    /** @param array<array-key,mixed> $filter
     * @return array<array-key,mixed>
     */
    public function browse(string $kind, array $filter): array
    {
        $rows = match ($kind) {
            'items' => $this->items($filter),
            'lots' => $this->lots($filter),
            'tracked' => $this->tracked($filter),
            default => $this->catalogOptions($kind, $filter),
        };
        $key = match ($kind) {
            'items' => static fn ($row) => [$row['name'], $row['id']],
            'lots', 'tracked' => static fn ($row) => [$row['code'] ?? $row['assetTag'], $row['id']],
            default => static fn ($row) => [$row['label'], $row['id'] ?? $row['code']],
        };

        return PageCursor::page($this->access, $kind, $filter, $rows, $key);
    }

    /** @param array<array-key,mixed> $filter
     * @return list<array<array-key,mixed>>
     */
    private function items(array $filter): array
    {
        $query = $this->store->table('item');
        if ($filter['categoryId'] !== null) {
            ApiError::require($this->store->table('category')->where('id', $filter['categoryId'])->exists(), 'NOT_FOUND');
            $closure = $this->store->db->select(
                'WITH RECURSIVE children AS (SELECT id FROM category WHERE id = ? UNION ALL '
                .'SELECT c.id FROM category c JOIN children ON c.parent_id = children.id) SELECT id FROM children',
                [$filter['categoryId']],
            );
            $query->whereIn('category_id', array_column($closure, 'id'));
        }
        if ($filter['uncategorized']) {
            $query->whereNull('category_id');
        }
        if (! $filter['includeRetired']) {
            $query->where('retired', false);
        }
        $rows = [];
        foreach ($query->get() as $item) {
            try {
                $this->access->visibleItem($item->id);
            } catch (ApiError $error) {
                if ($error->error !== 'NOT_FOUND') {
                    throw $error;
                }

                continue;
            }
            $row = $this->item($item->id);
            $needle = $filter['q'];
            if ($needle === null || array_any([$row['name'], $row['code'] ?? '', ...$row['aliases'], ...$row['barcodes']],
                static fn (string $value): bool => str_contains(mb_strtolower($value), mb_strtolower($needle)))) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @param array<array-key,mixed> $filter
     * @return list<array<array-key,mixed>>
     */
    private function lots(array $filter): array
    {
        $query = $this->store->table('lot');
        if ($filter['itemId'] !== null) {
            $this->access->visibleItem($filter['itemId']);
            $query->where('item_id', $filter['itemId']);
        }
        if ($filter['code'] !== null) {
            $query->where('code', $filter['code']);
        }

        return $query->pluck('id')->filter($this->identifiers->lotVisible(...))->values()->map($this->lot(...))->all();
    }

    /** @param array<array-key,mixed> $filter
     * @return list<array<array-key,mixed>>
     */
    private function tracked(array $filter): array
    {
        $query = $this->store->table('tracked_unit as u');
        (new UnitVisibility($this->store, $this->access))->apply($query, 'u.id');
        if ($filter['itemId'] !== null) {
            $this->access->visibleItem($filter['itemId']);
            $query->where('u.item_id', $filter['itemId']);
        }
        if ($filter['q'] !== null) {
            $code = $filter['q'];
            $query->where(fn ($q) => $q->where('u.asset_tag', $code)->orWhere('u.manufacturer_serial', $code)
                ->orWhereExists($this->store->table('scan_identifier as s')->whereColumn('s.target_id', 'u.id')
                    ->where(['s.kind' => 'manufacturer', 's.code' => $code])));
        }

        return $query->pluck('u.id')->map($this->unit(...))->all();
    }

    /** @param array<array-key,mixed> $filter
     * @return list<array<array-key,mixed>>
     */
    private function catalogOptions(string $kind, array $filter): array
    {
        $this->access->action('catalog_read');
        $table = match ($kind) {
            'categories' => 'category',
            'units' => 'unit',
            'unit-categories' => 'unit_category',
            default => throw new ApiError('NOT_FOUND'),
        };
        $query = $this->store->table($table);
        if ($kind === 'categories' && $filter['parentId'] !== null) {
            ApiError::require($this->store->table('category')->where('id', $filter['parentId'])->exists(), 'NOT_FOUND');
            $query->where('parent_id', $filter['parentId']);
        }
        if ($filter['q'] !== null) {
            $query->whereRaw('strpos(lower(label), lower(?)) > 0', [$filter['q']]);
        }

        return $query->get()->map(static fn (stdClass $row) => match ($kind) {
            'categories' => ['id' => $row->id, 'parentId' => $row->parent_id, 'label' => $row->label, 'version' => $row->version],
            'units' => self::unitOption($row),
            default => ['code' => $row->code, 'label' => $row->label],
        })->all();
    }

    /** @return array{code:string,label:string,categoryCode:string,scale:int} */
    public static function unitOption(stdClass $row): array
    {
        return ['code' => $row->code, 'label' => $row->label, 'categoryCode' => $row->category_code, 'scale' => $row->quantity_scale];
    }
}
