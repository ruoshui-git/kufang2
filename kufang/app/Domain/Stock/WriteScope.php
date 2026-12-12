<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Catalog\Identifiers;
use App\Domain\Media\Media;
use App\Domain\People\Attribution;
use App\Domain\People\People;
use App\Domain\Places\PlaceMaintenance;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class WriteScope
{
    /** @var array<string, true> */
    public array $places = [];

    /** @var array<string, true> */
    public array $readPlaces = [];

    /** @var array<string, true> */
    public array $updates = [];

    /** @var array<string, true> */
    public array $items = [];

    /** @var array<string, true> */
    public array $uploads = [];

    /** @var array<string, array<array-key, bool>> */
    public array $masters = [];

    /** @var array<array-key, true> */
    public array $events = [];

    /** @var array<string, true> */
    public array $loans = [];

    /** @var list<array{type: string, id: string, ownerId: string}> */
    public array $resources = [];

    /** @var array<string, array{kind:string,id:string,places?:list<string>}> */
    private array $resourceRefs = [];

    /** @var array<string, true> */
    private array $wholeEvents = [];

    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, string>  $target
     */
    public function discover(string $command, array $input, array $target, ?string $workflowOwner = null): void
    {
        $id = $target['id'] ?? $input['id'] ?? null;
        foreach (['itemId' => 'item', 'memberId' => 'member', 'donorId' => 'donor'] as $field => $table) {
            $this->ref($table, $input[$field] ?? null);
        }
        if ($command === 'POST /custody-recoveries') {
            $unit = $input['unitId'];
            $this->access->visibleUnit($unit);
            $this->master('tracked_unit', $unit, true);
            $this->master('item', $this->store->table('tracked_unit')->where('id', $unit)->value('item_id'));
        } else {
            $this->ref('tracked_unit', $input['unitId'] ?? null);
        }
        if ($command === 'POST /openings/declare' || $command === 'PUT /preferences/destinations/{kind}') {
            $this->place($input['placeId']);
        }
        if ($command === 'POST /openings/declare') {
            foreach ($input['allocations'] as $allocation) {
                $this->trace($allocation);
            }
        }
        foreach (['to', 'from'] as $name) {
            $this->place($input[$name] ?? null);
        }
        foreach ($input['lines'] ?? [] as $line) {
            $this->ref('item', $line['itemId'] ?? null);
            $this->ref('member', $line['memberId'] ?? null);
            $this->master('unit', $line['entryUnit'] ?? null);
            $this->place($line['from'] ?? null);
            $this->place($line['to'] ?? null);
            $this->loan($line['loanAllocationId'] ?? null);
            foreach ($line['loanAllocationIds'] ?? [] as $loan) {
                $this->loans[$loan] = true;
            }
            foreach ($line['allocations'] ?? [$line] as $allocation) {
                $this->trace($allocation);
            }
        }
        $operationPlaces = [];
        foreach ($input['lines'] ?? [] as $line) {
            foreach (['from', 'to'] as $key) {
                if (isset($line[$key])) {
                    $operationPlaces[] = $line[$key];
                }
            }
        }
        $operationPlaces = array_values(array_unique($operationPlaces));
        sort($operationPlaces, SORT_STRING);
        foreach (Attribution::ROLES as $role) {
            if (isset($input[$role.'Id'])) {
                $this->resource($role === 'activity' ? 'activity' : 'person', $input[$role.'Id'], $operationPlaces);
            }
        }
        foreach (['observations', 'adjustments', 'targets'] as $name) {
            foreach ($input[$name] ?? [] as $row) {
                $this->holdKey($row['key'], $name === 'observations');
                $this->trace($row);
            }
        }
        foreach ($input['placeIds'] ?? [] as $place) {
            $this->place($place);
        }
        foreach ($input['evidence'] ?? [] as $evidence) {
            $upload = $this->store->table('staged_upload')->where('id', $evidence['uploadId'])->first();
            ApiError::require($upload !== null && $upload->actor_id === $this->access->actor, 'NOT_FOUND');
            $this->uploads[$upload->id] = true;
        }
        if (isset($input['replacesCorrectionId'])) {
            $this->event($input['replacesCorrectionId'], false);
            $original = $this->store->table('event')->where('id', $input['replacesCorrectionId'])->value('original_id');
            if ($original !== null) {
                $this->event((string) $original, false);
            }
        }
        switch ($command) {
            case 'POST /events/{E}/signed-evidence':
                $this->wholeEvent($target['E'], true);
                $upload = $this->store->table('staged_upload')->where('id', $input['uploadId'])->first();
                ApiError::require($upload === null || $upload->actor_id === $this->access->actor, 'NOT_FOUND');
                if ($upload !== null) {
                    $this->uploads[$upload->id] = true;
                }
                break;
            case 'POST /items':
            case 'PUT /items/{id}':
                $this->master('category_tree', 'tree');
                if (isset($input['categoryId'])) {
                    $this->resource('category', $input['categoryId']);
                }
                $this->master('item', $id, true);
                if ($command === 'PUT /items/{id}') {
                    $this->ref('item', $id);
                }
                $this->master('unit', $input['baseUnit']);
                foreach ($input['conversions'] as $conversion) {
                    $this->master('unit', $conversion['entryUnit']);
                }
                foreach ([$input['code'], ...($input['aliases'] ?? []), ...$this->store->table('item_code')->where('item_id', $id)->pluck('code')->all()] as $code) {
                    $this->master('item_code', $code, true);
                }
                break;
            case 'DELETE /items/{id}':
                $this->access->visibleItem($id);
                $this->ref('item', $id);
                $this->master('item', $id, true);
                foreach ($this->store->table('item_code')->where('item_id', $id)->pluck('code') as $code) {
                    $this->master('item_code', $code, true);
                }
                break;
            case 'PUT /operator/catalog/categories/{id}/archive':
                ApiError::require($this->access->mode('catalog_read') === 'direct', 'NOT_FOUND');
                $this->master('category_tree', 'tree', true);
                $this->resource('category', $id);
                $this->master('category', $id, true);
                break;
            case 'POST /catalog/categories':
            case 'PUT /catalog/categories/{id}':
            case 'DELETE /catalog/categories/{id}':
                $this->master('category_tree', 'tree', true);
                if ($command !== 'POST /catalog/categories') {
                    $this->resource('category', $id);
                }
                if (isset($input['parentId'])) {
                    $this->resource('category', $input['parentId']);
                }
                break;
            case 'POST /catalog/unit-categories':
            case 'PUT /catalog/unit-categories/{code}':
            case 'POST /catalog/units':
            case 'PUT /catalog/units/{code}':
                $table = str_contains($command, 'unit-categories') ? 'unit_category' : 'unit';
                $code = $target['code'] ?? $input['code'];
                $this->master('unit_labels', $table, true);
                $this->master($table, $code, true);
                if (isset($input['categoryCode'])) {
                    $this->resource('unit_category', $input['categoryCode']);
                }
                if (str_starts_with($command, 'PUT ')) {
                    $this->resource($table, $code);
                }
                break;
            case 'POST /places':
            case 'PUT /places/{id}':
            case 'DELETE /places/{id}':
                (new PlaceMaintenance($this->store, $this->access))->discover($this, $command, $id, $input);
                break;
            case 'POST /people/members':
            case 'PUT /people/members/{id}':
            case 'POST /people/attributions':
            case 'PUT /people/attributions/{id}':
            case 'POST /activities/types':
            case 'PUT /activities/types/{id}':
            case 'DELETE /activities/types/{id}':
            case 'POST /activities':
            case 'PUT /activities/{id}':
            case 'DELETE /activities/{id}':
                $this->people($command, $id, $input);
                break;
            case 'PUT /units/tracked/{id}':
                $this->resource('unit_custody', $id);
                $this->master('tracked_unit', $id, true);
                break;
            case 'PUT /identifiers/{kind}/{id}/barcodes':
                $kind = $target['kind'];
                if ($kind === 'place') {
                    $this->place($id);
                } elseif ($kind === 'unit') {
                    $this->resource('unit_custody', $id);
                    $this->master('tracked_unit', $id, true);
                } else {
                    $this->resource($kind === 'lot' ? 'lot_visible' : 'item_visible', $id);
                    $this->master($kind, $id, true);
                }
                foreach ($input['barcodes'] as $barcode) {
                    $this->master('barcode', $barcode, true);
                }
                break;
            case 'POST /lots':
            case 'PUT /lots/{id}':
                $this->master('lot', $id, true);
                if ($command === 'PUT /lots/{id}') {
                    $this->ref('lot', $id);
                }
                break;
            case 'POST /units/tracked':
                $this->master('tracked_unit', $id, true);
                break;
            case 'POST /places/{id}/retire':
            case 'POST /rooms/{id}/go-live':
            case 'POST /openings/replace':
                $root = $input['roomId'] ?? $id;
                $this->access->visiblePlace($root);
                $this->updates[$root] = true;
                $this->place($root, false);
                foreach ($this->access->descendants($root, true, $command !== 'POST /places/{id}/retire') as $leaf) {
                    $this->place($leaf);
                }
                break;
            case 'POST /events/{E}/corrections':
                $this->event($target['E']);
                if ($input['mode'] === 'reverse') {
                    $this->eventTrace($target['E']);
                }
                break;
            case 'POST /custody-recoveries':
                $source = $input['sourceEventId'];
                $unit = $input['unitId'];
                $this->event($source, false);
                $prior = $this->store->reversedRecovery($source, $unit);
                $this->place($prior->origin_id ?? $this->store->physicalLossOrigin($source, $unit));
                $this->loan($input['loanAllocationId']);
                break;
            case 'POST /counts':
                $this->resources[] = ['type' => 'count', 'id' => $id, 'ownerId' => $this->access->actor];
                break;
            case 'POST /counts/{id}/confirm':
                $this->discoverCount($id, $workflowOwner);
                break;
            case 'PUT /admin/grants':
                ApiError::require($this->store->table('account')->where('id', $input['accountId'])->exists(), 'NOT_FOUND');
                foreach ($input['grants'] as $grant) {
                    $this->place($grant['placeId'], false);
                }
                break;
        }
    }

    public function place(?string $place, bool $affected = true): void
    {
        if ($place !== null) {
            $this->access->visiblePlace($place);
            $this->readPlaces[$place] = true;
            if ($affected) {
                $this->places[$place] = true;
            }
        }
    }

    /** @param array<array-key, mixed> $key */
    public function holdKey(array $key, bool $affected = true): void
    {
        $this->place($key['placeId'], $affected);
        $this->ref('item', $key['itemId']);
        $this->trace($key);
    }

    public function wholeEvent(string $id, bool $affected = false, bool $checkUnits = true): void
    {
        $this->event($id, $affected);
        $this->wholeEvents[$id] = true;
        foreach ($this->store->table('allocation')->where('event_id', $id)->get() as $allocation) {
            $this->ref('item', $allocation->item_id);
            $this->ref('lot', $allocation->lot_id);
            if ($allocation->tracked_unit_id !== null) {
                $this->resource('unit_custody', $allocation->tracked_unit_id, check: $checkUnits);
                if (! $checkUnits) {
                    $this->master('tracked_unit', $allocation->tracked_unit_id, true);
                }
            }
        }
        foreach ($this->store->table('count_session as c')->join('count_row as r', 'r.count_id', '=', 'c.id')
            ->where('c.event_id', $id)->get(['r.*']) as $row) {
            $this->holdKey(Store::key($row), false);
            if ($row->tracked_unit_id !== null) {
                $this->resource('unit_custody', $row->tracked_unit_id, check: $checkUnits);
            }
        }
        $opening = $this->store->table('opening_revision')->where('event_id', $id)->first();
        if ($opening !== null) {
            foreach ([$opening->before_rows, $opening->target_rows] as $rows) {
                foreach (json_decode($rows, true, 512, JSON_THROW_ON_ERROR) as $row) {
                    $this->holdKey($row['key'], false);
                    if ($row['key']['unitId'] !== null) {
                        $this->resource('unit_custody', $row['key']['unitId'], check: $checkUnits);
                    }
                }
            }
        }
        foreach ($this->store->table('loan_delta as d')->join('loan_allocation as a', 'a.id', '=', 'd.loan_allocation_id')
            ->where('d.event_id', $id)->pluck('a.source_place_id')->unique() as $source) {
            $this->place($source, false);
        }
    }

    public function wholeCount(string $id, bool $checkUnits = true): void
    {
        $this->discoverCount($id, checkUnits: $checkUnits);
    }

    private function discoverCount(string $id, ?string $workflowOwner = null, ?bool $checkUnits = null): void
    {
        $count = $this->store->table('count_session')->where('id', $id)->first();
        ApiError::require($count !== null && $count->actor_id === ($workflowOwner ?? $this->access->actor), 'NOT_FOUND');
        if ($workflowOwner === null) {
            $this->resources[] = ['type' => 'count', 'id' => $id, 'ownerId' => $count->actor_id];
        }
        foreach ($this->store->table('count_scope')->where('count_id', $id)->pluck('place_id') as $place) {
            $this->place($place);
        }
        foreach ($this->store->table('count_row')->where('count_id', $id)->get() as $row) {
            $this->holdKey(Store::key($row));
            $this->trace(['damageFrom' => json_decode($row->damage_from, true, 512, JSON_THROW_ON_ERROR)]);
            if ($checkUnits !== null && $row->tracked_unit_id !== null) {
                $this->resource('unit_custody', $row->tracked_unit_id, check: $checkUnits);
            }
        }
    }

    /** @param array<array-key, mixed> $basis */
    public function approvalBasis(array $basis): void
    {
        foreach ($basis['scope'] as $place) {
            $this->place($place['placeId']);
        }
        foreach ($basis['rows'] as $row) {
            $this->holdKey($row['key'] + ['damageFrom' => $row['damageFrom']], false);
        }
        foreach ($basis['loanBasis'] as $loan) {
            $this->loan($loan['loanAllocationId'], false);
        }
    }

    public function requireCurrentUnits(bool $check = true): void
    {
        foreach (array_keys($this->masters['tracked_unit'] ?? []) as $unit) {
            $this->resource('unit_custody', $unit, check: $check);
        }
    }

    /** @param array<array-key, mixed> $allocation */
    private function trace(array $allocation): void
    {
        $this->ref('lot', $allocation['lotId'] ?? null);
        $this->ref('tracked_unit', $allocation['unitId'] ?? null);
        foreach ($allocation['damageFrom'] ?? [] as $damage) {
            $place = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
                ->where('d.id', $damage['deltaId'])->value('h.place_id');
            ApiError::require($place !== null, 'NOT_FOUND');
            $this->place($place, false);
        }
    }

    public function ref(string $table, ?string $id): void
    {
        if ($id === null) {
            return;
        }
        $this->master($table, $id, $table === 'tracked_unit');
        if ($table === 'item') {
            ApiError::require($this->store->table('item')->where('id', $id)->exists(), 'NOT_FOUND');
            $this->items[$id] = true;

            return;
        }
        $row = $this->store->table($table)->where('id', $id)->first();
        ApiError::require($row !== null, 'NOT_FOUND');
        if (isset($row->item_id)) {
            if ($table === 'tracked_unit') {
                $this->access->visibleTraceItem($row->item_id, $id);
            }
            $this->items[$row->item_id] = true;
            $this->master('item', $row->item_id);
        }
    }

    public function master(string $table, ?string $id, bool $exclusive = false): void
    {
        if ($id !== null) {
            $this->masters[$table][$id] = $exclusive || ($this->masters[$table][$id] ?? false);
        }
    }

    private function event(string $id, bool $affected = true): void
    {
        $this->events[$id] = true;
        foreach ($this->access->visibleEvent($id) as $place) {
            $this->place($place, $affected);
        }
    }

    private function eventTrace(string $id): void
    {
        foreach ($this->store->table('allocation')->where('event_id', $id)->get() as $row) {
            $this->ref('item', $row->item_id);
            $this->trace(['lotId' => $row->lot_id, 'unitId' => $row->tracked_unit_id]);
        }
        foreach ($this->store->table('loan_delta')->where('event_id', $id)->pluck('loan_allocation_id') as $loan) {
            $this->loan($loan);
        }
    }

    private function loan(?string $id, bool $affected = true): void
    {
        if ($id !== null) {
            $loan = $this->store->loan()->where('la.id', $id)->first();
            ApiError::require($loan !== null, 'NOT_FOUND');
            $this->place($loan->source_place_id, $affected);
            $this->ref('item', $loan->item_id);
            $this->trace(['lotId' => $loan->lot_id, 'unitId' => $loan->tracked_unit_id]);
            $this->master('member', $loan->member_id);
            $this->loans[$id] = true;
        }
    }

    /** @param list<string> $places */
    public function includeExistingInventory(array $places, bool $locksOnly = false): void
    {
        foreach ($this->store->table('holding')->whereIn('place_id', $places)->get() as $holding) {
            if ($locksOnly) {
                $this->master('item', $holding->item_id);
                $this->master('lot', $holding->lot_id);
                $this->master('tracked_unit', $holding->tracked_unit_id, true);
            } else {
                $this->holdKey(Store::key($holding));
            }
        }
    }

    public function guardMasters(): void
    {
        foreach (['category_tree', 'category', 'unit_labels', 'unit_category', 'unit', 'item', 'item_code',
            'conversion', 'lot', 'tracked_unit', 'member', 'donor', 'person', 'activity', 'activity_type', 'barcode'] as $table) {
            if ($table === 'activity_type') {
                foreach (array_keys($this->masters['activity'] ?? []) as $id) {
                    $this->master('activity_type', $this->store->table('activity')->where('id', $id)->value('type_id'));
                }
            }
            $ids = $this->masters[$table] ?? [];
            ksort($ids, SORT_STRING);
            if ($table === 'item' && count($ids) > 1) {
                $this->guardItems($ids);

                continue;
            }
            foreach ($ids as $id => $exclusive) {
                $this->store->guard($table, (string) $id, ! $exclusive);
            }
        }
        $events = array_keys($this->events);
        sort($events, SORT_NUMERIC);
        foreach ($events as $id) {
            $this->store->guard('event', (string) $id);
        }
        $loans = array_keys($this->loans);
        sort($loans, SORT_STRING);
        foreach ($loans as $id) {
            $this->store->guard('loan_allocation', $id);
            $this->store->table('loan_allocation')->where('id', $id)->lockForUpdate()->first();
        }
    }

    /** @param array<array-key, bool> $ids Item IDs in guard order. */
    private function guardItems(array $ids): void
    {
        foreach (array_chunk($ids, 250, true) as $batch) {
            $guards = [];
            foreach ($batch as $id => $exclusive) {
                $guards[] = ['ordinal' => count($guards), 'key' => 'item:'.$id, 'write_lock' => $exclusive];
            }
            // PostgreSQL evaluates these volatile output expressions after sorting by the guard ordinal.
            $this->store->db->select(
                'SELECT CASE WHEN g.write_lock THEN pg_advisory_xact_lock(hashtextextended(g.key, 0))
                             ELSE pg_advisory_xact_lock_shared(hashtextextended(g.key, 0)) END
                FROM jsonb_to_recordset(?::jsonb) AS g(ordinal integer, key text, write_lock boolean)
                ORDER BY g.ordinal',
                [json_encode($guards, JSON_THROW_ON_ERROR)],
            );
        }
    }

    /** @param array<array-key,mixed> $input */
    private function people(string $command, string $id, array $input): void
    {
        $table = People::table($command);
        $this->master($table, $id, true);
        if (! str_starts_with($command, 'POST ')) {
            $this->resource($table, $id);
            foreach ((new People($this->store, $this->access))->scope($table, $id) as $place) {
                $this->place($place, false);
            }
        }
        if (isset($input['typeId'])) {
            $this->resource('activity_type', $input['typeId']);
        }
        foreach ($input['scopes'] ?? [] as $scope) {
            $this->place($scope['placeId'], false);
        }
    }

    /** @param list<string>|null $places */
    private function resource(string $kind, string $id, ?array $places = null, bool $check = true): void
    {
        $ref = ['kind' => $kind, 'id' => $id] + ($places === null ? [] : ['places' => $places]);
        if ($check) {
            self::visibleResource($this->store, $this->access, $ref);
        }
        $this->resourceRefs[Wire::canonical($ref)] = $ref;
        $this->master($kind, $id);
    }

    public function recheckMasters(): void
    {
        foreach ($this->resourceRefs as $ref) {
            self::visibleResource($this->store, $this->access, $ref);
        }
        foreach (['lot', 'tracked_unit', 'member', 'donor'] as $table) {
            foreach ($this->masters[$table] ?? [] as $id => $exclusive) {
                if (! $exclusive) {
                    ApiError::require($this->store->table($table)->where('id', $id)->exists(), 'NOT_FOUND');
                }
            }
        }
    }

    /** @param array{kind:string,id:string,places?:list<string>} $ref */
    private static function visibleResource(Store $store, Access $access, array $ref): void
    {
        ['kind' => $kind, 'id' => $id] = $ref;
        if (isset($ref['places'])) {
            (new Attribution($store, $access))->visible($kind, $id, $ref['places']);

            return;
        }
        if ($kind === 'unit_custody') {
            $access->visibleUnit($id);

            return;
        }
        if ($kind === 'item_visible') {
            $access->visibleItem($id);

            return;
        }
        if ($kind === 'lot_visible') {
            ApiError::require((new Identifiers($store, $access))->lotVisible($id), 'NOT_FOUND');

            return;
        }
        $key = in_array($kind, ['unit', 'unit_category'], true) ? 'code' : 'id';
        ApiError::require($store->table($kind)->where($key, $id)->exists(), 'NOT_FOUND');
    }

    /** @param array<array-key, mixed> $targets */
    public static function visibleStored(Store $store, Access $access, array $targets): void
    {
        if (isset($targets['deleted'])) {
            ['kind' => $kind, 'id' => $id] = $targets['deleted'];
            $tombstone = $store->table('deleted_identity')->where(['kind' => $kind, 'id' => $id])->first();
            ApiError::require($tombstone !== null, 'NOT_FOUND');
            if ($kind === 'place') {
                $scope = explode(',', trim($tombstone->place_scope, '{}'));
                ApiError::require($access->modeAtDeletedPlace('read', $scope) === 'direct', 'NOT_FOUND');
            } else {
                $access->action(in_array($kind, ['activity', 'activity_type'], true) ? 'manage_people' : 'catalog_write');
            }
        }
        foreach ($targets['resourceRefs'] ?? [] as $ref) {
            self::visibleResource($store, $access, $ref);
        }
        foreach ($targets['placeIds'] as $id) {
            $access->visiblePlace($id);
        }
        foreach (array_chunk(array_unique($targets['itemIds']), 250) as $ids) {
            ApiError::require($store->table('item')->whereIn('id', $ids)->count() === count($ids), 'NOT_FOUND');
        }
        foreach ($targets['uploadIds'] as $id) {
            ApiError::require($store->table('staged_upload')->where('id', $id)->where('actor_id', $access->actor)->exists(), 'NOT_FOUND');
        }
        foreach ($targets['attachmentIds'] ?? [] as $id) {
            $attachment = $store->table('attachment')->where('id', $id)->where('detached', false)->first();
            ApiError::require($attachment !== null, 'NOT_FOUND');
            (new Media($store))->authorize($attachment, $access);
        }
        foreach ($targets['resources'] as $resource) {
            ApiError::require($resource['ownerId'] === $access->actor, 'NOT_FOUND');
        }
        foreach ($targets['wholeEvents'] ?? [] as $event) {
            (new self($store, $access))->wholeEvent($event);
        }
    }

    /** @return array<array-key, mixed> */
    public function targets(): array
    {
        $places = array_keys($this->readPlaces);
        $items = array_keys($this->items);
        $uploads = array_keys($this->uploads);
        sort($places, SORT_STRING);
        sort($items, SORT_STRING);
        sort($uploads, SORT_STRING);

        return ['placeIds' => $places, 'itemIds' => $items, 'uploadIds' => $uploads, 'attachmentIds' => [], 'resources' => $this->resources]
            + ($this->resourceRefs === [] ? [] : ['resourceRefs' => array_values($this->resourceRefs)])
            + ($this->wholeEvents === [] ? [] : ['wholeEvents' => array_map('strval', array_keys($this->wholeEvents))]);
    }
}
