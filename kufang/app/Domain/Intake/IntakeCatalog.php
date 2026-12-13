<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Catalog\Catalog;
use App\Domain\Catalog\CatalogMaintenance;
use App\Domain\Catalog\CatalogQueries;
use App\Domain\Catalog\Identifiers;
use App\Domain\Places\PlaceMaintenance;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\WriteScope;

final class IntakeCatalog
{
    public const TABLES = ['category' => 'category', 'place' => 'place', 'item' => 'item', 'lot' => 'lot', 'unit' => 'tracked_unit'];

    /** @var array<array-key, mixed> */
    private array $changes = [];

    /** @var array<array-key, mixed> */
    private array $current = [];

    /** @var array<string,string> */
    private array $claimedIdentities = [];

    public function __construct(private readonly Store $store, private readonly Access $access, private readonly IntakeInput $input)
    {
        foreach ($input->plan['catalog'] as $row) {
            if ($row['operation'] !== 'skip') {
                $this->changes[$row['entity']][$row['id']] = $row;
            }
        }
    }

    public function exists(string $entity, string $id): bool
    {
        return $entity === 'place' ? isset($this->access->places[$id])
            : $this->store->table(self::TABLES[$entity])->where('id', $id)->exists();
    }

    public function creating(string $entity, string $id): bool
    {
        return ($this->changes[$entity][$id]['operation'] ?? null) === 'create';
    }

    public function visible(string $entity, string $id): void
    {
        self::visibleReference($this->store, $this->access, $entity, $id);
    }

    public static function visibleReference(Store $store, Access $access, string $entity, string $id): void
    {
        match ($entity) {
            'place' => $access->visiblePlace($id),
            'item' => $access->visibleItem($id),
            'lot' => ApiError::require((new Identifiers($store, $access))->lotVisible($id), 'NOT_FOUND'),
            'unit' => $access->visibleUnit($id),
            'category' => ApiError::require($access->mode('catalog_read') === 'direct'
                && $store->table('category')->where('id', $id)->exists(), 'NOT_FOUND'),
            default => throw new \LogicException('Unknown intake catalog entity'),
        };
    }

    /** @return array<array-key, mixed> */
    public static function read(Store $store, Access $access, string $entity, string $id): array
    {
        self::visibleReference($store, $access, $entity, $id);
        $queries = new CatalogQueries($store, $access);
        $values = match ($entity) {
            'place' => (new Places($store, $access))->editingResult($id),
            'lot' => $queries->lot($id),
            'unit' => $queries->unit($id),
            'item' => $queries->item($id),
            'category' => self::category($store, $id),
            default => throw new \LogicException('Unknown intake catalog entity'),
        };
        $version = $values['version'] ?? $values['revision'];
        unset($values['id'], $values['version'], $values['revision']);

        return ['entity' => $entity, 'id' => $id, 'version' => $version, 'values' => (object) $values];
    }

    /** @return array<array-key, mixed> */
    private static function category(Store $store, string $id): array
    {
        $row = $store->table('category')->where('id', $id)->first();

        return ['parentId' => $row->parent_id, 'label' => $row->label, 'version' => $row->version];
    }

    /** @return array<array-key, mixed> */
    public function current(string $entity, string $id): ?array
    {
        if (! array_key_exists($id, $this->current[$entity] ?? [])) {
            $this->current[$entity][$id] = $this->exists($entity, $id) ? self::read($this->store, $this->access, $entity, $id) : null;
        }

        return $this->current[$entity][$id];
    }

    /** @param array<array-key, mixed> $row */
    public function version(array $row): ?int
    {
        return $this->current($row['entity'], $row['id'])['version'] ?? null;
    }

