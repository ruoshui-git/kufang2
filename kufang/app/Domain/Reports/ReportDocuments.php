<?php

namespace App\Domain\Reports;

use App\Domain\Catalog\ItemSearch;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use stdClass;

final class ReportDocuments
{
    /** @var array<string,true> */
    private readonly array $placeSet;

    /** @param array<string,mixed> $query
     * @param  list<string>  $places
     */
    public function __construct(
        private readonly Store $store,
        private readonly ReportAccess $visibility,
        private readonly string $view,
        private readonly array $query,
        private readonly string $cutoff,
        array $places,
        private readonly bool $historical,
        private readonly ?ReportExportBudget $budget = null,
        private readonly bool $sourcesOnly = false,
    ) {
        $this->placeSet = array_fill_keys($places, true);
    }

    /** @return iterable<array<string,mixed>> */
    public function rows(): iterable
    {
        if ($this->view === 'activities') {
            yield from $this->activities();

            return;
        }
        if ($this->placeSet === []) {
            return;
        }
        if ($this->budget === null && ($this->query['profile'] ?? null) === 'operator'
            && in_array($this->view, ['movements', 'loans'], true)) {
            foreach ($this->events()->lazyById(100, 'e.id', 'id')->chunk(16) as $batch) {
                yield from $this->operatorDocuments($batch->values()->all());
            }

            return;
        }
        foreach ($this->budget === null ? $this->events()->lazyById(100, 'e.id', 'id')
            : $this->read($this->events()->orderBy('e.id')) as $event) {
            $id = (string) $event->id;
            $scope = $this->visibility->event($id);
            if ($scope === null) {
                continue;
            }
            yield from match ($this->view) {
                'movements' => $this->movements($event, $scope),
                'loans' => $this->loans($event, $scope),
                'counts' => $this->counts($event, $scope),
                default => throw new \LogicException('Unknown document report view'),
            };
        }
    }

    /** @param list<stdClass> $events
     * @return iterable<array<string,mixed>>
     */
    private function operatorDocuments(array $events): iterable
    {
        $scopes = $this->visibility->documentScopes(array_map(static fn (stdClass $event): string => (string) $event->id, $events));
        if ($scopes === []) {
            return;
        }
        $ids = array_map(strval(...), array_keys($scopes));
        if ($this->view === 'movements') {
            $allocations = $this->movementAllocations($ids)->get()->groupBy('event_id');
            $physical = $this->index($this->movementLegs($ids), self::coordinate(...));
            $loan = $this->index($this->movementLoanEffects($ids), self::coordinate(...));
            foreach ($events as $event) {
                if (isset($scopes[$event->id])) {
                    yield from $this->movements($event, $scopes[$event->id], $allocations[$event->id] ?? [], $physical, $loan);
                }
            }

            return;
        }
        $balances = $this->loanBalances($ids);
        $outstanding = array_fill_keys((clone $balances)->where('balance.outstanding', '>', 0)->distinct()->pluck('k.event_id')->all(), true);
        $allocations = $this->loanAllocations($balances)->get()->groupBy('event_id');
        foreach ($events as $event) {
            if (isset($scopes[$event->id])) {
                yield from $this->loans($event, $scopes[$event->id], isset($outstanding[$event->id]), $allocations[$event->id] ?? []);
            }
        }
    }

    private function period(Builder $query): Builder
    {
        $query->where('e.effective_at', '<=', $this->cutoff);
        if (isset($this->query['from'])) {
            $query->where('e.effective_at', '>=', ReportQuery::start($this->query['from']));
        }
        if (isset($this->query['through'])) {
            $query->where('e.effective_at', '<=', ReportQuery::end($this->query['through']));
        }

        return $query;
    }

    private function attribution(Builder $query): Builder
    {
        $query->leftJoin('event_attribution as a', static fn ($join) => $join
            ->on('a.event_id', '=', 'e.id')->where('a.role', 'activity'))->addSelect('a.activity_id');
        if ($this->view === 'movements') {
            $this->text($query, 'a.label', 'activity_label');
        }

        return $query;
    }

