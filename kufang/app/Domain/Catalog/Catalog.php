<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\StockDependencies;
use DateTimeImmutable;
use stdClass;

final class Catalog
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array<array-key, mixed> */
    public function item(string $id): array
    {
        $this->access->visibleItem($id);

        return $this->itemResult($id);
    }

    /** @return array<array-key, mixed> */
    public function itemResult(string $id): array
    {
        $item = $this->store->table('item')->where('id', $id)->first();
        $codes = $this->store->table('item_code')->where('item_id', $id)->orderBy('code')->get();
        $conversions = $this->store->table('conversion')->where('item_id', $id)->orderByRaw('entry_unit COLLATE "C"')->get();

        return [
            'id' => $id, 'code' => $codes->firstWhere('canonical', true)?->code,
            'aliases' => $codes->where('canonical', false)->pluck('code')->values()->all(),
            'name' => $item->name, 'description' => $item->description, 'category' => $item->category,
            'variant' => $item->variant, 'baseUnit' => $item->base_unit, 'tracking' => $item->tracking,
            'isSet' => $item->is_set, 'compositionNote' => $item->composition_note, 'retired' => $item->retired,
            'version' => $item->revision,
            'conversions' => $conversions->map(static fn ($row) => [
                'entryUnit' => $row->entry_unit, 'factor' => Wire::decimal($row->factor),
            ])->all(),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string,int>  $indices
     * @return array<array-key, mixed>
     */
    public function saveItem(string $id, array $input, string $now, bool $create, array $indices = []): array
    {
        $query = $this->store->table('item')->where('id', $id);
        $old = $query->first();
        $this->version($create, $old, $input);
        ApiError::require(! $create || ! $this->store->table('deleted_identity')->where(['kind' => 'item', 'id' => $id])->exists(), 'IDENTITY_CONFLICT');
        $this->access->action('catalog_write');
        $codes = $this->checkItem($id, $old, $input, $indices);
        $values = [
            'name' => $input['name'], 'description' => $input['description'], 'category' => $input['category'],
            'variant' => $input['variant'], 'base_unit' => $input['baseUnit'], 'tracking' => $input['tracking'],
            'is_set' => $input['isSet'], 'composition_note' => $input['compositionNote'],
            'retired' => $input['retired'] ?? false, 'revision' => ($old->revision ?? 0) + 1,
        ];
        if (array_key_exists('categoryId', $input)) {
            $values['category_id'] = $input['categoryId'];
        }
        if ($create) {
            $this->store->table('item')->insert(['id' => $id] + $values);
        } else {
            $query->update($values);
        }
        $this->store->table('item_code')->where('item_id', $id)->where('canonical', true)->update(['canonical' => false]);
        foreach ($codes as $code) {
            $this->store->table('item_code')->upsert([
                'item_id' => $id, 'code' => $code, 'canonical' => $code === $input['code'],
            ], ['code'], ['canonical']);
        }
        $this->store->table('conversion')->where('item_id', $id)->delete();
        foreach ($input['conversions'] as $conversion) {
            $this->store->table('conversion')->insert([
                'item_id' => $id, 'entry_unit' => $conversion['entryUnit'], 'factor' => $conversion['factor'],
            ]);
        }
        $this->store->audit($this->access->actor, $now, 'item', $id, $create ? 'create' : 'edit', $input);

        return $this->itemResult($id) + (array_key_exists('categoryId', $input)
            ? ['categoryId' => $input['categoryId']] : []);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string,int>  $indices
     * @return list<string>
     */
    public function checkItem(string $id, ?stdClass $old, array $input, array $indices = [], bool $checkRetirement = true): array
    {
        CatalogMaintenance::requireActiveCategory($this->store, $input['categoryId'] ?? null, $old?->category_id, '/categoryId');
        $codesInUse = [$input['baseUnit'], ...array_column($input['conversions'], 'entryUnit')];
        $units = $this->store->table('unit')->whereIn('code', $codesInUse)->get()->keyBy('code');
        ApiError::require(isset($units[$input['baseUnit']]), 'NOT_FOUND');
        foreach ($input['conversions'] as $fallback => $conversion) {
            $unit = $units[$conversion['entryUnit']] ?? null;
            $index = $indices[Wire::canonical($conversion)] ?? $fallback;
            ApiError::require($unit !== null && $unit->category_code === $units[$input['baseUnit']]->category_code,
                'UNREPRESENTABLE_QTY', '/conversions/'.$index.'/entryUnit');
        }
        $codes = $this->store->table('item_code')->where('item_id', $id)->pluck('code')->all();
        $codes = array_unique([...$codes, $input['code'], ...($input['aliases'] ?? [])]);
        foreach ($this->store->table('item_code')->whereIn('code', $codes)->get() as $code) {
            ApiError::require($code->item_id === $id, 'IDENTITY_CONFLICT');
        }
        ApiError::require(! $this->store->table('scan_reservation')->where('kind', 'item_code')->whereIn('code', $codes)->exists(),
            'IDENTITY_CONFLICT');
        if ($old !== null) {
            $changed = $old->base_unit !== $input['baseUnit'] || $old->tracking !== $input['tracking'];
            ApiError::require(! $changed || ! $this->store->table('event_line')->where('item_id', $id)->exists(), 'REFERENCE_IN_USE');
            if ($checkRetirement && $input['retired']) {
                (new StockDependencies($this->store))->requireEmpty([$id], []);
            }
        }
        foreach ($input['conversions'] as $conversion) {
            ApiError::require($conversion['entryUnit'] !== $input['baseUnit'], 'INVALID_FIELD', '/conversions');
        }

        return array_values($codes);
    }

    /** @return array{id:string,deleted:true} */
    public function deleteItem(string $id, int $version, string $now): array
    {
        $query = $this->store->table('item')->where('id', $id);
        $item = $query->first();
        ApiError::require($item !== null, 'NOT_FOUND');
        ApiError::require($item->revision === $version, 'STALE_VERSION');
        $this->access->action('catalog_write');
        (new StockDependencies($this->store))->requireEmpty([$id], []);
        foreach (['holding', 'event_line', 'lot', 'tracked_unit', 'attachment', 'count_row', 'opening_declaration'] as $table) {
            ApiError::require(! $this->store->table($table)->where('item_id', $id)->exists(), 'REFERENCE_IN_USE');
        }
        ApiError::require(! $this->store->table('retained_reference')->where(['target_kind' => 'item', 'target_id' => $id])->exists(),
            'REFERENCE_IN_USE');
        foreach ($this->store->table('item_code')->where('item_id', $id)->pluck('code') as $code) {
            $this->store->table('scan_reservation')->insert(['code' => $code, 'kind' => 'item_code']);
        }
        $this->store->table('conversion')->where('item_id', $id)->delete();
        $this->store->table('item_code')->where('item_id', $id)->delete();
        $this->store->table('deleted_identity')->insert(['kind' => 'item', 'id' => $id]);
        (new Identifiers($this->store, $this->access))->removeForDeletion('item', $id);
        $query->delete();
        $this->store->audit($this->access->actor, $now, 'item', $id, 'delete', ['version' => $version]);

        return ['id' => $id, 'deleted' => true];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    public function saveLot(string $id, array $input, string $now, bool $create): array
    {
        $old = $this->store->lot($id);
        $this->version($create, $old, $input);
        $this->access->action('catalog_write');
        $itemId = $old->item_id ?? $input['itemId'];
        $code = $old->code ?? $input['code'];
        $this->trackedItem($itemId, 'lot');
        $revision = ($old->revision ?? 0) + 1;
        $this->validateLotDates($input, '');
        $first = $input['first'];
        $last = $input['last'];

        if ($create) {
            $this->store->table('lot')->insert(['id' => $id, 'item_id' => $itemId, 'code' => $code]);
        }
        $this->store->table('lot_revision')->insert([
            'lot_id' => $id, 'revision' => $revision, 'manufactured_on' => $input['manufacturedOn'],
            'expiry_first' => $first, 'expiry_last' => $last, 'precision' => $input['precision'],
            'source_note' => $input['sourceNote'],
        ]);
        $this->store->audit($this->access->actor, $now, 'lot', $id, $create ? 'create' : 'edit', $input);
        unset($input['expectedVersion']);

        return ['id' => $id, 'itemId' => $itemId, 'code' => $code, 'version' => $revision] + $input;
    }

    /** @param array<array-key,mixed> $input */
    public function validateLotDates(array $input, string $path): void
    {
        $first = $input['first'];
        $last = $input['last'];
        $valid = match ($input['precision']) {
            'unknown' => $first === null && $last === null,
            'day' => $first !== null && $first === $last,
            'month' => $first !== null && substr($first, -2) === '01'
                && (new DateTimeImmutable($first))->format('Y-m-t') === $last,
            'range' => $first !== null && $last !== null && $first <= $last,
            default => false,
        };
        ApiError::require($valid, 'INVALID_FIELD', $path.'/precision');
        ApiError::require($input['manufacturedOn'] === null || $last === null || $input['manufacturedOn'] <= $last,
            'INVALID_FIELD', $path.'/manufacturedOn');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    public function saveUnit(array $input, string $now): array
    {
        ApiError::require(! $this->store->table('tracked_unit')->where('id', $input['id'])->exists(), 'IDENTITY_CONFLICT');
        $this->access->action('catalog_write');
        $this->trackedItem($input['itemId'], 'serial');
        $this->store->table('tracked_unit')->insert([
            'id' => $input['id'], 'item_id' => $input['itemId'], 'asset_tag' => $input['assetTag'],
            'manufacturer_serial' => $input['manufacturerSerial'],
        ]);
        $this->store->audit($this->access->actor, $now, 'tracked_unit', $input['id'], 'create', $input);

        return $input;
    }

    private function trackedItem(string $id, string $tracking): void
    {
        $item = $this->store->table('item')->where('id', $id)->first();
        ApiError::require($item !== null, 'NOT_FOUND');
        ApiError::require($item->tracking === $tracking && ! $item->retired, 'ALLOCATION_MISMATCH');
    }

    /** @param array<array-key, mixed> $input */
    private function version(bool $create, ?stdClass $old, array $input): void
    {
        if ($create) {
            ApiError::require($old === null, 'IDENTITY_CONFLICT');
        } else {
            ApiError::require($old !== null, 'NOT_FOUND');
            ApiError::require($old->revision === $input['expectedVersion'] && $old->revision < 2147483647, 'STALE_VERSION');
        }
    }

    /** @return array<array-key, mixed> */
    public function scan(string $code): array
    {
        $results = [];
        $item = $this->store->table('item_code')->where('code', $code)->first();
        if ($item !== null) {
            $results[] = ['type' => 'item', 'id' => $item->item_id, 'itemId' => $item->item_id];
        }
        foreach ($this->store->table('tracked_unit')->where('asset_tag', $code)->orWhere('manufacturer_serial', $code)->get() as $unit) {
            $results[] = ['type' => 'unit', 'id' => $unit->id, 'itemId' => $unit->item_id];
        }
        $visible = array_values(array_filter($results, function (array $result): bool {
            if ($result['type'] === 'item') {
                return $this->access->mode('catalog_read') === 'direct';
            }

            return $this->access->unitVisible($result['id']);
        }));
        ApiError::require($visible !== [], 'NOT_FOUND');
        ApiError::require(count($visible) === 1, 'IDENTITY_CONFLICT');

        return $visible[0];
    }
}