    /** @param array<array-key, mixed> $row */
    public function baseline(array $row): void
    {
        if ($row['operation'] === 'skip') {
            return;
        }
        $version = $this->version($row);
        if ($row['operation'] === 'create') {
            ApiError::require($version === null && ! $this->store->table('deleted_identity')
                ->where(['kind' => $row['entity'], 'id' => $row['id']])->exists(), 'IDENTITY_CONFLICT');

            return;
        }
        ApiError::require($row['expected'] === $version
            && ($row['operation'] !== 'update' || $version < 2147483647), 'STALE_VERSION');
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public function native(array $row): array
    {
        ['entity' => $entity, 'id' => $id, 'operation' => $operation] = $row;
        $create = $operation === 'create';
        $command = IntakeInput::command($entity, $create);
        $schema = Wire::schema($command);
        $values = (array) $row['values'];
        $barcodes = $values['barcodes'] ?? [];
        unset($values['barcodes']);
        if ($create) {
            $values['id'] = $id;
        } else {
            $existing = (array) $this->current($entity, $id)['values'];
            if ($entity === 'place') {
                // The edit DTO intentionally hides parents the actor cannot read.
                $existing['parentId'] = $this->access->places[$id]->parent_id;
            }
            $values += array_intersect_key($existing, $schema);
            $values[$entity === 'place' ? 'expectedRevision' : 'expectedVersion'] = $row['expected'];
        }

        return [$command, Wire::normalize(Wire::parse(Wire::canonical((object) $values)), $schema, $this->input->path('catalog', $row).'/values'), $barcodes];
    }

    /** @return array<array-key, mixed> */
    public function topoChanges(): array
    {
        return array_filter($this->changes['place'] ?? [], static fn ($row) => in_array($row['operation'], ['create', 'update'], true));
    }

    /** Build the future hierarchy for visibility and guard discovery without mutating the database. */
    public function projected(): Access
    {
        $projected = clone $this->access;
        foreach ($this->topoChanges() as $id => $change) {
            $values = (array) $change['values'];
            $record = isset($projected->places[$id]) ? clone $projected->places[$id] : (object) [
                'id' => $id, 'revision' => 0, 'parent_id' => null, 'kind' => $values['kind'] ?? null,
                'storable' => false, 'phase' => ($values['kind'] ?? null) === 'room' ? 'commissioning' : null,
                'code' => '', 'label' => '', 'retired' => false, 'live_at' => null, 'room_id' => null,
            ];
            foreach (['parentId' => 'parent_id', 'storable' => 'storable', 'code' => 'code', 'label' => 'label'] as $field => $column) {
                if (array_key_exists($field, $values)) {
                    $record->{$column} = $values[$field];
                }
            }
            $projected->places[$id] = $record;
        }
        foreach ($projected->places as $id => $place) {
            $nearest = array_find($projected->path($id), static fn ($ancestor) => $projected->places[$ancestor]->kind === 'room');
            if ($place->room_id !== $nearest) {
                $projected->places[$id] = clone $place;
                $projected->places[$id]->room_id = $nearest;
            }
        }
        $projected->clearItemVisibility();

        return $projected;
    }

    /** @return array<array-key, mixed> */
    public function ordered(): array
    {
        $ordered = $visiting = [];
        $visit = function (array $row) use (&$visit, &$ordered, &$visiting): void {
            $key = $row['entity'].':'.$row['id'];
            if (isset($ordered[$key])) {
                return;
            }
            $path = $this->input->path('catalog', $row).'/values';
            ApiError::require(! isset($visiting[$key]), 'INVALID_FIELD', $path.'/parentId');
            $visiting[$key] = true;
            foreach (['parentId' => $row['entity'], 'categoryId' => 'category', 'itemId' => 'item'] as $field => $entity) {
                $value = $row['values']->{$field} ?? null;
                $parent = $this->changes[$entity][$value] ?? null;
                if ($parent !== null) {
                    $visit($parent);
                }
            }
            unset($visiting[$key]);
            $ordered[$key] = $row;
        };
        foreach ($this->input->submitted('catalog') as $row) {
            $visit($row);
        }

        return array_values($ordered);
    }

    /** @param array<array-key, mixed> $row */
    public function authority(array $row, Access $projected): void
    {
        $operation = $row['operation'];
        if (! in_array($operation, ['create', 'update'], true)) {
            return;
        }
        if ($row['entity'] !== 'place') {
            $this->access->action('catalog_write');

            return;
        }
        $place = $row['id'];
        $parent = $projected->places[$place]->parent_id;
        if ($operation === 'create') {
            $projected->action('manage_places', $parent === null ? [] : [$parent]);

            return;
        }
        $old = $this->access->places[$place];
        $affected = (new PlaceMaintenance($this->store, $this->access))->affected($place, [
            'parentId' => $parent, 'code' => $projected->places[$place]->code,
        ]);
        if ($old->parent_id !== $parent) {
            $from = $this->access->path($place);
            $to = $projected->path($parent);
            $fromTemple = end($from);
            $toTemple = end($to);
            if ($fromTemple !== false && $toTemple !== false && $fromTemple !== $toTemple) {
                $affected = [...$affected, $fromTemple, $toTemple];
            }
        }
        $current = array_values(array_filter($affected, fn ($id) => isset($this->access->places[$id])));
        $this->access->action('manage_places', $current);
        $projected->action('manage_places', $affected);
    }

    /** @param array<array-key,mixed> $row */
    public function preflight(array $row, Access $projected): void
    {
        ['entity' => $entity, 'id' => $id, 'operation' => $operation] = $row;
        if (! in_array($operation, ['create', 'update'], true)) {
            return;
        }
        [, $values, $barcodes] = $this->native($row);
        $path = $this->input->path('catalog', $row).'/values';
        try {
            $catalog = new Catalog($this->store, $this->access);
            if ($entity === 'item') {
                $old = $this->store->table('item')->where('id', $id)->first();
                $catalog->checkItem($id, $old, $values, $this->input->conversionIndices[$id] ?? [], false);
                (new Identifiers($this->store, $this->access))->checkBarcodes('item', $id, $barcodes);
                foreach ([$values['code'], ...($values['aliases'] ?? [])] as $code) {
                    $this->claimIdentity('item-code', $code, $id);
                }
                foreach ($barcodes as $barcode) {
                    $this->claimIdentity('barcode', $barcode, $id);
                }
                if ($values['retired'] ?? false) {
                    $this->checkRetirement($id, $projected);
                }
            } elseif ($entity === 'lot' || $entity === 'unit') {
                $this->validateTrace($entity, $id, $values, $catalog);
            } elseif ($entity === 'place') {
                $this->validatePlace($id, $projected);
            } else {
                $this->validateCategory($id, $values);
            }
        } catch (ApiError $error) {
            throw new ApiError($error->error, $error->field === null ? null : $path.$error->field);
        }
    }

    private function checkRetirement(string $id, Access $projected): void
    {
        $withdrawn = [];
        foreach ($this->input->plan['rooms'] as $room) {
            if ($room['action'] !== 'replace') {
                continue;
            }
            foreach ($room['targets'] as $target) {
                ApiError::require($target['key']['itemId'] !== $id || $target['qty'] === '0', 'REFERENCE_IN_USE');
            }
            $withdrawn = [...$withdrawn, ...$projected->descendants($room['roomId'], true, true)];
        }
        ApiError::require(! $this->store->table('holding')->where('item_id', $id)->where('qty', '>', 0)->whereNotIn('place_id', $withdrawn)->exists()
            && ! $this->store->loan()->where('a.item_id', $id)->where('la.remaining', '>', 0)->exists(), 'REFERENCE_IN_USE');
    }

    /** @param array<array-key,mixed> $values */
    private function validateTrace(string $entity, string $id, array $values, Catalog $catalog): void
    {
        if ($entity === 'lot') {
            $catalog->validateLotDates($values, '');
        }
        $item = $values['itemId'] ?? $this->current($entity, $id)['values']->itemId;
        $basis = (array) ($this->current('item', $item)['values'] ?? []);
        $proposed = (array) ($this->changes['item'][$item]['values'] ?? []) + $basis;
        // Serial edits use native custody visibility and leave tracking alone.
        if ($entity === 'unit' && ! isset($values['assetTag'])) {
            return;
        }
        ApiError::require(($proposed['tracking'] ?? null) === ($entity === 'lot' ? 'lot' : 'serial')
            && ! (($basis['retired'] ?? false) && ($proposed['retired'] ?? true)), 'ALLOCATION_MISMATCH');
        $identity = $entity === 'lot' ? ['item_id' => $item, 'code' => $values['code'] ?? null] : ['asset_tag' => $values['assetTag']];
        ApiError::require(! $this->store->table(self::TABLES[$entity])->where($identity)->where('id', '!=', $id)->exists(), 'IDENTITY_CONFLICT');
        if ($entity === 'unit' || isset($values['code'])) {
            $this->claimIdentity($entity, Wire::canonical($identity), $id);
        }
    }

    private function claimIdentity(string $kind, string $key, string $id, ?string $field = null): void
    {
        $identity = $kind.':'.$key;
        ApiError::require(! isset($this->claimedIdentities[$identity]) || $this->claimedIdentities[$identity] === $id,
            'IDENTITY_CONFLICT', $field);
        $this->claimedIdentities[$identity] = $id;
    }

    private function validatePlace(string $id, Access $projected): void
    {
        $new = $projected->places[$id];
        $parent = $new->parent_id === null ? null : $projected->places[$new->parent_id];
        $old = $this->access->places[$id] ?? null;
        $maintenance = new PlaceMaintenance($this->store, $projected);
        $maintenance->validateTree($id, $new->kind, $new->storable, $parent, $old);
        if ($old !== null && ($old->storable && ! $new->storable)) {
            $maintenance->requireNoStockHistory([$id]);
        }
        if ($old?->kind === 'shelf' && $old->room_id !== $new->room_id) {
            $maintenance->requireNoStockHistory($projected->descendants($id, false));
        }
        $places = new Places($this->store, $projected);
        $historical = $this->store->table('scan_identifier')->where('kind', 'place_path');
        foreach ($projected->descendants($id, false) as $descendant) {
            $path = $places->codePath($descendant, false);
            $this->claimIdentity('place-path', $path, $descendant, '/code');
            ApiError::require(! (clone $historical)->where('code', $path)->where('target_id', '!=', $descendant)->exists()
                && ! $this->store->table('scan_reservation')->where(['kind' => 'place_path', 'code' => $path])->exists(),
                'IDENTITY_CONFLICT', $new->parent_id !== $old?->parent_id ? '/parentId' : '/code');
        }
    }

    /** @param array<array-key,mixed> $values */
    private function validateCategory(string $id, array $values): void
    {
        $visited = [$id => true];
        $ancestor = $values['parentId'];
        CatalogMaintenance::requireActiveCategory($this->store, $ancestor,
            $this->current('category', $id)['values']->parentId ?? null, '/parentId');
        while ($ancestor !== null) {
            ApiError::require(! isset($visited[$ancestor]), 'INVALID_FIELD', '/parentId');
            $visited[$ancestor] = true;
            $change = (array) ($this->changes['category'][$ancestor]['values'] ?? []);
            $ancestor = array_key_exists('parentId', $change) ? $change['parentId']
                : $this->store->table('category')->where('id', $ancestor)->value('parent_id');
        }
        ApiError::require(! $this->store->table('category')->where('id', '!=', $id)->where('parent_id', $values['parentId'])
            ->whereRaw('lower(label) = lower(?)', [$values['label']])->exists(), 'IDENTITY_CONFLICT', '/label');
        $label = $this->store->db->scalar('SELECT lower(?::text)', [$values['label']]);
        $this->claimIdentity('category-label', Wire::canonical([$values['parentId'], $label]), $id, '/label');
    }

    public function masters(WriteScope $scope): void
    {
        foreach ($this->input->plan['catalog'] as $row) {
            ['entity' => $entity, 'id' => $id, 'operation' => $operation] = $row;
            if ($operation === 'skip') {
                continue;
            }
            $write = $operation !== 'verify';
            if ($entity !== 'place') {
                $scope->master(self::TABLES[$entity], $id, $write || $entity === 'unit');
            }
            if ($entity === 'category') {
                $scope->master('category_tree', 'tree', $write);
            }
            if ($write && $entity === 'item') {
                $scope->master('category_tree', 'tree');
                $old = (array) ($this->current($entity, $id)['values'] ?? []);
                $values = (array) $row['values'] + $old;
                foreach (array_merge([$old['code'] ?? null, $values['code'] ?? null], $old['aliases'] ?? [], $values['aliases'] ?? []) as $code) {
                    $scope->master('item_code', $code, true);
                }
                foreach ([$values['baseUnit'] ?? null, ...array_column($values['conversions'] ?? [], 'entryUnit')] as $unit) {
                    $scope->master('unit', $unit);
                }
                foreach ($values['barcodes'] ?? [] as $barcode) {
                    $scope->master('barcode', $barcode, true);
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public function write(array $row, string $now): array
    {
        ['changeId' => $change, 'id' => $id, 'entity' => $entity, 'operation' => $operation] = $row;
        $outcome = match ($operation) {
            'create' => 'created', 'update' => 'updated', 'verify' => 'unchanged', 'skip' => 'skipped',
            default => throw new \LogicException('Unknown intake catalog operation'),
        };
        $version = $row['expected'];
        if (in_array($operation, ['create', 'update'], true)) {
            [$command, $values, $barcodes] = $this->native($row);
            $create = $operation === 'create';
            $catalog = new Catalog($this->store, $this->access);
            $identifiers = new Identifiers($this->store, $this->access);
            $path = $this->input->path('catalog', $row).'/values';
            try {
                $result = match ($entity) {
                    'category' => (new CatalogMaintenance($this->store, $this->access))->category($command, $id, $values, $now),
                    'place' => $this->writePlace($row, $command, $values, $now),
                    'item' => $catalog->saveItem($id, $values, $now, $create, $this->input->conversionIndices[$id] ?? []),
                    'lot' => $catalog->saveLot($id, $values, $now, $create),
                    'unit' => $create ? $catalog->saveUnit($values, $now) : $identifiers->updateSerial($id, $values, $now),
                    default => throw new \LogicException('Unknown intake catalog entity'),
                };
                if ($barcodes !== []) {
                    $existing = $identifiers->displayCodes('item', $id)['barcodes'];
                    $identifiers->replaceBarcodes('item', $id, array_values(array_unique([...$existing, ...$barcodes])), $now);
                }
            } catch (ApiError $error) {
                throw new ApiError($error->error, $error->field === null ? null : $path.$error->field);
            }
            $version = $result['version'] ?? $result['revision'] ?? 1;
        }

        return ['changeId' => $change, 'id' => $id, 'version' => $version, 'outcome' => $outcome];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function writePlace(array $row, string $command, array $values, string $now): array
    {
        $id = $row['id'];
        if ($row['operation'] === 'update') {
            $values['expectedRevision'] = $this->access->places[$id]->revision;
        }

        return (new PlaceMaintenance($this->store, $this->access))->write($command, $id, $values, $this->access->places, $now);
    }
}