    private function events(): Builder
    {
        $events = $this->period($this->store->table('event as e')->select('e.id', 'e.kind', 'e.effective_at', 'e.business_date'));
        if ($this->budget === null || (! $this->sourcesOnly
            && (in_array('note', $this->query['columns'], true) || $this->query['sort'] === 'note'))) {
            $this->text($events, 'e.note', 'note');
        }
        if (isset($this->query['recordId'])) {
            $events->where('e.id', $this->query['recordId']);
        }
        if ($this->view === 'counts') {
            return $events->where('e.kind', 'count')->join('count_session as c', 'c.event_id', '=', 'e.id')
                ->addSelect('c.id as count_id');
        }
        $events = $this->attribution($events);
        if (isset($this->query['activityId'])) {
            $events->where('a.activity_id', $this->query['activityId']);
        }
        if ($this->view === 'loans') {
            $events->join('loan as l', 'l.checkout_id', '=', 'e.id')->join('member as m', 'm.id', '=', 'l.member_id')
                ->addSelect('l.member_id', 'l.due_on');
            $this->text($events, 'm.display_name', 'display_name');
            if (isset($this->query['memberId'])) {
                $events->where('l.member_id', $this->query['memberId']);
            }
        } else {
            $kind = $this->query['kind'] ?? (isset($this->query['purpose']) ? 'issue' : null);
            $events->whereIn('e.kind', $kind === null ? explode('|', ReportColumns::KINDS) : [$kind]);
        }

        return $events;
    }

    /** @param list<string> $ids */
    private function movementAllocations(array $ids): Builder
    {
        $allocations = $this->items($this->store->table('allocation as k')->whereIn('k.event_id', $ids)
            ->join('event_line as l', static fn ($j) => $j->on('l.event_id', 'k.event_id')->on('l.line_no', 'k.line_no'))
            ->select('k.*'));
        if (isset($this->query['purpose'])) {
            $allocations->where('l.purpose', $this->query['purpose']);
        }
        if (($this->query['profile'] ?? null) === 'operator') {
            // The whole event is readable. Include all physical endpoints and retained loan origins
            // at this allocation coordinate, even when the quantity query selects only one side.
            $allocations->selectRaw('(SELECT CASE WHEN count(DISTINCT place_id) = 1 THEN min(place_id::text) END
                FROM (
                    SELECT h.place_id FROM kufang.stock_delta d JOIN kufang.holding h ON h.id = d.holding_id
                    WHERE (d.event_id, d.line_no, d.allocation_no) = (k.event_id, k.line_no, k.allocation_no)
                    UNION ALL
                    SELECT la.source_place_id FROM kufang.loan_delta d JOIN kufang.loan_allocation la ON la.id = d.loan_allocation_id
                    WHERE (d.event_id, d.line_no, d.allocation_no) = (k.event_id, k.line_no, k.allocation_no)
                ) AS endpoints) AS cover_place');
        }

        return $allocations;
    }

