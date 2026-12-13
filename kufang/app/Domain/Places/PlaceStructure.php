<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Commissioning\GoLiveQueries;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class PlaceStructure
{
    private readonly Places $places;

    /** @var array<string,true>|null */
    private ?array $blockedRetire = null;

    public function __construct(private readonly Store $store, private readonly Access $access)
    {
        $this->places = new Places($store, $access);
    }

    public function canCreateRoot(): bool
    {
        return $this->access->mode('manage_places') === 'direct';
    }

    public function canEdit(string $id): bool
    {
        return $this->manages($id) && $this->access->active($id);
    }

    public function canRetire(string $id): bool
    {
        if ($this->blockedRetire === null) {
            $this->blockedRetire = [];
            foreach ($this->access->places as $place) {
                if ($place->storable && ! $this->retires($place->id)) {
                    $this->blockedRetire += array_fill_keys($this->access->path($place->id), true);
                }
            }
        }

        return ! isset($this->blockedRetire[$id]) && $this->retires($id) && $this->access->active($id);
    }

    private function manages(string $id): bool
    {
        return $this->access->placeVisible($id) && $this->access->mode('manage_places', $id) === 'direct';
    }

    private function retires(string $id): bool
    {
        return $this->access->placeVisible($id) && $this->access->mode('retire_place', $id) === 'direct';
    }

    /**
     * @param  array<array-key,mixed>  $raw
     * @return array<string,mixed>
     */
    public function page(array $raw): array
    {
        $filter = Wire::normalize((object) ($raw + ['limit' => '50']), [
            'q' => '?text', 'parentId' => '?uuid', 'includeRetired' => '?queryBool', 'limit' => 'pageLimit', 'cursor' => '?text',
        ]);
        $filter['includeRetired'] ??= false;
        $page = $this->places->browse($filter, contiguous: true);
        $options = [];
        foreach ($this->access->places as $id => $place) {
            if ($this->access->placeVisible($id)) {
                $options[$id] = $this->places->summary($id) + [
                    'kind' => $place->kind, 'active' => $this->places->visibleActive($id),
                    'manageable' => $this->manages($id), 'retirable' => $this->canRetire($id),
                    'editable' => $this->canEdit($id), 'stockHref' => Warehouse::stockHref($id),
                ];
            }
        }
        uasort($options, static fn ($a, $b) => strcmp($a['codePath'], $b['codePath']));
        foreach ($page['rows'] as &$row) {
            $row['moveTargets'] = $this->moveTargets($row['id'], $options);
        }
        unset($row);

        return [
            'data' => $page, 'placeOptions' => array_values($options), 'createTemple' => $this->canCreateRoot(),
            'goLiveRoomIds' => (new GoLiveQueries($this->store, $this->access))->linkIds(),
        ];
    }

    /**
     * @param  array<string,array<array-key,mixed>>  $options
     * @return list<string>
     */
    private function moveTargets(string $id, array $options): array
    {
        $source = $this->access->places[$id];
        if ($source->parent_id === null || ! $options[$id]['editable']) {
            return [];
        }
        $affected = (new PlaceMaintenance($this->store, $this->access))->affected($id, ['parentId' => null, 'code' => $source->code]);
        if (! array_all($affected, $this->manages(...))) {
            return [];
        }

        $from = $this->access->path($id);
        $fromTemple = end($from);
        $targets = [];
        foreach ($options as $candidate => $option) {
            if ($candidate === $source->parent_id || ! $option['editable']
                || ! PlaceMaintenance::allowsParent($source->kind, $option['kind'])) {
                continue;
            }
            $path = $this->access->path($candidate);
            $toTemple = end($path);
            $newRoom = $this->access->places[$candidate]->room_id;
            if (in_array($id, $path, true) || ($newRoom !== null && ! $this->manages($newRoom))
                || ($fromTemple !== $toTemple && ($this->access->mode('manage_places', $fromTemple ?: null) !== 'direct'
                    || $this->access->mode('manage_places', $toTemple ?: null) !== 'direct'))) {
                continue;
            }
            $targets[] = $candidate;
        }

        return $targets;
    }
}
