<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\StockDependencies;
use stdClass;

final class Places
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array<array-key, mixed> */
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

    /**
     * @param  array<string, stdClass>  $places
     * @param  list<string>  $scope
     * @return array<array-key, mixed>
     */
    public function retire(string $id, array $scope, array $places, int $expected, string $now): array
    {
        $place = $places[$id];
        ApiError::require($place->revision === $expected && $expected < 2147483647, 'STALE_VERSION');
        $this->access->action('retire_place', array_unique([$id, ...$scope]));
        ApiError::require(! $place->retired, 'PLACE_INELIGIBLE');
        (new StockDependencies($this->store))->requireEmpty([], $scope);
        $this->store->table('place')->where('id', $id)->update(['retired' => true, 'revision' => $expected + 1]);
        if ($place->room_id !== null && $place->room_id !== $id) {
            $this->bump([$place->room_id], $places);
        }
        $this->store->audit($this->access->actor, $now, 'place', $id, 'retire', ['revision' => $expected + 1]);

        return ['id' => $id, 'revision' => $expected + 1, 'retired' => true];
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, stdClass>  $places
     */
    public function bump(array $ids, array $places): void
    {
        foreach (array_unique($ids) as $id) {
            ApiError::require($places[$id]->revision < 2147483647, 'STALE_VERSION');
            $this->store->table('place')->where('id', $id)->increment('revision');
        }
    }
}