    /** @param list<string> $ids */
    private function movementLegs(array $ids): Builder
    {
        return $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->whereIn('d.event_id', $ids)->whereIn('h.place_id', array_keys($this->placeSet))
            ->groupBy('d.event_id', 'd.line_no', 'd.allocation_no')->select('d.event_id', 'd.line_no', 'd.allocation_no')
            ->selectRaw("coalesce(sum(d.qty) FILTER (WHERE d.qty > 0),0) AS positive,
                coalesce(-sum(d.qty) FILTER (WHERE d.qty < 0),0) AS negative,
                coalesce(sum(d.qty) FILTER (WHERE h.condition = 'fit'),0) AS net");
    }

    /** @param list<string> $ids */
    private function movementLoanEffects(array $ids): Builder
    {
        return $this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
            ->whereIn('d.event_id', $ids)->whereIn('la.source_place_id', array_keys($this->placeSet))
            ->select('d.event_id', 'd.line_no', 'd.allocation_no', 'd.qty');
    }

    private static function coordinate(stdClass $row): string
    {
        return $row->event_id.':'.$row->line_no.':'.$row->allocation_no;
    }

    /** @param list<string> $scope
     * @param  iterable<stdClass>|null  $allocations
     * @param  array<string,stdClass>|null  $physical
     * @param  array<string,stdClass>|null  $loan
     * @return iterable<array<string,mixed>>
     */
    private function movements(stdClass $event, array $scope, ?iterable $allocations = null, ?array $physical = null, ?array $loan = null): iterable
    {
        $ids = [(string) $event->id];
        $physical ??= $this->index($this->movementLegs($ids), self::coordinate(...));
        $loan ??= $this->index($this->movementLoanEffects($ids), self::coordinate(...));
        $base = $this->record($event, $scope);
        $activityScope = $event->activity_id === null ? null : $this->visibility->activity($event->activity_id);
        if ($activityScope === null && ($this->query['groupBy'] !== [] && in_array('activity', $this->query['groupBy'], true))
            && $event->activity_id !== null) {
            return;
        }
        $base['cells'] += ['kind' => ReportColumns::VALUES[$event->kind], 'activity' => $activityScope === null ? null : $event->activity_label];
        $base['groupKeys'] = ['kind' => $event->kind, 'activity' => $activityScope === null ? null : $event->activity_id];
        if ($activityScope !== null) {
            $base['_oversizedText'] = $base['_oversizedText'] || ($event->_over_activity_label ?? false);
            $base['activityIds'] = [$event->activity_id => true];
            $base['placeIds'] += array_fill_keys($activityScope, true);
        }
        $matched = false;
        foreach ($allocations ?? $this->read($this->movementAllocations($ids)) as $allocation) {
            $key = self::coordinate($allocation);
            $legs = $physical[$key] ?? null;
            $loanQty = $loan[$key]->qty ?? null;
            if ($legs === null && $loanQty === null) {
                continue;
            }
            $matched = true;
            $metrics = [
                'touched' => BigDecimal::max($legs->positive ?? 0, $legs->negative ?? 0, BigDecimal::of($loanQty ?? 0)->abs()),
                'netAvailable' => BigDecimal::of($legs->net ?? 0),
            ];
            $detail = $this->line($base, $allocation, $metrics);
            if (($this->query['profile'] ?? null) === 'operator') {
                $detail['_coverPlace'] = $allocation->cover_place;
            }
            if ($this->query['layout'] === 'lines') {
                yield $detail;
            } else {
                $this->budget?->charge(192 + strlen((string) $allocation->base_unit));
                self::rollup($base, $detail);
            }
        }
        if ($matched && $this->query['layout'] === 'records') {
            yield $base;
        }
        if (! $matched && $event->kind === 'provenance' && array_intersect_key(array_fill_keys($scope, true), $this->placeSet) !== []
            && ! isset($this->query['itemId']) && ! isset($this->query['lotId']) && ! isset($this->query['unitId']) && ! isset($this->query['q'])) {
            yield $base;
        }
    }

    /** @param list<string> $ids */
    private function loanBalances(array $ids): Builder
    {
        $delta = $this->store->table('loan_delta as d')->join('event as e', 'e.id', '=', 'd.event_id')
            ->whereColumn('d.loan_allocation_id', 'la.id')->where('e.effective_at', '<=', $this->cutoff)
            ->selectRaw("coalesce(sum(d.qty),0) AS outstanding,
                coalesce(sum(d.qty) FILTER (WHERE e.id = la.checkout_id OR (e.kind = 'reverse' AND e.original_id = la.checkout_id)),0) AS lent");

        return $this->store->table('allocation as k')->join('loan_allocation as la', static fn ($join) => $join
            ->on('la.checkout_id', 'k.event_id')->on('la.line_no', 'k.line_no')->on('la.allocation_no', 'k.allocation_no'))
            ->joinLateral($delta, 'balance')->whereIn('k.event_id', $ids);
    }

    private function loanAllocations(Builder $balances): Builder
    {
        return $this->items($balances->whereIn('la.source_place_id', array_keys($this->placeSet))
            ->where('balance.lent', '>', 0)->select('k.*', 'balance.lent', 'balance.outstanding', 'la.source_place_id'));
    }

    /** @param list<string> $scope
     * @param  iterable<stdClass>|null  $allocations
     * @return iterable<array<string,mixed>>
     */
    private function loans(stdClass $event, array $scope, ?bool $outstanding = null, ?iterable $allocations = null): iterable
    {
        if ($outstanding === null || $allocations === null) {
            $balances = $this->loanBalances([(string) $event->id]);
            $outstanding ??= (clone $balances)->where('balance.outstanding', '>', 0)->exists();
            $allocations ??= $this->read($this->loanAllocations($balances));
        }
        $state = $outstanding ? 'outstanding' : 'settled';
        $due = match (true) {
            $event->due_on === null => 'undated',
            $state === 'outstanding' && $event->due_on < Wire::siteDate($this->cutoff) => 'overdue',
            default => 'dated',
        };
        $requiredState = $this->query['state'];
        $requiredDue = $this->query['due'];
        if (($requiredState !== 'all' && $requiredState !== $state)
            || ($requiredDue !== 'all' && ($requiredDue === 'dated' ? $event->due_on === null : $requiredDue !== $due))) {
            return;
        }
        $base = $this->record($event, $scope);
        $base['cells'] += ['member' => $event->display_name, 'dueOn' => $event->due_on,
            'state' => ReportColumns::VALUES[$state], 'dueState' => ReportColumns::VALUES[$due]];
        $base['groupKeys'] = ['state' => $state, 'dueState' => $due];
        if ($event->activity_id !== null && ($activityScope = $this->visibility->activity($event->activity_id)) !== null) {
            $base['activityIds'] = [$event->activity_id => true];
            $base['placeIds'] += array_fill_keys($activityScope, true);
        }
        foreach ($allocations as $allocation) {
            $detail = $this->line($base, $allocation, [
                'lent' => BigDecimal::of($allocation->lent), 'outstanding' => BigDecimal::of($allocation->outstanding),
            ]);
            if (($this->query['profile'] ?? null) === 'operator') {
                $detail['_coverPlace'] = $allocation->source_place_id;
            }
            if ($this->query['layout'] === 'lines') {
                yield $detail;
            } else {
                $this->budget?->charge(192 + strlen((string) $allocation->base_unit));
                self::rollup($base, $detail);
            }
        }
        if ($this->query['layout'] === 'records' && $base['byUnit'] !== []) {
            yield $base;
        }
    }

    /** @param list<string> $scope
     * @return iterable<array<string,mixed>>
     */
    private function counts(stdClass $event, array $scope): iterable
    {
        $base = $this->record($event, $scope);
        $query = $this->items($this->store->table('count_row as k')->where('k.count_id', $event->count_id)
            ->whereNotNull('k.observed')->whereIn('k.place_id', array_keys($this->placeSet))->select('k.*'), false);
        foreach ($this->read($query) as $row) {
            $this->budget?->charge(192 + strlen((string) $row->base_unit));
            $base['_oversizedText'] = $base['_oversizedText'] || ($row->_over_base_unit ?? false);
            $unit = $row->base_unit;
            $balance = $base['byUnit'][$unit]['difference'] ?? BigDecimal::zero();
            $base['byUnit'][$unit]['difference'] = $balance->plus(BigDecimal::of($row->observed)->minus($row->baseline));
            $base['lineIds'][$event->id.':'.$row->place_id.':'.$row->row_no] = true;
            $base['itemIds'][$row->item_id] = true;
        }
        $count = count($base['lineIds']);
        if ($count > 0 || (! isset($this->query['itemId']) && ! isset($this->query['lotId']) && ! isset($this->query['unitId'])
            && ! isset($this->query['q']) && array_intersect_key($base['placeIds'], $this->placeSet) !== [])) {
            $base['cells']['lineCount'] = (string) $count;

            yield $base;
        }
    }

    /** @return iterable<array<string,mixed>> */
    private function activities(): iterable
    {
        $activities = $this->store->table('activity as a')->join('activity_type as t', 't.id', '=', 'a.type_id')
            ->select('a.id', 'a.type_id', 'a.archived', 'a.starts_on', 'a.ends_on');
        $this->text($activities, 'a.label', 'label');
        $this->text($activities, 't.label', 'type_label');
        if (! $this->query['includeArchived']) {
            $activities->where('a.archived', false);
        }
        if (isset($this->query['q'])) {
            $activities->whereRaw('strpos(lower(a.label), lower(?)) > 0', [$this->query['q']]);
        }
        if (isset($this->query['typeId'])) {
            $activities->where('a.type_id', $this->query['typeId']);
        }
        if (isset($this->query['from'])) {
            $activities->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $this->query['from']));
        }
        if (isset($this->query['through'])) {
            $activities->where(fn ($q) => $q->whereNull('a.starts_on')->orWhere('a.starts_on', '<=', $this->query['through']));
        }
        $selected = $this->visibility->eligiblePlaces($this->query['placeId']);
        foreach ($this->budget === null ? $activities->lazyById(100, 'a.id', 'id')
            : $this->read($activities->orderBy('a.id')) as $activity) {
            $places = $this->visibility->activity($activity->id);
            if ($places === null || (isset($this->query['placeId']) && array_intersect($places, $selected) === [])) {
                continue;
            }
            $scope = array_fill_keys($places, true);
            $linked = $this->attribution($this->store->table('event as e')->select('e.id', 'e.kind'))
                ->where('a.activity_id', $activity->id)
                ->whereIn('e.kind', explode('|', ReportColumns::KINDS));
            $events = $movements = $loans = [];
            foreach ($this->read($this->period($linked)->select('e.id', 'e.kind')) as $event) {
                $id = (string) $event->id;
                $endpoints = $this->visibility->event($id);
                if ($endpoints === null || (isset($this->query['placeId']) && array_intersect_key($this->placeSet, array_fill_keys($endpoints, true)) === [])) {
                    continue;
                }
                $this->budget?->charge(192);
                $scope += array_fill_keys($endpoints, true);
                $events[$id] = true;
                $movements[$id] = true;
                if ($event->kind === 'checkout') {
                    $loans[$id] = true;
                }
            }
            yield [
                'id' => $activity->id, 'orderId' => [$activity->id], 'byUnit' => [],
                '_oversizedText' => $this->budget !== null && ReportExportBudget::oversized($activity),
                'itemIds' => [], 'placeIds' => $scope, 'activityIds' => [$activity->id => true], 'eventIds' => $events,
                'movementIds' => $movements, 'loanIds' => $loans,
                'groupKeys' => ['type' => $activity->type_id],
                'cells' => ['activity' => $activity->label, 'type' => $activity->type_label,
                    'archived' => $activity->archived, 'from' => $activity->starts_on, 'through' => $activity->ends_on,
                    'movementCount' => (string) count($movements), 'loanCount' => (string) count($loans)],
            ];
        }
    }

