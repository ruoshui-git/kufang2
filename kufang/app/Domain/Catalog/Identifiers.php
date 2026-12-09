<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;

final class Identifiers
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{printCode:string,barcodes:list<string>} */
    public function displayCodes(string $kind, string $id): array
    {
        return ['printCode' => 'KF:'.strtoupper($kind).':'.$id,
            'barcodes' => $this->barcodes($kind, $id)->where('current', true)->orderBy('code')->pluck('code')->all(),
        ];
    }

    /** @param list<string> $codes
     * @return array<array-key,mixed>
     */
    public function replaceBarcodes(string $kind, string $id, array $codes, string $now): array
    {
        if ($kind === 'place') {
            $this->access->action('manage_places', [$id]);
        } else {
            $this->access->action('catalog_write');
        }
        $this->checkBarcodes($kind, $id, $codes);
        $this->deactivateBarcodes($kind, $id);
        foreach ($codes as $code) {
            $this->store->table('scan_identifier')->upsert([
                'code' => $code, 'target_kind' => $kind, 'target_id' => $id, 'kind' => 'barcode', 'current' => true,
            ], ['code', 'target_kind', 'target_id', 'kind'], ['current']);
        }
        $this->store->audit($this->access->actor, $now, $kind, $id, 'replace_barcodes', ['barcodes' => $codes]);

        return ['kind' => $kind, 'id' => $id, 'barcodes' => $codes];
    }

    /** @param list<string> $codes */
    public function checkBarcodes(string $kind, string $id, array $codes): void
    {
        foreach ($codes as $code) {
            $old = $this->store->table('scan_identifier')->where(['kind' => 'barcode', 'code' => $code])->first();
            ApiError::require(($old === null || ($old->target_id === $id && $old->target_kind === $kind))
                && ! $this->store->table('scan_reservation')->where(['kind' => 'barcode', 'code' => $code])->exists(), 'IDENTITY_CONFLICT');
        }
    }

    public function removeForDeletion(string $kind, string $id): void
    {
        $identifiers = $this->store->table('scan_identifier')->where(['target_kind' => $kind, 'target_id' => $id]);
        $codes = (clone $identifiers)->whereIn('kind', ['barcode', 'place_path'])->get(['code', 'kind']);
        foreach ($codes as $row) {
            $this->store->table('scan_reservation')->insert(['code' => $row->code, 'kind' => $row->kind]);
        }
        $identifiers->delete();
    }

    private function deactivateBarcodes(string $kind, string $id): void
    {
        $this->barcodes($kind, $id)->where('current', true)->update(['current' => false]);
    }

    private function barcodes(string $kind, string $id): Builder
    {
        return $this->store->table('scan_identifier')->where(['kind' => 'barcode', 'target_kind' => $kind, 'target_id' => $id]);
    }

    /** @param array<array-key,mixed> $input
     * @return array<array-key,mixed>
     */
    public function updateSerial(string $id, array $input, string $now): array
    {
        $this->access->visibleUnit($id);
        $query = $this->store->table('tracked_unit')->where('id', $id);
        $unit = $query->first();
        ApiError::require($unit !== null && $unit->revision === $input['expectedVersion'] && $unit->revision < 2147483647,
            'STALE_VERSION');
        $this->access->action('catalog_write');
        if ($unit->manufacturer_serial !== null && $unit->manufacturer_serial !== $input['manufacturerSerial']) {
            $this->store->table('scan_identifier')->insertOrIgnore([
                'target_id' => $id, 'target_kind' => 'unit', 'kind' => 'manufacturer',
                'code' => $unit->manufacturer_serial, 'current' => false,
            ]);
        }
        $query->update(['manufacturer_serial' => $input['manufacturerSerial'], 'revision' => $unit->revision + 1]);
        $this->store->audit($this->access->actor, $now, 'tracked_unit', $id, 'edit', $input);

        return (new CatalogQueries($this->store, $this->access))->unit($id);
    }

    public function lotVisible(string $id): bool
    {
        $lot = $this->store->table('lot as visible_lot')->where('visible_lot.id', $id);
        $this->applyLotVisibility($lot, 'visible_lot.id');

        return $lot->exists();
    }

    public function applyLotVisibility(Builder $query, string $lot): void
    {
        if ($this->access->mode('catalog_read') === 'direct') {
            return;
        }
        $places = $this->access->readableStorablePlaces();
        $held = $this->store->table('holding as current_stock')->whereColumn('current_stock.lot_id', $lot)
            ->where('current_stock.qty', '>', 0)->whereIn('current_stock.place_id', $places);
        $lent = $this->store->table('loan_allocation as current_loan')->join('allocation as trace', static fn ($join) => $join
            ->on('trace.event_id', 'current_loan.checkout_id')->on('trace.line_no', 'current_loan.line_no')
            ->on('trace.allocation_no', 'current_loan.allocation_no'))
            ->whereColumn('trace.lot_id', $lot)->where('current_loan.remaining', '>', 0)
            ->whereIn('current_loan.source_place_id', $places);
        $query->where(static fn (Builder $where) => $where->whereExists($held)->orWhereExists($lent));
    }

    /** @return array<array-key,mixed> */
    public function candidates(string $code): array
    {
        $places = new Places($this->store, $this->access);
        $targets = [];
        $identifiers = $this->store->table('scan_identifier')->where('code', $code)
            ->selectRaw('target_kind, target_id, kind, current, array_to_json(path_ancestors) AS ancestors')->get();
        foreach ($identifiers as $row) {
            if ($row->kind !== 'place_path' || (! $row->current
                && array_all(json_decode($row->ancestors, true, 512, JSON_THROW_ON_ERROR), $this->access->placeVisible(...)))) {
                $targets[$row->target_kind][$row->target_id] = true;
            }
        }
        foreach ($this->access->places as $id => $place) {
            if ($this->access->placeVisible($id) && $places->codePath($id) === $code) {
                $targets['place'][$id] = true;
            }
        }
        $item = $this->store->table('item_code')->where('code', $code)->value('item_id');
        if ($item !== null) {
            $targets['item'][$item] = true;
        }
        foreach ($this->store->table('tracked_unit')->where('asset_tag', $code)->orWhere('manufacturer_serial', $code)->pluck('id') as $unit) {
            $targets['unit'][$unit] = true;
        }
        foreach ($this->store->table('lot')->where('code', $code)->pluck('id') as $lot) {
            $targets['lot'][$lot] = true;
        }

        $matches = [];
        ksort($targets, SORT_STRING);
        foreach ($targets as $kind => $ids) {
            ksort($ids, SORT_STRING);
            foreach (array_keys($ids) as $id) {
                $match = $this->candidate($kind, $id, $places);
                if ($match !== null) {
                    $matches[] = ['type' => $kind, 'id' => $id] + $match;
                }
            }
        }
        ApiError::require($matches !== [], 'NOT_FOUND');

        return ['matches' => $matches];
    }

    /** @return array<array-key,mixed>|null */
    private function candidate(string $kind, string $id, Places $places): ?array
    {
        $visible = match ($kind) {
            'item' => $this->access->mode('catalog_read') === 'direct',
            'unit' => $this->access->unitVisible($id),
            'lot' => $this->lotVisible($id),
            'place' => $this->access->placeVisible($id),
            default => false,
        };
        if (! $visible) {
            return null;
        }
        if ($kind === 'place') {
            $place = $this->access->places[$id];

            return ['itemId' => null, 'code' => $place->code, 'label' => $place->label, 'codePath' => $places->codePath($id)];
        }
        $table = $kind === 'unit' ? 'tracked_unit' : $kind;
        $entity = $this->store->table($table)->where('id', $id)->first();
        if ($entity === null) {
            return null;
        }
        $item = $kind === 'item' ? $entity : $this->store->table('item')->where('id', $entity->item_id)->first();
        $code = match ($kind) {
            'item' => $this->store->table('item_code')->where('item_id', $id)->where('canonical', true)->value('code'),
            'unit' => $entity->asset_tag,
            default => $entity->code,
        };

        return ['itemId' => $item->id, 'code' => $code, 'label' => $item->name, 'codePath' => null];
    }
}
