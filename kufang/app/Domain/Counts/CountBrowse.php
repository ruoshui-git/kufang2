<?php

namespace App\Domain\Counts;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use App\Domain\Stock\Posting;
use Brick\Math\BigDecimal;

final class CountBrowse
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /** @return list<string> */
    public function operationPlaces(string $operation): array
    {
        $ids = array_filter($this->access->readableStorablePlaces(), function (string $id) use ($operation): bool {
            $room = $this->access->places[$id]->room_id;

            return $this->access->mode($operation, $id) === 'direct' && $this->access->active($id)
                && $room !== null && $this->access->places[$room]->phase === 'live';
        });

        return array_values($ids);
    }

    /** @param list<string> $places Already resolved visible place references. */
    public function requireCountPlaces(array $places): void
    {
        $this->access->action('count', $places);
        foreach ($places as $place) {
            $row = $this->access->places[$place];
            ApiError::require($row->storable && $this->access->active($place), 'PLACE_INELIGIBLE');
            ApiError::require($row->room_id !== null && $this->access->places[$row->room_id]->phase === 'live', 'ROOM_PHASE');
        }
    }

    /** @param array<string, mixed> $filter
     * @return array<array-key, mixed>
     */
    public function checkout(array $filter): array
    {
        if ($filter['placeId'] !== null) {
            $this->access->visiblePlace($filter['placeId']);
        }
        $places = array_values(array_intersect($this->operationPlaces('lend'), $this->access->descendants($filter['placeId'])));
        $filter['condition'] = 'fit';
        $inventory = new InventoryRead($this->store, $this->access, $this->now);
        $stockFilter = $this->visibleFilters($inventory, $filter);

        return $this->stock($inventory, $stockFilter + ['editor' => 'checkout-stock'], $places, $filter);
    }

    /** @param array<string, mixed> $filter
     * @return array<array-key, mixed>
     */
    public function holdings(array $filter): array
    {
        $places = $filter['placeIds'];
        ApiError::require($places !== [], 'INVALID_FIELD', '/placeIds');
        foreach ($places as $place) {
            $this->access->visiblePlace($place);
        }
        $inventory = new InventoryRead($this->store, $this->access, $this->now);
        $stockFilter = $this->visibleFilters($inventory, $filter);
        $this->requireCountPlaces($places);
        // The editor can browse the scope before the native preview pins the observation.
        [$effective] = (new Posting($this->store, $this->access, [], $this->now))->time($filter['observedAt'], $places);
        $rows = $filter['placeId'] === null ? $places : array_values(array_intersect($places, [$filter['placeId']]));

        $resource = 'count-stock';
        $position = PageCursor::position($this->access, $resource, $filter);
        // Keep the applied cutoff fixed across pages, including implicit now and a future instant clamped by the native clock.
        $cutoff = $position === null ? $effective : (string) $position[0];
        ApiError::require($cutoff <= $this->now, 'INVALID_FIELD', '/cursor');
        $stockFilter['asOf'] = $cutoff;
        $stockFilter += ['editor' => $resource, 'placeIds' => $places, 'observedAt' => $filter['observedAt']];
        $page = $this->stock($inventory, $stockFilter, $rows, array_replace($filter, ['cursor' => $position[1] ?? null]));

        return ['rows' => $page['rows'], 'observedAt' => $cutoff, 'nextCursor' => $page['nextCursor'] === null ? null
            : PageCursor::token($this->access, $resource, $filter, [$cutoff, $page['nextCursor']])];
    }

    /** @param array<string, mixed> $filter
     * @return array<string, mixed>
     */
    private function visibleFilters(InventoryRead $inventory, array $filter): array
    {
        $stockFilter = array_intersect_key($filter, Wire::FILTER) + array_fill_keys(array_keys(Wire::FILTER), null);
        $inventory->filterScope($stockFilter);

        return $stockFilter;
    }

    /** @param array<string, mixed> $stockFilter
     * @param  list<string>  $places
     * @param  array<string, mixed>  $filter
     * @return array<array-key, mixed>
     */
    private function stock(InventoryRead $inventory, array $stockFilter, array $places, array $filter): array
    {
        $page = $inventory->browsePlaces($stockFilter, $places, $filter['limit'], $filter['cursor'], interactive: true);
        $rows = $page['rows'];
        $lotIds = array_filter(array_column($rows, 'lotId'), static fn ($id) => $id !== null);
        $unitIds = array_filter(array_column($rows, 'unitId'), static fn ($id) => $id !== null);
        $lots = $this->store->table('lot')->whereIn('id', $lotIds)->pluck('code', 'id');
        $units = $this->store->table('tracked_unit')->whereIn('id', $unitIds)->pluck('asset_tag', 'id');

        return ['rows' => array_map(static fn ($row) => $row + [
            'lotCode' => $lots[$row['lotId'] ?? ''] ?? null, 'assetTag' => $units[$row['unitId'] ?? ''] ?? null,
        ], $rows), 'nextCursor' => $page['nextCursor']];
    }

    /** @return array<string, mixed> */
    public function context(string $id): array
    {
        $count = $this->store->table('count_session')->where('id', $id)->first();
        ApiError::require($count !== null && $count->actor_id === $this->access->actor, 'NOT_FOUND');
        $places = $this->store->table('count_scope')->where('count_id', $id)->orderBy('place_id')->pluck('place_id')->all();
        $binding = $this->store->table('draft_count_review as review')->join('draft as d', 'd.id', '=', 'review.draft_id')
            ->where('review.count_id', $id)->where('d.owner_id', $this->access->actor)
            ->first(['d.id', 'd.version', 'd.removed', 'review.draft_version']);
        $approval = $binding === null ? null : $this->store->table('draft_approval_review')
            ->where('draft_id', $binding->id)->where('draft_version', $binding->draft_version)->value('approval_id');
        $rows = $this->store->table('count_row as r')->join('item as i', 'i.id', '=', 'r.item_id')
            ->where('r.count_id', $id)->orderBy('r.row_no')->get(['r.baseline', 'r.observed', 'r.tracked_unit_id', 'i.base_unit']);
        $differences = $serialChanges = $totals = [];
        $unchanged = 0;
        $blank = 0;
        foreach ($rows as $row) {
            $delta = $row->observed === null ? null : BigDecimal::of($row->observed)->minus($row->baseline);
            $differences[] = $delta === null ? null : Wire::decimal($delta);
            $serialChanges[] = $delta === null || $row->tracked_unit_id === null || $delta->isZero()
                ? null : ($delta->isPositive() ? 'found' : 'missing');
            if ($delta === null) {
                $blank++;

                continue;
            }
            $unit = $row->base_unit;
            $totals[$unit] ??= ['increases' => BigDecimal::zero(), 'decreases' => BigDecimal::zero()];
            if ($delta->isZero()) {
                $unchanged++;
            } else {
                $direction = $delta->isPositive() ? 'increases' : 'decreases';
                $totals[$unit][$direction] = $totals[$unit][$direction]->plus($delta->abs());
            }
        }
        ksort($totals, SORT_STRING);
        $summaries = [];
        foreach ($totals as $unit => ['increases' => $up, 'decreases' => $down]) {
            $summaries[] = ['baseUnit' => $unit, 'increases' => Wire::decimal($up), 'decreases' => Wire::decimal($down),
                'net' => Wire::decimal($up->minus($down)), 'touched' => Wire::decimal($up->plus($down))];
        }
        $labels = new Places($this->store, $this->access);

        return [
            'places' => array_map($labels->summary(...), $places),
            'binding' => $binding === null || $binding->removed ? null : [
                'id' => $binding->id, 'version' => $binding->draft_version, 'current' => $binding->version === $binding->draft_version,
            ],
            'approvalId' => $approval, 'explicitBackdate' => $count->explicit_backdate,
            'eventId' => $count->event_id === null ? null : (string) $count->event_id,
            'differences' => $differences, 'serialChanges' => $serialChanges, 'summaries' => $summaries,
            'unchanged' => $unchanged, 'blank' => $blank,
        ];
    }
}