    private function items(Builder $query, bool $trace = true): Builder
    {
        $query->join('item as i', 'i.id', '=', 'k.item_id');
        $this->text($query, 'i.name', 'item_name');
        $this->text($query, 'i.base_unit', 'base_unit');
        if ($trace) {
            $query->join('item_code as ic', static fn ($join) => $join->on('ic.item_id', 'i.id')->where('ic.canonical', true))
                ->leftJoin('lot as lot', 'lot.id', '=', 'k.lot_id')->leftJoin('tracked_unit as serial', 'serial.id', '=', 'k.tracked_unit_id');
            $this->text($query, 'ic.code', 'item_code');
            $this->text($query, 'lot.code', 'lot_code');
            $this->text($query, 'serial.asset_tag', 'asset_tag');
        }
        foreach (['itemId' => 'item_id', 'lotId' => 'lot_id', 'unitId' => 'tracked_unit_id'] as $field => $column) {
            if (isset($this->query[$field])) {
                $query->where('k.'.$column, $this->query[$field]);
            }
        }
        if (isset($this->query['q'])) {
            if (($this->query['profile'] ?? null) === 'operator') {
                ItemSearch::operator($this->store, $query, $this->query['q']);
            } else {
                ItemSearch::apply($this->store, $query, $this->query['q']);
            }
        }

        return $query;
    }

