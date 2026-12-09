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

    /** @var array<string, list<string>> */
    private array $eventDigests = [];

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

    public function discover(IntakeLineage $lineage, bool $fresh): void
    {
        if ($this->input->transaction()) {
            $this->transactions();
        }
        foreach ($this->input->plan['rooms'] ?? [] as $row) {
            $room = $row['roomId'];
            $replacing = $fresh && $row['action'] === 'replace';
            $this->reference('place', $room);
            if ($row['previousOpeningEventId'] !== null) {
                $this->event($row['previousOpeningEventId'], $replacing);
            }
            foreach ($row['targets'] as $target) {
                $this->holding($target['key']);
            }
            if (! $fresh) {
                continue;
            }
            $places = $this->access->descendants($room, true, true);
            foreach ([...$places, ...$this->projected->descendants($room, true, true)] as $leaf) {
                $this->reference('place', $leaf);
            }
            $opening = IntakeRooms::latest($this->store, $room);
            if ($opening !== null && (string) $opening->event_id !== $row['previousOpeningEventId']) {
                $this->event((string) $opening->event_id, $replacing);
            }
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

    private function transactions(): void
    {
        foreach ($this->input->plan['roomBasis'] as $row) {
            $this->reference('place', $row['roomId']);
        }
        foreach ($this->input->plan['placeBasis'] as $row) {
            $this->reference('place', $row['placeId']);
        }
        foreach ($this->input->plan['operations'] as $operation) {
            $id = $operation['id'];
            $native = $operation['input'];
            $places = $this->input->operationDetails[$id]['places'];
            $this->guards->discover(TransactionInput::COMMANDS[$operation['kind']], $native + ['id' => $id], []);
            foreach (TransactionInput::keys($operation) as $key) {
                $this->holding($key);
            }
            foreach ($native['lines'] ?? [] as $line) {
                $this->reference('item', $line['itemId']);
            }
            if ($operation['kind'] === 'recount') {
                $cutoff = $native['observedAt'];
                foreach ($this->store->table('holding as h')->whereIn('h.place_id', $places)
                    ->whereExists($this->store->table('stock_delta as d')->whereColumn('d.holding_id', 'h.id')
                        ->when($cutoff !== null, static fn ($query) => $query->where('d.effective_at', '<=', $cutoff)))
                    ->cursor() as $holding) {
                    $this->holding(Store::key($holding));
                }
            }
            $rows = $native['observations'] ?? array_merge(...array_column($native['lines'] ?? [], 'allocations'));
            foreach ($rows as $row) {
                foreach ($row['damageFrom'] as $use) {
                    $source = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
                        ->where('d.id', $use['deltaId'])->first(['h.*']);
                    ApiError::require($source !== null, 'NOT_FOUND');
                    $this->holding(Store::key($source));
                }
            }
        }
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
        self::observationReferences($row, $this->reference(...));
    }

    public static function visibleObservation(Store $store, Access $access, \stdClass $row): void
    {
        self::observationReferences($row, static function (string $entity, ?string $id) use ($store, $access): void {
            if ($id !== null) {
                IntakeCatalog::visibleReference($store, $access, $entity, $id);
            }
        });
    }

    /** @param callable(string, ?string): void $reference */
    private static function observationReferences(\stdClass $row, callable $reference): void
    {
        $reference('place', $row->place_id);
        $reference('item', $row->item_id);
        $reference('place', $row->collection_place_id);
        $snapshot = json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR);
        foreach ($snapshot['reviewedTargets'] as $key) {
            self::holdingReferences($key, $reference);
        }
    }

    private function event(string $id, bool $replacing): void
    {
        if (isset($this->eventDigests[$id])) {
            return;
        }
        $places = $this->access->visibleEvent($id);
        foreach ($places as $place) {
            $this->reference('place', $place);
        }
        $items = [];
        $native = $this->store->table('opening_revision')->where('event_id', $id)->first();
        if ($native !== null) {
            foreach ([$native->before_rows, $native->target_rows] as $rows) {
                foreach (json_decode($rows, true, 512, JSON_THROW_ON_ERROR) as $row) {
                    $this->holding($row['key']);
                    $items[] = $row['key']['itemId'];
                }
            }
        }
        $opening = $this->store->table('intake_opening')->where('event_id', $id)->first();
        if ($opening === null) {
            $this->eventDigests[$id] = [];

            return;
        }
        $identity = ['plan_id' => $opening->plan_id, 'version' => $opening->version, 'room_id' => $opening->room_id];
        $observations = $this->store->table('intake_opening_observation as l')
            ->join('intake_observation_revision as r', static fn ($join) => $join
                ->on('r.observation_id', '=', 'l.observation_id')->on('r.revision', '=', 'l.observation_revision'))
            ->join('intake_collection_revision as c', static fn ($join) => $join
                ->on('r.collection_id', '=', 'c.collection_id')->on('r.collection_revision', '=', 'c.revision'))
            ->where(['l.plan_id' => $opening->plan_id, 'l.version' => $opening->version, 'l.room_id' => $opening->room_id])
            ->get(['r.*', 'c.place_id as collection_place_id', 'c.snapshot as collection_snapshot']);
        foreach ($observations as $observation) {
            $this->observation($observation);
            $items[] = $observation->item_id;
        }
        if (! $replacing) {
            return;
        }
        $digests = $this->store->table('intake_evidence_link')->where($identity)->pluck('digest')->all();
        foreach ($observations as $observation) {
            foreach ([$observation->snapshot, $observation->collection_snapshot] as $snapshot) {
                $digests = [...$digests, ...array_column(json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR)['files'], 'digest')];
            }
        }
        // The event places and linked revisions retain the scope at opening time.
        $media = $this->store->table('intake_media as m')->join('attachment as a', 'a.id', '=', 'm.attachment_id')
            ->where(['m.plan_id' => $opening->plan_id, 'm.version' => $opening->version])
            ->where(fn ($query) => $query->whereIn('a.place_id', $places)
                ->orWhere(fn ($query) => $query->whereNull('a.place_id')->whereIn('a.item_id', array_unique($items))))
            ->get(['a.item_id', 'a.place_id', 'a.digest']);
        foreach ($media as $attachment) {
            $this->reference('item', $attachment->item_id);
            $this->reference('place', $attachment->place_id);
            $digests[] = $attachment->digest;
        }
        $this->eventDigests[$id] = array_values(array_unique($digests));
    }

    /** @return list<string> */
    public function eventDigests(string $id): array
    {
        return $this->eventDigests[$id];
    }

    /** @param array<array-key, mixed> $key */
    public function holding(array $key): void
    {
        self::holdingReferences($key, $this->reference(...));
    }

    /** @param array<array-key,mixed> $key
     * @param  callable(string, ?string): void  $reference
     */
    private static function holdingReferences(array $key, callable $reference): void
    {
        foreach (['place' => 'placeId', 'item' => 'itemId', 'lot' => 'lotId', 'unit' => 'unitId'] as $entity => $field) {
            $reference($entity, $key[$field]);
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

        if ($this->input->transaction()) {
            $targets = $this->guards->targets();
            $scope['place'] = array_values(array_unique([...($scope['place'] ?? []), ...$targets['placeIds']]));
            sort($scope['place'], SORT_STRING);
            if (isset($targets['resourceRefs'])) {
                $scope['_native'] = $targets['resourceRefs'];
            }
        }

        return $scope;
    }

    /** @param array<array-key, mixed> $scope */
    public static function visibleStored(Access $access, Store $store, array $scope): void
    {
        if (isset($scope['_native'])) {
            WriteScope::visibleStored($store, $access, [
                'resourceRefs' => $scope['_native'], 'placeIds' => [], 'itemIds' => [], 'uploadIds' => [], 'resources' => [],
            ]);
            unset($scope['_native']);
        }
        foreach ($scope as $entity => $ids) {
            foreach ($ids as $id) {
                IntakeCatalog::visibleReference($store, $access, $entity, $id);
            }
        }
    }
}
