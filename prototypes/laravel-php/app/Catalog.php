<?php

namespace App;

use DateTimeImmutable;
use stdClass;

final class Catalog
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public function item(string $id): array
    {
        $this->access->visibleItem($id);

        return $this->itemResult($id);
    }

    private function itemResult(string $id): array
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

    public function saveItem(string $id, array $input, string $now, bool $create): array
    {
        $query = $this->store->table('item')->where('id', $id);
        $old = $query->first();
        $this->version($create, $old, $input);
        $this->access->action('catalog_write');
        $units = [$input['baseUnit'], ...array_column($input['conversions'], 'entryUnit')];
        foreach ($units as $unit) {
            ApiError::require($this->store->table('unit')->where('code', $unit)->exists(), 'NOT_FOUND');
        }
        $codes = $this->store->table('item_code')->where('item_id', $id)->pluck('code')->all();
        $codes = array_unique([...$codes, $input['code'], ...($input['aliases'] ?? [])]);
        foreach ($this->store->table('item_code')->whereIn('code', $codes)->get() as $code) {
            ApiError::require($code->item_id === $id, 'IDENTITY_CONFLICT');
        }
        if ($old !== null) {
            $changed = $old->base_unit !== $input['baseUnit'] || $old->tracking !== $input['tracking'];
            ApiError::require(! $changed || ! $this->store->table('event_line')->where('item_id', $id)->exists(), 'REFERENCE_IN_USE');
            if ($input['retired']) {
                $this->emptyStock([$id], [], 'REFERENCE_IN_USE');
            }
        }
        $values = [
            'name' => $input['name'], 'description' => $input['description'], 'category' => $input['category'],
            'variant' => $input['variant'], 'base_unit' => $input['baseUnit'], 'tracking' => $input['tracking'],
            'is_set' => $input['isSet'], 'composition_note' => $input['compositionNote'],
            'retired' => $input['retired'] ?? false, 'revision' => ($old->revision ?? 0) + 1,
        ];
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
            ApiError::require($conversion['entryUnit'] !== $input['baseUnit'], 'INVALID_FIELD', '/conversions');
            $this->store->table('conversion')->insert([
                'item_id' => $id, 'entry_unit' => $conversion['entryUnit'], 'factor' => $conversion['factor'],
            ]);
        }
        $this->store->audit($this->access->actor, $now, 'item', $id, $create ? 'create' : 'edit', $input);

        return $this->itemResult($id);
    }

    public function saveLot(string $id, array $input, string $now, bool $create): array
    {
        $old = $this->store->lot($id);
        $this->version($create, $old, $input);
        $this->access->action('catalog_write');
        $itemId = $old->item_id ?? $input['itemId'];
        $code = $old->code ?? $input['code'];
        $this->trackedItem($itemId, 'lot');
        $revision = ($old->revision ?? 0) + 1;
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
        ApiError::require($valid, 'INVALID_FIELD', '/precision');
        ApiError::require($input['manufacturedOn'] === null || $last === null || $input['manufacturedOn'] <= $last,
            'INVALID_FIELD', '/manufacturedOn');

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

    private function version(bool $create, ?stdClass $old, array $input): void
    {
        if ($create) {
            ApiError::require($old === null, 'IDENTITY_CONFLICT');
        } else {
            ApiError::require($old !== null, 'NOT_FOUND');
            ApiError::require($old->revision === $input['expectedVersion'] && $old->revision < 2147483647, 'STALE_VERSION');
        }
    }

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

            return $this->scanUnitVisible($result['id']);
        }));
        ApiError::require($visible !== [], 'NOT_FOUND');
        ApiError::require(count($visible) === 1, 'IDENTITY_CONFLICT');

        return $visible[0];
    }

    private function scanUnitVisible(string $id): bool
    {
        $place = $this->store->table('holding')->where('tracked_unit_id', $id)->where('qty', '>', 0)->value('place_id');
        $place ??= $this->store->loan()->where('a.tracked_unit_id', $id)->where('la.remaining', '>', 0)
            ->first()?->source_place_id;
        $place ??= $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->where('h.tracked_unit_id', $id)->orderByDesc('d.effective_at')->orderByDesc('d.event_id')->orderByDesc('d.id')
            ->value('h.place_id');

        return $place === null ? $this->access->mode('catalog_read') === 'direct' : $this->access->mode('read', $place) === 'direct';
    }

    public function place(string $id): array
    {
        $this->access->visiblePlace($id);
        $place = $this->access->places[$id];

        return [
            'id' => $id, 'parentId' => $place->parent_id, 'roomId' => $place->room_id,
            'code' => $place->code, 'label' => $place->label, 'kind' => $place->kind,
            'storable' => $place->storable, 'retired' => $place->retired, 'phase' => $place->phase,
            'revision' => $place->revision, 'liveAt' => $place->live_at === null ? null : Wire::instant($place->live_at),
        ];
    }

    public function retire(string $id, array $scope, array $places, int $expected, string $now): array
    {
        $place = $places[$id];
        ApiError::require($place->revision === $expected && $expected < 2147483647, 'STALE_VERSION');
        $this->access->action('retire_place', array_unique([$id, ...$scope]));
        ApiError::require(! $place->retired, 'PLACE_INELIGIBLE');
        $this->emptyStock([], $scope, 'REFERENCE_IN_USE');
        $this->store->table('place')->where('id', $id)->update(['retired' => true, 'revision' => $expected + 1]);
        if ($place->room_id !== null && $place->room_id !== $id) {
            $this->bump([$place->room_id], $places);
        }
        $this->store->audit($this->access->actor, $now, 'place', $id, 'retire', ['revision' => $expected + 1]);

        return ['id' => $id, 'revision' => $expected + 1, 'retired' => true];
    }

    private function emptyStock(array $items, array $places, string $error): void
    {
        $holding = $this->store->table('holding')->where('qty', '>', 0);
        $loans = $this->store->loan()->where('la.remaining', '>', 0);
        if ($items !== []) {
            $holding->whereIn('item_id', $items);
            $loans->whereIn('a.item_id', $items);
        } else {
            $holding->whereIn('place_id', $places);
            $loans->whereIn('source_place_id', $places);
        }
        ApiError::require(! $holding->exists() && ! $loans->exists(), $error);
    }

    public function bump(array $ids, array $places): void
    {
        foreach (array_unique($ids) as $id) {
            ApiError::require($places[$id]->revision < 2147483647, 'STALE_VERSION');
            $this->store->table('place')->where('id', $id)->increment('revision');
        }
    }

    public function grants(array $input, string $now, array $submittedIndices): array
    {
        $this->access->action('manage_grants');
        foreach ($input['grants'] as $grant) {
            $index = $submittedIndices[Wire::canonical($grant)];
            ApiError::require(
                (! in_array($grant['name'], Wire::GLOBAL_GRANTS, true) || $grant['placeId'] === null)
                && ($grant['mode'] !== 'approval' || in_array($grant['name'], ['adjust', 'dispose'], true)),
                'INVALID_FIELD', '/grants/'.$index,
            );
        }
        $this->store->table('capability')->where('account_id', $input['accountId'])->delete();
        foreach ($input['grants'] as $grant) {
            $this->store->table('capability')->insert([
                'account_id' => $input['accountId'], 'place_id' => $grant['placeId'],
                'name' => $grant['name'], 'mode' => $grant['mode'],
            ]);
        }
        $this->store->audit($this->access->actor, $now, 'account', $input['accountId'], 'replace_grants', $input);

        return $input;
    }
}
