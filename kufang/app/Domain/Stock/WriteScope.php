<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;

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
            case 'POST /items':
            case 'PUT /items/{id}':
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
                }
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

    private function master(string $table, ?string $id, bool $exclusive = false): void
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

    private function loan(?string $id): void
    {
        if ($id !== null) {
            $loan = $this->store->loan()->where('la.id', $id)->first();
            ApiError::require($loan !== null, 'NOT_FOUND');
            $this->place($loan->source_place_id);
            $this->ref('item', $loan->item_id);
            $this->trace(['lotId' => $loan->lot_id, 'unitId' => $loan->tracked_unit_id]);
            $this->master('member', $loan->member_id);
            $this->loans[$id] = true;
        }
    }

    /** @param list<string> $places */
    public function includeExistingInventory(array $places): void
    {
        foreach ($this->store->table('holding')->whereIn('place_id', $places)->get() as $holding) {
            $this->holdKey(Store::key($holding));
        }
    }

    public function guardMasters(): void
    {
        foreach (['unit', 'item', 'item_code', 'conversion', 'lot', 'tracked_unit', 'member', 'donor'] as $table) {
            $ids = $this->masters[$table] ?? [];
            ksort($ids, SORT_STRING);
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

    /** @param array<array-key, mixed> $targets */
    public static function visibleStored(Store $store, Access $access, array $targets): void
    {
        foreach ($targets['placeIds'] as $id) {
            $access->visiblePlace($id);
        }
        foreach ($targets['itemIds'] as $id) {
            ApiError::require($store->table('item')->where('id', $id)->exists(), 'NOT_FOUND');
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

        return ['placeIds' => $places, 'itemIds' => $items, 'uploadIds' => $uploads, 'attachmentIds' => [], 'resources' => $this->resources];
    }
}