    /** @return iterable<stdClass> */
    private function read(Builder $query): iterable
    {
        return $this->budget === null ? $query->cursor() : ReportExportBudget::fetch($query);
    }

    private function text(Builder $query, string $column, string $alias): void
    {
        if ($this->budget === null) {
            $query->addSelect($column.' as '.$alias);
        } else {
            ReportExportBudget::selectText($query, $column, $alias);
        }
    }

    /** @return array<string,stdClass> */
    private function index(Builder $query, callable $coordinate): array
    {
        $result = [];
        foreach ($this->read($query) as $row) {
            $this->budget?->charge(192);
            $result[$coordinate($row)] = $row;
        }

        return $result;
    }

    /** @param list<string> $scope
     * @return array<string,mixed>
     */
    private function record(stdClass $event, array $scope): array
    {
        $id = (string) $event->id;
        $history = ['recordId' => $id, 'asOf' => $this->cutoff];
        if ($this->view === 'loans') {
            $history['state'] = 'all';
        }
        $href = $this->historical ? '/browse/'.$this->view.'?'.http_build_query($history)
            : ($this->view === 'loans' ? '/loans/' : '/events/').$id;

        return [
            'id' => $id, 'orderId' => [(int) $id, 0, 0], 'recordId' => $id, 'byUnit' => [],
            '_oversizedText' => ($event->_over_note ?? false) || ($event->_over_display_name ?? false),
            'lineIds' => [], 'itemIds' => [], 'placeIds' => array_fill_keys($scope, true), 'eventIds' => [$id => true],
            'cells' => ['recordId' => $id, 'effectiveAt' => Wire::instant($event->effective_at),
                'siteDay' => $event->business_date, 'note' => $event->note ?? null],
            'links' => [['label' => '查看单据', 'href' => $href]],
        ];
    }

