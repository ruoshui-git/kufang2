<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Places\PlaceMaintenance;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Stock\WriteScope;

final class IntakeScope
{
    /** @var array<array-key, mixed> */
    private array $refs = [];

    public readonly WriteScope $guards;

    public readonly Access $projected;

    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly IntakeInput $input,
        private readonly IntakeCatalog $catalog,
    ) {
        $this->guards = new WriteScope($store, $access);
        $this->projected = $catalog->projected();
    }

    public function discover(IntakeLineage $lineage): void
    {
        foreach ($this->input->plan['rooms'] as $row) {
            $room = $row['roomId'];
            $this->reference('place', $room);
            foreach ([...$this->access->descendants($room, true, true), ...$this->projected->descendants($room, true, true)] as $leaf) {
                $this->reference('place', $leaf);
            }
            if ($row['previousOpeningEventId'] !== null) {
                $this->event($row['previousOpeningEventId']);
            }
            foreach ($row['targets'] as $target) {
                $this->holding($target['key']);
            }
            $places = $this->access->descendants($room, true, true);
            foreach ($this->store->table('holding')->whereIn('place_id', $places)->where('qty', '>', 0)->cursor() as $holding) {
                $this->holding(Store::key($holding));
            }
        }
        foreach ($this->input->plan['catalog'] as $row) {
            ['entity' => $entity, 'id' => $id, 'operation' => $operation] = $row;
            if ($operation === 'skip') {
                if ($this->catalog->exists($entity, $id)) {
                    $this->reference($entity, $id);
                }

                continue;
            }
            $this->reference($entity, $id);
            foreach (['parentId' => $entity, 'categoryId' => 'category', 'itemId' => 'item'] as $field => $kind) {
                $this->reference($kind, $row['values']->{$field} ?? null);
            }
            $old = $this->catalog->current($entity, $id);
            if ($old !== null) {
                $oldValues = $old['values'];
                $this->reference('category', $oldValues->categoryId ?? null);
                $this->reference('item', $oldValues->itemId ?? null);
                if ($entity !== 'place') {
                    $this->reference($entity, $oldValues->parentId ?? null);
                }
            }
            if ($entity === 'item') {
                $values = (array) $row['values'] + (array) ($old['values'] ?? []);
                ApiError::require($operation === 'verify' || $this->store->table('unit')->where('code', $values['baseUnit'])->exists(),
                    'NOT_FOUND');
                if ($operation !== 'verify') {
                    $this->identifierScope($row);
                }
            }
            if ($entity !== 'place' || ! in_array($operation, ['create', 'update'], true)) {
                continue;
            }
            $proposed = $this->projected->places[$id];
            if ($old !== null && $operation === 'update') {
                $oldAffected = (new PlaceMaintenance($this->store, $this->access))->affected($id, [
                    'parentId' => $proposed->parent_id, 'code' => $proposed->code,
                ]);
                foreach ($oldAffected as $affected) {
                    $this->reference('place', $affected);
                }
            }
            $this->reference('place', $proposed->parent_id);
            $this->reference('place', $proposed->room_id);
            if ($old !== null) {
                $this->reference('place', $this->access->places[$id]->parent_id);
                $this->reference('place', $this->access->places[$id]->room_id);
            }
        }
        foreach ($this->input->plan['collections'] as $row) {
            $this->reference('place', $row['placeId']);
            $prior = $lineage->collection($row['id']);
            $this->reference('place', $prior?->place_id);
            $this->reference('place', $lineage->bySource('collection', $row)?->place_id);
        }
        foreach ($this->input->plan['observations'] as $row) {
            $collection = $lineage->collection($row['collectionId']);
            ApiError::require($collection !== null || $lineage->includesCollection($row['collectionId']), 'NOT_FOUND');
            $this->reference('place', $collection?->place_id);
            $this->reference('place', $row['placeId']);
            $this->reference('item', $row['itemId']);
            $prior = $lineage->observation($row['id']);
            if ($prior !== null) {
                $this->observation($prior);
            }
            $source = $lineage->bySource('observation', $row);
            if ($source !== null) {
                $this->observation($source);
            }
            foreach ($row['reviewedTargets'] as $key) {
                $this->holding($key);
            }
        }
        foreach ($this->input->plan['media'] as $row) {
            $this->reference('place', $row['placeId']);
            $this->reference('item', $row['itemId']);
            $this->guards->master('item', $row['itemId'], true);
        }
        $this->catalog->masters($this->guards);
    }

    /** @param array<array-key,mixed> $row */
    private function identifierScope(array $row): void
    {
        $values = (array) $row['values'];
        $codes = array_filter([$values['code'] ?? null, ...($values['aliases'] ?? [])]);
        foreach ($this->store->table('item_code')->whereIn('code', $codes)->pluck('item_id') as $id) {
            $this->reference('item', $id);
        }
        foreach ($this->store->table('scan_identifier')->where('kind', 'barcode')->whereIn('code', $values['barcodes'] ?? [])
            ->get(['target_id', 'target_kind']) as $barcode) {
            $this->reference($barcode->target_kind, $barcode->target_id);
        }
    }

    public function observation(\stdClass $row): void
    {
        $this->reference('place', $row->place_id);
        $this->reference('item', $row->item_id);
        $this->reference('place', $row->collection_place_id);
        $snapshot = json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR);
        foreach ($snapshot['reviewedTargets'] as $key) {
            $this->holding($key);
        }
    }

    public function event(string $id): void
    {
        foreach ($this->access->visibleEvent($id) as $place) {
            $this->reference('place', $place);
        }
        $native = $this->store->table('opening_revision')->where('event_id', $id)->first();
        if ($native !== null) {
            foreach ([$native->before_rows, $native->target_rows] as $rows) {
                foreach (json_decode($rows, true, 512, JSON_THROW_ON_ERROR) as $row) {
                    $this->holding($row['key']);
                }
            }
        }
        $observations = $this->store->table('intake_opening as o')->join('intake_opening_observation as l', static fn ($join) => $join
            ->on('o.plan_id', '=', 'l.plan_id')->on('o.version', '=', 'l.version')->on('o.room_id', '=', 'l.room_id'))
            ->join('intake_observation_revision as r', static fn ($join) => $join
                ->on('r.observation_id', '=', 'l.observation_id')->on('r.revision', '=', 'l.observation_revision'))
            ->join('intake_collection_revision as c', static fn ($join) => $join
                ->on('r.collection_id', '=', 'c.collection_id')->on('r.collection_revision', '=', 'c.revision'))
            ->where('o.event_id', $id)->get(['r.*', 'c.place_id as collection_place_id']);
        foreach ($observations as $observation) {
            $this->observation($observation);
        }
    }

    /** @param array<array-key, mixed> $key */
    public function holding(array $key): void
    {
        foreach (['place' => 'placeId', 'item' => 'itemId', 'lot' => 'lotId', 'unit' => 'unitId'] as $entity => $field) {
            $this->reference($entity, $key[$field]);
        }
    }

    public function reference(string $entity, ?string $id): void
    {
        if ($id === null || isset($this->refs[$entity][$id])) {
            return;
        }
        $exists = $this->catalog->exists($entity, $id);
        if ($exists) {
            $this->catalog->visible($entity, $id);
        } else {
            ApiError::require($this->catalog->creating($entity, $id) && $this->visibleWhenCreated($entity, $id), 'NOT_FOUND');
        }
        $this->refs[$entity][$id] = true;
        if ($entity === 'place') {
            ApiError::require($this->projected->placeVisible($id), 'NOT_FOUND');
            if ($exists) {
                $this->guards->place($id);
            }
        } else {
            $this->guards->master(IntakeCatalog::TABLES[$entity], $id, $entity === 'unit');
        }
    }

    private function visibleWhenCreated(string $entity, string $id): bool
    {
        if ($entity === 'place' || $this->access->mode('catalog_read') === 'direct') {
            return true;
        }
        $key = match ($entity) {
            'item' => 'itemId',
            'lot' => 'lotId',
            'unit' => 'unitId',
            default => null,
        };
        if ($key === null) {
            return false;
        }
        foreach ($this->input->plan['rooms'] as $room) {
            if ($room['action'] === 'replace' && array_any($room['targets'], fn ($target) => $target['qty'] !== '0'
                && $target['key'][$key] === $id && $this->projected->placeVisible($target['key']['placeId']))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<array-key, mixed> */
    public function frozen(): array
    {
        $scope = array_map('array_keys', $this->refs);
        foreach ($scope as &$ids) {
            sort($ids, SORT_STRING);
        }

        return $scope;
    }

    /** @param array<array-key, mixed> $scope */
    public static function visibleStored(Access $access, Store $store, array $scope): void
    {
        foreach ($scope as $entity => $ids) {
            foreach ($ids as $id) {
                IntakeCatalog::visibleReference($store, $access, $entity, $id);
            }
        }
    }
}
