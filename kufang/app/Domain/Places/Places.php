<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Catalog\Identifiers;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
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
            'id' => $id, 'parentId' => $this->visibleReference($place->parent_id), 'roomId' => $this->visibleReference($place->room_id),
            'code' => $place->code, 'label' => $place->label, 'kind' => $place->kind,
            'storable' => $place->storable, 'retired' => $place->retired, 'phase' => $place->phase,
            'revision' => $place->revision, 'liveAt' => $place->live_at === null ? null : Wire::instant($place->live_at),
        ];
    }

    public function codePath(string $id, bool $visibleOnly = true): string
    {
        $path = $visibleOnly ? $this->visiblePath($id) : $this->access->path($id);
        $codes = array_map(fn ($place) => $this->access->places[$place]->code, array_reverse($path));

        return implode('/', $codes);
    }

    /** @return list<string> */
    public function visiblePath(string $id): array
    {
        $path = [];
        foreach ($this->access->path($id) as $ancestor) {
            if (! $this->access->placeVisible($ancestor)) {
                break;
            }
            $path[] = $ancestor;
        }

        return $path;
    }

    public function visibleActive(string $id): bool
    {
        return array_all($this->visiblePath($id), fn ($ancestor) => ! $this->access->places[$ancestor]->retired);
    }

    public function visibleRoom(string $id): ?string
    {
        $room = $this->access->places[$id]->room_id;

        return $room !== null && in_array($room, $this->visiblePath($id), true) ? $room : null;
    }

    /** @return array<array-key, mixed> */
    public function summary(string $id): array
    {
        $this->access->visiblePlace($id);
        $place = $this->access->places[$id];

        return [
            'id' => $id, 'parentId' => $this->visibleReference($place->parent_id),
            'code' => $place->code, 'label' => $place->label, 'codePath' => $this->codePath($id),
            'storable' => $place->storable, 'retired' => $place->retired,
        ];
    }

    /** @return array<array-key, mixed> */
    public function editingResult(string $id): array
    {
        $place = $this->access->places[$id];
        $summary = [
            'id' => $id, 'parentId' => $this->visibleReference($place->parent_id),
            'code' => $place->code, 'label' => $place->label, 'codePath' => $this->codePath($id),
            'storable' => $place->storable, 'retired' => $place->retired,
        ];

        return $summary + [
            'roomId' => $this->visibleReference($place->room_id),
            'kind' => $place->kind, 'phase' => $place->phase, 'revision' => $place->revision,
            'liveAt' => $place->live_at === null ? null : Wire::instant($place->live_at),
        ] + (new Identifiers($this->store, $this->access))->displayCodes('place', $id);
    }

    private function visibleReference(?string $id): ?string
    {
        return $id !== null && $this->access->placeVisible($id) ? $id : null;
    }

    /**
     * @param  array<array-key, mixed>  $filter
     * @return array<array-key, mixed>
     */
    public function browse(array $filter, bool $contiguous = false): array
    {
        if ($filter['parentId'] !== null) {
            $this->access->visiblePlace($filter['parentId']);
        }
        $rows = [];
        foreach ($this->access->places as $place) {
            if (! $this->access->placeVisible($place->id)
                || (! $filter['includeRetired'] && ! ($contiguous ? $this->visibleActive($place->id) : $this->access->active($place->id)))) {
                continue;
            }
            $summary = $this->summary($place->id);
            if ($filter['parentId'] !== null && $summary['parentId'] !== $filter['parentId']) {
                continue;
            }
            if ($filter['q'] !== null && ! str_contains($summary['codePath'], $filter['q'])
                && ! str_contains(mb_strtolower($place->label), mb_strtolower($filter['q']))) {
                continue;
            }
            $row = $this->editingResult($place->id);
            if ($contiguous) {
                $row['roomId'] = $this->visibleRoom($place->id);
            }
            $rows[] = $row;
        }

        if ($contiguous) {
            $filter['_authRevision'] = $this->access->authorizationRevision();
        }

        return PageCursor::page($this->access, $contiguous ? 'warehouse-structure' : 'places', $filter, $rows, static fn ($row) => [$row['label'], $row['id']]);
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
        foreach ($this->access->path($id) as $ancestor) {
            ApiError::require(! $places[$ancestor]->retired, 'PLACE_INELIGIBLE');
        }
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