    /** @param array<string,mixed> $base
     * @param  array<string,BigDecimal>  $quantities
     * @return array<string,mixed>
     */
    private function line(array $base, stdClass $entry, array $quantities): array
    {
        $id = $base['recordId'];
        $base['id'] = $id.':'.$entry->line_no.':'.$entry->allocation_no;
        $base['orderId'] = [(int) $id, $entry->line_no, $entry->allocation_no];
        $base['cells'] += ['line' => (string) $entry->line_no, 'allocation' => (string) $entry->allocation_no,
            'itemCode' => $entry->item_code, 'itemName' => $entry->item_name, 'baseUnit' => $entry->base_unit,
            'lot' => $entry->lot_code, 'serial' => $entry->asset_tag];
        $base['groupKeys']['itemCode'] = $entry->item_id;
        $base['_oversizedText'] = $base['_oversizedText'] || ($this->budget !== null && ReportExportBudget::oversized($entry));
        $base['byUnit'] = [$entry->base_unit => $quantities];
        $base['lineIds'] = [$id.':'.$entry->line_no => true];
        $base['itemIds'] = [$entry->item_id => true];

        return $base;
    }

    /** @param array<string,mixed> $base
     * @param  array<string,mixed>  $detail
     */
    private static function rollup(array &$base, array $detail): void
    {
        $base['_oversizedText'] = $base['_oversizedText'] || $detail['_oversizedText'];
        $base['lineIds'] += $detail['lineIds'];
        $base['itemIds'] += $detail['itemIds'];
        if (array_key_exists('_coverPlace', $detail)) {
            $base['_coverPlace'] = ! array_key_exists('_coverPlace', $base) || $base['_coverPlace'] === $detail['_coverPlace']
                ? $detail['_coverPlace'] : null;
        }
        foreach ($detail['byUnit'] as $unit => $metrics) {
            foreach ($metrics as $metric => $qty) {
                $base['byUnit'][$unit][$metric] = ($base['byUnit'][$unit][$metric] ?? BigDecimal::zero())->plus($qty);
            }
        }
    }
}
