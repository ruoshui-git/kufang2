<?php

namespace App\Domain\Loans;

use App\Domain\Access\Access;
use App\Domain\Audit\EventRecords;
use App\Domain\Catalog\ItemSearch;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\People\People;
use App\Domain\Places\Places;
use App\Domain\Reports\ReportAccess;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use stdClass;

final class LoanBrowse
{
    private readonly EventRecords $records;

    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now)
    {
        $this->records = new EventRecords($store, $access, $now);
    }

    private function checkouts(): Builder
    {
        return $this->store->table('loan as l')
            ->join('event as e', 'e.id', '=', 'l.checkout_id')
            ->join('member as m', 'm.id', '=', 'l.member_id')
            ->leftJoin('event_attribution as activity', static fn ($join) => $join->on('activity.event_id', '=', 'e.id')->where('activity.role', 'activity'))
            ->where('e.effective_at', '<=', $this->now)
            ->select('l.*', 'e.effective_at', 'm.display_name', 'activity.activity_id', 'activity.label as activity_label');
    }

    private function outstanding(string $idColumn): Builder
    {
        return $this->store->table('loan_delta as d')->join('event as effect', 'effect.id', '=', 'd.event_id')
            ->whereColumn('d.loan_allocation_id', $idColumn)->where('effect.effective_at', '<=', $this->now)
            ->selectRaw('coalesce(sum(d.qty), 0)');
    }

    /** @return array{id:string,label:string}|null */
    private static function activity(stdClass $row): ?array
    {
        return $row->activity_id === null ? null : ['id' => $row->activity_id, 'label' => $row->activity_label];
    }

    /** @param array<string, mixed> $filter
     * @return array{rows: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function page(array $filter): array
    {
        $query = $this->checkouts();
        $places = $this->originFilter($filter['placeId']);
        if ($places !== null) {
            $query->whereExists($this->store->table('loan_allocation as a')->whereColumn('a.checkout_id', 'e.id')
                ->whereIn('a.source_place_id', $places));
        }
        if ($filter['memberId'] !== null) {
            $this->visibleMember($filter['memberId']);
            $query->where('l.member_id', $filter['memberId']);
        }
        if ($filter['activityId'] !== null) {
            $this->visibleActivity($filter['activityId']);
            $query->where('activity.activity_id', $filter['activityId']);
        }
        $remaining = $this->outstanding('la.id');
        $positive = $this->store->table('loan_allocation as la')->whereColumn('la.checkout_id', 'e.id')
            ->whereRaw('('.$remaining->toSql().') > 0', $remaining->getBindings());
        $query->selectRaw('exists ('.$positive->toSql().') as outstanding', $positive->getBindings());
        if ($filter['status'] !== 'all') {
            $query->whereExists($positive, 'and', $filter['status'] === 'settled');
        }

        return $this->paginate($query, 'loans:effective-desc', $filter, function (stdClass $row): ?array {
            $id = (string) $row->checkout_id;
            if (! $this->records->readable($id)) {
                return null;
            }

            return ['checkoutId' => $id, 'memberId' => $row->member_id, 'activity' => self::activity($row),
                'dueOn' => $row->due_on, 'status' => $row->outstanding ? 'outstanding' : 'settled'];
        });
    }

    /** @return list<string>|null */
    private function originFilter(?string $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $this->access->visiblePlace($id);

        return array_values(array_intersect($this->access->descendants($id), $this->access->readableStorablePlaces()));
    }

    private function visibleMember(string $id): void
    {
        $member = $this->store->table('member')->where('id', $id)->first();
        ApiError::require($member !== null, 'NOT_FOUND');
        if ($this->access->mode('manage_people') === 'direct' || ($member->active
            && array_any($this->access->readableStorablePlaces(), fn ($place) => $this->access->mode('lend', $place) === 'direct'))) {
            return;
        }
        foreach ($this->checkouts()->where('l.member_id', $id)->cursor() as $row) {
            if ($this->records->readable((string) $row->checkout_id)) {
                return;
            }
        }
        throw new ApiError('NOT_FOUND');
    }

    private function visibleActivity(string $id): void
    {
        $places = (new People($this->store, $this->access))->scope('activity', $id);
        if (array_any($places, $this->access->placeVisible(...))) {
            return;
        }
        foreach ($this->checkouts()->where('activity.activity_id', $id)->cursor() as $row) {
            if ($this->records->readable((string) $row->checkout_id)) {
                return;
            }
        }
        throw new ApiError('NOT_FOUND');
    }

    /** @param array<string, mixed> $filter
     * @return array{rows: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function eligible(array $filter, bool $operatorActivitySearch = false): array
    {
        $page = $this->allocationPage($filter, $operatorActivitySearch);
        $placeLabels = new Places($this->store, $this->access);
        $ids = $page['rows']->pluck('checkout_id')->unique()->map(strval(...))->values()->all();
        $scopes = $ids === [] ? [] : (new ReportAccess($this->store, $this->access, $this->now))->documentScopes($ids);

        return ['rows' => $page['rows']->map(function (stdClass $row) use ($placeLabels, $scopes): array {
            $checkout = (string) $row->checkout_id;

            return [
                'id' => $row->id, 'checkoutId' => isset($scopes[$checkout]) ? $checkout : null,
                'memberId' => $row->member_id, 'memberName' => $row->display_name, 'activity' => self::activity($row),
                'itemId' => $row->item_id, 'itemName' => $row->item_name, 'itemCode' => $row->item_code, 'baseUnit' => $row->base_unit,
                'origin' => $placeLabels->summary($row->source_place_id), 'lotId' => $row->lot_id, 'lotCode' => $row->lot_code,
                'unitId' => $row->tracked_unit_id, 'assetTag' => $row->asset_tag, 'remaining' => Wire::decimal($row->remaining_at_cutoff),
                'eligible' => $row->remaining_at_cutoff > 0 && $row->remaining > 0 && $this->canSettle($row->source_place_id),
            ];
        })->all(), 'nextCursor' => $page['nextCursor']];
    }

    /** @param array<string, mixed> $filter
     * @return array{rows: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function settlementCandidates(array $filter): array
    {
        $page = $this->allocationPage($filter, operatorActivitySearch: true);
        $places = new Places($this->store, $this->access);

        return ['rows' => $page['rows']->map(static fn (stdClass $row): array => [
            'id' => $row->id, 'memberName' => $row->display_name, 'itemName' => $row->item_name,
            'origin' => $places->summary($row->source_place_id), 'lotCode' => $row->lot_code, 'assetTag' => $row->asset_tag,
        ])->all(), 'nextCursor' => $page['nextCursor']];
    }

    /** @param array<string, mixed> $filter
     * @return array{rows: Collection<int, stdClass>, nextCursor: ?string}
     */
    private function allocationPage(array $filter, bool $operatorActivitySearch): array
    {
        $places = $this->originFilter($filter['placeId']) ?? $this->access->readableStorablePlaces();
        $remaining = $this->outstanding('la.id');
        $query = $this->store->loan()->join('member as m', 'm.id', '=', 'l.member_id')
            ->join('item as i', 'i.id', '=', 'a.item_id')
            ->join('item_code as code', fn ($join) => $join->on('code.item_id', '=', 'i.id')->where('code.canonical', true))
            ->leftJoin('lot as lot', 'lot.id', '=', 'a.lot_id')
            ->leftJoin('tracked_unit as unit', 'unit.id', '=', 'a.tracked_unit_id')
            ->leftJoin('event_attribution as activity', static fn ($join) => $join->on('activity.event_id', '=', 'e.id')->where('activity.role', 'activity'))
            ->whereIn('la.source_place_id', $places)->where('e.effective_at', '<=', $this->now)
            ->where(fn (Builder $where) => $where->whereNull('a.tracked_unit_id')->orWhere(
                fn (Builder $unit) => (new UnitVisibility($this->store, $this->access))->apply($unit, 'a.tracked_unit_id'),
            ))
            ->addSelect(['m.display_name', 'i.name as item_name', 'i.base_unit', 'code.code as item_code',
                'lot.code as lot_code', 'unit.asset_tag', 'activity.activity_id', 'activity.label as activity_label',
                'remaining_at_cutoff' => $remaining]);
        if ($filter['allocationId'] !== null) {
            $query->where('la.id', $filter['allocationId']);
            ApiError::require((clone $query)->exists(), 'NOT_FOUND');
        } else {
            $query->where('la.remaining', '>', 0)->whereRaw('('.$remaining->toSql().') > 0', $remaining->getBindings())
                ->whereIn('la.source_place_id', array_values(array_filter($places, $this->canSettle(...))));
        }
        if ($filter['q'] !== null) {
            $needle = $filter['q'];
            $query->where(function (Builder $where) use ($needle, $operatorActivitySearch): void {
                ItemSearch::apply($this->store, $where, $needle);
                $where->orWhereRaw('strpos(lower(m.display_name), ?) > 0', [$needle])
                    ->orWhere(function (Builder $activity) use ($needle, $operatorActivitySearch): void {
                        $activity->whereRaw('strpos(lower(activity.label), ?) > 0', [$needle]);
                        if ($operatorActivitySearch) {
                            $this->applyActivityVisibility($activity);
                        }
                    })
                    ->orWhereRaw('strpos(lower(lot.code), ?) > 0', [$needle])
                    ->orWhereRaw('strpos(lower(unit.asset_tag), ?) > 0', [$needle]);
            });
        }
        $position = PageCursor::position($this->access, 'loan-allocations:id-desc', $filter);
        if ($position !== null) {
            $query->where('la.id', '<', $position[0]);
        }
        $rows = $query->orderByDesc('la.id')
            ->limit($filter['limit'] + 1)->get();
        $cursor = null;
        if ($rows->count() > $filter['limit']) {
            $rows->pop();
            $last = $rows->last();
            $cursor = PageCursor::token($this->access, 'loan-allocations:id-desc', $filter,
                [$last->id]);
        }

        return ['rows' => $rows, 'nextCursor' => $cursor];
    }

    private function applyActivityVisibility(Builder $query): void
    {
        $scope = $this->store->table('activity_place as scope')->selectRaw('1')
            ->whereColumn('scope.activity_id', 'activity.activity_id');
        $readable = array_values(array_filter(array_keys($this->access->places), $this->access->placeVisible(...)));
        $query->where(function (Builder $visibility) use ($scope, $readable): void {
            $visibility->whereExists((clone $scope)->whereIn('scope.place_id', $readable));
            // ReportAccess::activity also allows managers to read an unscoped activity.
            // The event attribution references an existing activity by foreign key.
            if ($this->access->mode('manage_people') === 'direct') {
                $visibility->orWhereNotExists($scope);
            }
        });
    }

    private function canSettle(string $place): bool
    {
        $room = $this->access->places[$place]->room_id;

        return $this->access->mode('settle', $place) === 'direct' && $this->access->active($place)
            && $room !== null && $this->access->places[$room]->phase === 'live';
    }

    /** @return array<string, mixed> */
    public function context(string $id): array
    {
        ApiError::require($this->records->readable($id), 'NOT_FOUND');
        $row = $this->checkouts()->where('l.checkout_id', $id)->first();
        ApiError::require($row !== null, 'NOT_FOUND');
        $links = $this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
            ->join('event as e', 'e.id', '=', 'd.event_id')->where('la.checkout_id', $id)
            ->where('e.kind', 'settle')->where('e.effective_at', '<=', $this->now)
            ->distinct()->orderByDesc('e.effective_at')->orderByDesc('e.id')->get(['e.id', 'e.effective_at'])
            ->filter(fn ($event) => $this->records->readable((string) $event->id))
            ->map(static fn ($event) => ['eventId' => (string) $event->id, 'effectiveAt' => Wire::instant($event->effective_at)])
            ->values()->all();

        return ['memberName' => $row->display_name, 'activity' => self::activity($row),
            'effectiveAt' => Wire::instant($row->effective_at), 'settlements' => $links];
    }

    /** @param array<string, mixed> $filter
     * @param  callable(stdClass): ?array<string, mixed>  $visible
     * @return array{rows: list<array<string, mixed>>, nextCursor: ?string}
     */
    private function paginate(Builder $query, string $resource, array $filter, callable $visible): array
    {
        $position = PageCursor::position($this->access, $resource, $filter);
        if ($position !== null) {
            $query->whereRaw('(e.effective_at, e.id) < (?, ?)', $position);
        }
        $rows = [];
        $cursor = null;
        foreach ($query->orderByDesc('e.effective_at')->orderByDesc('e.id')->lazy(100) as $row) {
            $result = $visible($row);
            if ($result === null) {
                continue;
            }
            if (count($rows) === $filter['limit']) {
                return ['rows' => $rows, 'nextCursor' => $cursor];
            }
            $rows[] = $result;
            $cursor = PageCursor::token($this->access, $resource, $filter, [Wire::instant($row->effective_at), (string) $row->checkout_id]);
        }

        return ['rows' => $rows, 'nextCursor' => null];
    }
}
