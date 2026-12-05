<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use stdClass;

final class Destinations
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{place: ?array<array-key, mixed>} */
    public function read(string $kind): array
    {
        $id = $this->store->table('remembered_destination')
            ->where(['account_id' => $this->access->actor, 'kind' => $kind])->value('place_id');
        $place = $id === null ? null : ($this->access->places[$id] ?? null);
        $room = $place?->room_id === null ? null : ($this->access->places[$place->room_id] ?? null);
        if ($place === null || ! $place->storable || $room?->phase !== 'live' || ! $this->access->active($id)
            || ! $this->access->placeVisible($id) || $this->access->mode($kind, $id) !== 'direct') {
            return ['place' => null];
        }

        return ['place' => (new Places($this->store, $this->access))->summary($id)];
    }

    /**
     * @param  array<string, stdClass>  $locks
     * @return array{place: ?array<array-key, mixed>}
     */
    public function save(string $kind, ?string $id, array $locks, string $now): array
    {
        $this->store->guard('destination', $this->access->actor.':'.$kind);
        $identity = ['account_id' => $this->access->actor, 'kind' => $kind];
        if ($id === null) {
            $this->store->table('remembered_destination')->where($identity)->delete();
        } else {
            $this->access->action($kind, [$id]);
            $place = $locks[$id];
            ApiError::require($place->storable && array_all($this->access->path($id), static fn ($key) => ! $locks[$key]->retired),
                'PLACE_INELIGIBLE');
            ApiError::require(($locks[$place->room_id]->phase ?? null) === 'live', 'ROOM_PHASE');
            $this->store->table('remembered_destination')->upsert($identity + ['place_id' => $id],
                ['account_id', 'kind'], ['place_id']);
        }
        $this->store->audit($this->access->actor, $now, 'destination', $kind, 'remember', ['placeId' => $id]);

        return ['place' => $id === null ? null : (new Places($this->store, $this->access))->summary($id)];
    }
}
