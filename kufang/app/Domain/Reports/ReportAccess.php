<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Audit\EventRecords;
use App\Domain\Catalog\Identifiers;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Commissioning\GoLiveQueries;
use App\Domain\Counts\Counts;
use App\Domain\People\People;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;

final class ReportAccess
{
    private readonly EventRecords $events;

    private readonly People $people;

    /** @var array<array-key, list<string>|null> */
    private array $eventScopes = [];

    /** @var array<string, list<string>|null> */
    private array $activityScopes = [];

    /** @var array<string,bool> */
    private array $openingLinks = [];

    /** @var array<string, true>|null */
    private readonly ?array $documentPlaces;

    /** @param array<array-key,mixed>|null $export */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly string $now,
        private readonly ?array $export = null,
    ) {
        $this->events = new EventRecords($store, $access, $now);
        $this->people = new People($store, $access);
        $this->documentPlaces = isset($export['documentPlaces']) ? array_fill_keys($export['documentPlaces'], true) : null;
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    public function places(array $query): array
    {
        if ($this->export !== null) {
            $leaves = $this->export['places'] ?? $this->export;
            ApiError::require(array_all($leaves, $this->reportPlace(...)), 'FORBIDDEN');

            return array_values($leaves);
        }

        $readable = $this->access->readableStorablePlaces();
        if (isset($query['placeIds'])) {
            $selected = [];
            foreach ($query['placeIds'] as $root) {
                $selected += array_fill_keys($this->access->descendants($root), true);
            }

            return array_values(array_intersect($readable, array_keys($selected)));
        }

        return array_values(array_intersect($readable, $this->access->descendants($query['placeId'] ?? null)));
    }

    /** @return list<string> */
    public function eligiblePlaces(?string $root): array
    {
        return array_values(array_filter($this->access->descendants($root, false), $this->access->placeVisible(...)));
    }

    /** @param list<string> $scope
     * @param  array<string,mixed>  $query
     */
    public function activityInPlaces(array $scope, array $query): bool
    {
        $roots = $query['placeIds'] ?? (isset($query['placeId']) ? [$query['placeId']] : []);

        return $roots === [] || array_any($roots, fn ($root) => array_intersect($scope, $this->eligiblePlaces($root)) !== []);
    }

    /** @param list<string> $places
     * @return list<array{label:string,href:string}>
     */
    public function countLinks(string $id, string $owner, array $places, string $cutoff): array
    {
        $links = [];
        if ($owner === $this->access->actor) {
            try {
                (new Counts($this->store, $this->access, [], $this->now))->review($id);
                $links[] = ['label' => '查看盘点观察', 'href' => '/counts/'.$id];
            } catch (ApiError $error) {
                if ($error->error !== 'NOT_FOUND') {
                    throw $error;
                }
            }
        }
        $rooms = [];
        $topology = new Places($this->store, $this->access);
        foreach ($places as $place) {
            $room = $topology->visibleRoom($place);
            if ($room !== null) {
                $rooms[$room] = true;
            }
        }
        ksort($rooms, SORT_STRING);
        foreach (array_keys($rooms) as $room) {
            if ($this->openingLinks[$room] ??= $this->openingVisible($room, $cutoff)) {
                $links[] = ['label' => '查看期初状态', 'href' => '/admin/places/rooms/'.$room.'/go-live'];
            }
        }

        return $links;
    }

    private function openingVisible(string $room, string $cutoff): bool
    {
        $opening = $this->store->table('opening_revision as r')->join('event as e', 'e.id', '=', 'r.event_id')
            ->where('r.room_id', $room)->where('e.effective_at', '<=', $cutoff)
            ->orderByDesc('e.effective_at')->orderByDesc('e.id')->value('r.event_id');
        if ($opening === null || $this->event((string) $opening) === null) {
            return false;
        }
        try {
            (new GoLiveQueries($this->store, $this->access))->status($room);
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return false;
        }

        return true;
    }

    /** @param array<string,mixed> $query */
    public function authorize(string $view, array $query): void
    {
        if (isset($query['placeId'])) {
            $this->access->visiblePlace($query['placeId']);
        }
        foreach ($query['placeIds'] ?? [] as $root) {
            $this->access->visiblePlace($root);
        }
        if (isset($query['categoryIds'])) {
            ApiError::require($this->access->mode('catalog_read') === 'direct'
                && $this->store->table('category')->whereIn('id', $query['categoryIds'])->count() === count($query['categoryIds']), 'NOT_FOUND');
        }
        if (isset($query['baseUnits'])) {
            // Scoped report metrics expose base-unit codes independently of catalog labels.
            ApiError::require($this->store->table('unit')->whereIn('code', $query['baseUnits'])->count()
                === count($query['baseUnits']), 'NOT_FOUND');
        }
        if (isset($query['itemId'])) {
            $this->access->visibleItem($query['itemId']);
        }
        if (isset($query['lotId'])) {
            ApiError::require((new Identifiers($this->store, $this->access))->lotVisible($query['lotId']), 'NOT_FOUND');
        }
        if (isset($query['unitId'])) {
            $this->access->visibleUnit($query['unitId']);
        }
        if (isset($query['recordId'])) {
            $id = $query['recordId'];
            $kind = $this->store->table('event')->where('id', $id)->value('kind');
            ApiError::require($this->event($id) !== null && match ($view) {
                'loans' => $kind === 'checkout',
                'counts' => $kind === 'count',
                'movements' => in_array($kind, explode('|', ReportColumns::KINDS), true),
                default => false,
            }, 'NOT_FOUND');
        }
        if (isset($query['activityId'])) {
            ApiError::require($this->activity($query['activityId']) !== null, 'NOT_FOUND');
        }
        if (isset($query['memberId'])) {
            ApiError::require($this->memberVisible($query['memberId']), 'NOT_FOUND');
        }
        if (isset($query['typeId'])) {
            $known = $this->store->table('activity_type')->where('id', $query['typeId'])->exists();
            ApiError::require($known && ($this->access->mode('manage_people') === 'direct'
                || $this->activityTypeVisible($query['typeId'])), 'NOT_FOUND');
        }
    }

    private function memberVisible(string $id): bool
    {
        $member = $this->store->table('member')->where('id', $id)->first();
        if ($member === null) {
            return false;
        }
        if ($this->access->mode('manage_people') === 'direct' || ($member->active
            && array_any($this->access->readableStorablePlaces(), fn ($place) => $this->access->mode('lend', $place) === 'direct'))) {
            return true;
        }
        foreach ($this->store->table('loan')->where('member_id', $id)->select('checkout_id')->cursor() as $row) {
            if ($this->event((string) $row->checkout_id) !== null) {
                return true;
            }
        }

        return false;
    }

    private function activityTypeVisible(string $id): bool
    {
        $activities = $this->store->table('activity')->where('type_id', $id)->select('id');
        $this->selectActivityScope($activities, 'activity.id');
        foreach ($activities->cursor() as $row) {
            if ($this->activity($row->id, $row->activity_scope) !== null) {
                return true;
            }
        }

        return false;
    }

    public function selectActivityScope(Builder $query, string $activityColumn): void
    {
        $scope = $this->store->table('activity_place as scope')->whereColumn('scope.activity_id', $activityColumn)
            ->select('scope.place_id');
        $query->selectRaw('array_to_json(ARRAY('.$scope->toSql().')) AS activity_scope', $scope->getBindings());
    }

    /** @return list<string>|null */
    public function activity(string $id, ?string $scopeJson = null): ?array
    {
        if (array_key_exists($id, $this->activityScopes)) {
            return $this->activityScopes[$id];
        }
        // Scope supplied by a report row already references an existing activity.
        $scope = $scopeJson === null ? $this->people->scope('activity', $id) : json_decode($scopeJson, true, flags: JSON_THROW_ON_ERROR);
        if ($scope === []) {
            $visible = $this->access->mode('manage_people') === 'direct'
                && ($scopeJson !== null || $this->store->table('activity')->where('id', $id)->exists())
                && ($this->export === null || ($this->access->mode('report') === 'direct' && ($this->export['globalReport'] ?? true)));
        } else {
            $visible = array_any($scope, $this->access->placeVisible(...))
                && ($this->export === null || array_all($scope, $this->reportPlace(...)));
        }

        $resolved = $visible ? $scope : null;
        if ($scopeJson === null) {
            $this->activityScopes[$id] = $resolved;
        }

        return $resolved;
    }

    /** @return list<string>|null */
    public function event(string $id): ?array
    {
        if (array_key_exists($id, $this->eventScopes)) {
            return $this->eventScopes[$id];
        }
        if (! $this->events->readable($id)) {
            return $this->eventScopes[$id] = null;
        }
        $scope = $this->access->eventScope($id);
        // A settlement may retain an origin independently of the event-place projection.
        $origins = $this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
            ->where('d.event_id', $id)->distinct()->pluck('la.source_place_id')->all();
        $places = array_values(array_unique([...$scope, ...$origins]));
        sort($places, SORT_STRING);
        if ($this->export !== null && ! array_all($places, $this->reportPlace(...))) {
            return $this->eventScopes[$id] = null;
        }

        return $this->eventScopes[$id] = $places;
    }

    /** @param list<string> $ids IDs from the current event snapshot.
     * @return array<array-key,list<string>>
     */
    public function documentScopes(array $ids): array
    {
        $scopes = [];
        if ($this->export !== null) {
            foreach ($ids as $id) {
                if (($scope = $this->event($id)) !== null) {
                    $scopes[$id] = $scope;
                }
            }

            return $scopes;
        }

        // Retained count observations and opening evidence use their native
        // whole-event walk, including the pre-D-032 room fallback.
        $retained = $this->store->table('count_session')->whereIn('event_id', $ids)->select('event_id')
            ->union($this->store->table('opening_revision')->whereIn('event_id', $ids)->select('event_id'));
        $special = array_fill_keys($retained->pluck('event_id')->all(), true);
        $places = $this->store->table('event_place')->whereIn('event_id', $ids)->select('event_id', 'place_id')
            ->union($this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
                ->whereIn('d.event_id', $ids)->select('d.event_id', 'la.source_place_id'));
        $byEvent = $places->get()->groupBy('event_id');

        // Allocation foreign keys already prove item and lot existence. Test
        // current tagged custody using the same authorizer as visibleUnit().
        $visibleUnits = $this->store->table('tracked_unit as unit')->select('unit.id');
        (new UnitVisibility($this->store, $this->access))->apply($visibleUnits, 'unit.id');
        $hiddenTrace = $this->store->table('allocation')->whereIn('event_id', $ids)->whereNotNull('tracked_unit_id')
            ->whereNotIn('tracked_unit_id', $visibleUnits)->distinct()->pluck('event_id')->all();
        $hidden = array_fill_keys($hiddenTrace, true);
        foreach ($ids as $id) {
            if (isset($special[$id])) {
                $scope = $this->event($id);
            } else {
                $scope = ($byEvent[$id] ?? collect())->pluck('place_id')->sort(SORT_STRING)->values()->all();
                if (isset($hidden[$id]) || ! array_all($scope, $this->access->placeVisible(...))) {
                    continue;
                }
            }
            if ($scope !== null) {
                $scopes[$id] = $scope;
            }
        }

        return $scopes;
    }

    /** @param list<int|string> $events
     * @param  list<string>  $additionalUnits
     */
    public static function guardEventCustody(Store $store, array $events, array $additionalUnits = []): void
    {
        $units = array_fill_keys($additionalUnits, true);
        foreach (array_chunk($events, 1_000) as $ids) {
            // These are the immutable unit references checked by WriteScope::wholeEvent.
            $allocations = $store->table('allocation')->whereIn('event_id', $ids)
                ->whereNotNull('tracked_unit_id')->select('tracked_unit_id as unit');
            $observations = $store->table('count_session as c')->join('count_row as r', 'r.count_id', '=', 'c.id')
                ->whereIn('c.event_id', $ids)->whereNotNull('r.tracked_unit_id')->select('r.tracked_unit_id as unit');
            $openings = $store->table('opening_revision')->whereIn('event_id', $ids)
                ->crossJoin($store->db->raw('LATERAL jsonb_array_elements(before_rows || target_rows) AS holding(entry)'))
                ->whereRaw("holding.entry->'key'->>'unitId' IS NOT NULL")
                ->selectRaw("(holding.entry->'key'->>'unitId')::uuid AS unit");
            foreach ($allocations->union($observations)->union($openings)->pluck('unit') as $unit) {
                $units[$unit] = true;
            }
        }
        ksort($units, SORT_STRING);
        foreach (array_keys($units) as $unit) {
            $store->guard('tracked_unit', $unit, shared: true);
        }
    }

    private function reportPlace(string $id): bool
    {
        return $this->access->placeVisible($id) && $this->access->mode('report', $id) === 'direct'
            && ($this->documentPlaces === null || isset($this->documentPlaces[$id]));
    }
}
