<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Catalog\ItemSearch;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use Generator;
use Illuminate\Database\Query\Builder;
use stdClass;

final class ReportDocuments
{
    private const ACTIVITY_BATCH = 100;

    /** @var array<string,true> */
    private readonly array $placeSet;

    private readonly ?OperatorStockFacts $facts;

    private readonly ?ReportEndpointsProjection $endpoints;

    private readonly bool $operator;

    /** @param array<string,mixed> $query
     * @param  list<string>  $places
     */
    public function __construct(
        private readonly Store $store,
        Access $access,
        private readonly ReportAccess $visibility,
        private readonly string $view,
        private readonly array $query,
        private readonly string $cutoff,
        array $places,
        private readonly bool $historical,
        private readonly ?ReportExportBudget $budget = null,
        private readonly bool $sourcesOnly = false,
        private readonly bool $countOnly = false,
    ) {
        $this->placeSet = array_fill_keys($places, true);
        $this->operator = ($query['profile'] ?? null) === 'operator';
        $this->facts = $this->operator && $view !== 'activities'
            ? new OperatorStockFacts($store, $access, $view, $query, $places, $budget) : null;
        $this->endpoints = $this->operator ? new ReportEndpointsProjection($store, $access) : null;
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
        if ($this->budget === null && $this->operator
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

    /** @param array<string,mixed> $exportTotals */
    public function exceeds(array $exportTotals, ReportAccess $export): bool
    {
        $limit = (int) $exportTotals['rowCount'];
        if ($this->view === 'activities') {
            return $this->activitiesExceed($limit, (int) $exportTotals['movementCount']);
        }
        if ($this->placeSet === []) {
            return false;
        }
        $rows = 0;
        foreach ($this->events()->lazyById(100, 'e.id', 'id')->chunk(100) as $batch) {
            $events = $batch->keyBy('id')->all();
            $scopes = $this->visibility->documentScopes(array_map(strval(...), array_keys($events)));
            [$count, $activityFenced] = $this->countDocuments(array_intersect_key($events, $scopes), $scopes, $export);
            $rows += $count;
            if ($rows > $limit || $activityFenced) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key,stdClass>  $events
     * @param  array<array-key,list<string>>  $scopes
     * @return array{int,bool}
     */
    private function countDocuments(array $events, array $scopes, ReportAccess $export): array
    {
        if ($this->view === 'movements') {
            $events = array_filter($events, fn (stdClass $event): bool => $this->matchesKind($event)
                && (! $this->groupsByActivity() || $event->activity_id === null
                    || $this->visibility->activity($event->activity_id, $event->activity_scope) !== null));
        }
        if ($events === []) {
            return [0, false];
        }
        $ids = array_map(strval(...), array_keys($events));
        if ($this->view === 'loans') {
            $balances = $this->loanBalances($ids);
            $outstanding = array_fill_keys((clone $balances)->where('balance.outstanding', '>', 0)->distinct()->pluck('k.event_id')->all(), true);
            $ids = array_values(array_filter($ids, function (string $id) use ($events, $outstanding): bool {
                [$state, $due] = $this->loanStates($events[$id], isset($outstanding[$id]));

                return ($this->query['state'] === 'all' || $this->query['state'] === $state) && $this->matchesDue($events[$id], $due);
            }));
            $allocations = $this->loanAllocations($balances)->whereIn('k.event_id', $ids);
            $fenced = [];
            if (in_array('activity', [...$this->query['columns'], ...$this->query['groupBy'], $this->query['sort']], true)) {
                foreach ($ids as $id) {
                    $event = $events[$id];
                    if ($event->activity_id !== null
                        && $this->visibility->activity($event->activity_id, $event->activity_scope) !== null
                        && $export->activity($event->activity_id, $event->activity_scope) === null) {
                        $fenced[] = $id;
                    }
                }
            }
            $activityFenced = $fenced !== [] && (clone $allocations)->whereIn('k.event_id', $fenced)->exists();
            $count = $this->query['layout'] === 'lines' ? $allocations->count() : $allocations->distinct()->count('k.event_id');

            return [$count, $activityFenced];
        }
        if ($this->view === 'counts') {
            $matched = $this->countObservations(array_column($events, 'count_id'))
                ->select('k.count_id')->distinct()->pluck('count_id')->all();
            $matched = array_fill_keys($matched, 1);
        } else {
            $matched = $this->countMovementAllocations($ids)->select('k.event_id')->selectRaw('count(*) as matched')
                ->groupBy('k.event_id')->pluck('matched', 'event_id')->all();
        }
        $rows = $this->view === 'movements' && $this->query['layout'] === 'lines' ? array_sum($matched) : count($matched);
        foreach ($events as $id => $event) {
            $emptyEligible = $this->view === 'counts' ? ! isset($matched[$event->count_id])
                : ($event->kind === 'provenance' && ! isset($matched[$id]));
            if ($emptyEligible && $this->emptyRecordMatches($event) && array_any($scopes[$id], fn (string $place): bool => isset($this->placeSet[$place]))) {
                $rows++;
            }
        }

        return [$rows, false];
    }

    /**
     * Internal R09 relation. Only matched, whole-readable loan rows get raw allocation keys.
     *
     * @param  array<string,true>  $selection
     * @return iterable<array<string,mixed>>
     */
    public function selectedLoans(array $selection): iterable
    {
        $events = array_unique(array_map(static fn ($id) => explode(':', (string) $id, 2)[0], array_keys($selection)));
        yield from $this->operatorDocuments($this->events()->whereIn('e.id', $events)->get()->all(), $selection);
    }

    /** @param list<stdClass> $events
     * @param  array<string,true>|null  $selection
     * @return iterable<array<string,mixed>>
     */
    private function operatorDocuments(array $events, ?array $selection = null): iterable
    {
        if ($events === [] || $this->placeSet === []) {
            return;
        }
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
        $query = $this->loanAllocations($balances);
        if ($selection !== null) {
            $query->addSelect('la.id as loan_allocation_id');
        }
        $allocations = $query->get()->groupBy('event_id');
        foreach ($events as $event) {
            if (isset($scopes[$event->id])) {
                yield from $this->loans($event, $scopes[$event->id], isset($outstanding[$event->id]), $allocations[$event->id] ?? [], $selection);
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
        $this->visibility->selectActivityScope($query, 'a.activity_id');
        if ($this->operator && (isset($this->query['from']) || isset($this->query['through']))) {
            $query->leftJoin('activity as linked_activity', 'linked_activity.id', '=', 'a.activity_id')
                ->addSelect('linked_activity.starts_on as activity_starts_on', 'linked_activity.ends_on as activity_ends_on');
        }
        if ($this->view === 'movements' || ($this->operator && $this->view === 'loans')) {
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
                ->addSelect('c.id as count_id', 'c.actor_id as count_owner');
        }
        $events = $this->attribution($events);
        if (isset($this->query['activityId'])) {
            $events->where('a.activity_id', $this->query['activityId']);
        }
        if ($this->view === 'loans') {
            $events->join('loan as l', 'l.checkout_id', '=', 'e.id')
                ->addSelect('l.member_id', 'l.due_on');
            if (! $this->countOnly) {
                $events->join('member as m', 'm.id', '=', 'l.member_id');
                $this->text($events, 'm.display_name', 'display_name');
            }
            if (isset($this->query['memberId'])) {
                $events->where('l.member_id', $this->query['memberId']);
            }
        } else {
            $kind = ($this->operator ? null : $this->query['kind']) ?? (isset($this->query['purpose']) ? 'issue' : null);
            $events->whereIn('e.kind', $kind === null ? explode('|', ReportColumns::KINDS) : [$kind]);
            if ($this->operator) {
                $events->leftJoin('event as original', 'original.id', '=', 'e.original_id')
                    ->addSelect('original.kind as original_kind');
            }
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

        return $allocations;
    }

    /** @param list<string> $ids */
    private function countMovementAllocations(array $ids): Builder
    {
        $physical = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id');
        $loans = $this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id');
        foreach (['h.place_id' => $physical, 'la.source_place_id' => $loans] as $column => $leg) {
            $leg->selectRaw('1')->whereIn($column, array_keys($this->placeSet));
            foreach (['event_id', 'line_no', 'allocation_no'] as $coordinate) {
                $leg->whereColumn('d.'.$coordinate, 'k.'.$coordinate);
            }
        }

        return $this->movementAllocations($ids)->where(fn (Builder $eligible) => $eligible->whereExists($physical)->orWhereExists($loans));
    }

    private function matchesKind(stdClass $event): bool
    {
        $kinds = $this->query['kinds'] ?? (isset($this->query['kind']) ? [$this->query['kind']] : null);

        return $kinds === null || in_array($event->kind, $kinds, true);
    }

    /** @param list<string> $ids */
    private function movementLegs(array $ids): Builder
    {
        $query = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->whereIn('d.event_id', $ids)->select('d.event_id', 'd.line_no', 'd.allocation_no', 'd.qty', 'h.condition', 'h.place_id');
        if ($this->operator) {
            $places = array_keys($this->placeSet);
            $marks = implode(',', array_fill(0, count($places), '?'));
            $query->selectRaw("h.place_id IN ({$marks}) AS eligible", $places);

            return $this->store->db->query()->fromSub($query, 'leg')->groupBy('event_id', 'line_no', 'allocation_no')
                ->select('event_id', 'line_no', 'allocation_no')
                ->selectRaw("bool_or(eligible) AS eligible,
                    coalesce(sum(qty) FILTER (WHERE eligible AND qty > 0),0) AS positive,
                    coalesce(-sum(qty) FILTER (WHERE eligible AND qty < 0),0) AS negative,
                    coalesce(sum(qty) FILTER (WHERE eligible AND condition = 'fit'),0) AS net,
                    jsonb_agg(jsonb_build_object('placeId', place_id, 'condition', condition, 'incoming', qty > 0)) AS endpoints");
        }

        return $query->whereIn('h.place_id', array_keys($this->placeSet))
            ->groupBy('d.event_id', 'd.line_no', 'd.allocation_no')->select('d.event_id', 'd.line_no', 'd.allocation_no')
            ->selectRaw("coalesce(sum(d.qty) FILTER (WHERE d.qty > 0),0) AS positive,
                coalesce(-sum(d.qty) FILTER (WHERE d.qty < 0),0) AS negative,
                coalesce(sum(d.qty) FILTER (WHERE h.condition = 'fit'),0) AS net");
    }

    /** @param list<string> $ids */
    private function movementLoanEffects(array $ids): Builder
    {
        $query = $this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
            ->whereIn('d.event_id', $ids)
            ->select('d.event_id', 'd.line_no', 'd.allocation_no', 'd.qty');

        return $this->operator ? $query->addSelect('la.source_place_id')->selectRaw('d.qty > 0 AS incoming')
            : $query->whereIn('la.source_place_id', array_keys($this->placeSet));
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
        if (! $this->activityFact($base, $event)) {
            return;
        }
        $base['cells']['kind'] = ReportColumns::VALUES[$event->kind];
        $base['groupKeys']['kind'] = $event->kind;
        if ($this->operator) {
            $base['cells'] += ['sourcePlace' => [], 'destinationPlace' => []];
            $base['_facet'] = $event->kind;
            $base['_matchesFacet'] = $this->matchesKind($event);
        }
        $matched = false;
        foreach ($allocations ?? $this->read($this->movementAllocations($ids)) as $allocation) {
            $key = self::coordinate($allocation);
            $legs = $physical[$key] ?? null;
            $loanEffect = $loan[$key] ?? null;
            $loanQty = $this->operator && ! isset($this->placeSet[$loanEffect->source_place_id ?? '']) ? null : ($loanEffect->qty ?? null);
            $hasPhysical = $legs->eligible ?? ($legs !== null);
            if (! $hasPhysical && $loanQty === null) {
                continue;
            }
            $matched = true;
            $metrics = [
                'touched' => BigDecimal::max($legs->positive ?? 0, $legs->negative ?? 0, BigDecimal::of($loanQty ?? 0)->abs()),
                'netAvailable' => BigDecimal::of($legs->net ?? 0),
            ];
            $detail = $this->line($base, $allocation, $metrics);
            if ($this->endpoints !== null) {
                $effect = $metrics['netAvailable'];
                $detail['byUnit'][$allocation->base_unit] += [
                    'availableIn' => BigDecimal::max(0, $effect), 'availableOut' => BigDecimal::max(0, $effect->negated()),
                ];
                $physicalEndpoints = json_decode($legs->endpoints ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                foreach ($this->endpoints->movement($event, $physicalEndpoints, $loanEffect) as $column => $endpoints) {
                    $this->endpointFact($detail, $column, $endpoints);
                }
                $places = array_fill_keys(array_column($physicalEndpoints, 'placeId'), true);
                if ($loanEffect !== null) {
                    $places[$loanEffect->source_place_id] = true;
                }
                $detail['_coverPlace'] = count($places) === 1 ? array_key_first($places) : null;
            }
            if ($this->query['layout'] === 'lines') {
                yield $this->projectRecord($detail);
            } else {
                $this->budget?->charge(192 + strlen((string) $allocation->base_unit));
                self::rollup($base, $detail);
            }
        }
        if ($matched && $this->query['layout'] === 'records') {
            yield $this->projectRecord($base);
        }
        if (! $matched && $event->kind === 'provenance' && array_intersect_key(array_fill_keys($scope, true), $this->placeSet) !== []
            && $this->emptyRecordMatches($event)) {
            yield $this->projectRecord($base);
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

    /** @return array{string,string} */
    private function loanStates(stdClass $event, bool $outstanding): array
    {
        return [$outstanding ? 'outstanding' : 'settled', match (true) {
            $event->due_on === null => 'undated',
            $outstanding && $event->due_on < Wire::siteDate($this->cutoff) => 'overdue',
            default => 'dated',
        }];
    }

    private function matchesDue(stdClass $event, string $due): bool
    {
        $required = $this->query['due'];

        return $required === 'all' || ($required === 'dated' ? $event->due_on !== null : $required === $due);
    }

    /** @param list<string> $scope
     * @param  iterable<stdClass>|null  $allocations
     * @param  array<string,true>|null  $selection
     * @return iterable<array<string,mixed>>
     */
    private function loans(stdClass $event, array $scope, ?bool $outstanding = null, ?iterable $allocations = null, ?array $selection = null): iterable
    {
        if ($outstanding === null || $allocations === null) {
            $balances = $this->loanBalances([(string) $event->id]);
            $outstanding ??= (clone $balances)->where('balance.outstanding', '>', 0)->exists();
            $allocations ??= $this->read($this->loanAllocations($balances));
        }
        [$state, $due] = $this->loanStates($event, $outstanding);
        $requiredState = $this->query['state'];
        if ((! $this->operator && $requiredState !== 'all' && $requiredState !== $state)
            || ! $this->matchesDue($event, $due)) {
            return;
        }
        $base = $this->record($event, $scope);
        $base['cells'] += ['member' => $event->display_name, 'dueOn' => $event->due_on,
            'state' => ReportColumns::VALUES[$state], 'dueState' => ReportColumns::VALUES[$due]];
        $base['groupKeys'] = ['state' => $state, 'dueState' => $due, 'member' => $event->member_id];
        if (! $this->activityFact($base, $event)) {
            return;
        }
        if ($this->operator) {
            $base['_facet'] = $state;
            $base['_matchesFacet'] = $requiredState === 'all' || $requiredState === $state;
        }
        foreach ($allocations as $allocation) {
            $detail = $this->line($base, $allocation, [
                'lent' => BigDecimal::of($allocation->lent), 'outstanding' => BigDecimal::of($allocation->outstanding),
            ]);
            if ($this->endpoints !== null) {
                $detail['_coverPlace'] = $allocation->source_place_id;
                $this->endpointFact($detail, 'origin', [$this->endpoints->endpoint('place', $allocation->source_place_id)]);
            }
            if ($this->query['layout'] === 'lines') {
                if ($selection !== null) {
                    if (! isset($selection[$detail['id']])) {
                        continue;
                    }
                    $detail['_selection'][] = self::loanSelection($allocation);
                }
                yield $this->projectRecord($detail);
            } else {
                if ($selection !== null) {
                    $base['_selection'][] = self::loanSelection($allocation);
                }
                $this->budget?->charge(192 + strlen((string) $allocation->base_unit));
                self::rollup($base, $detail);
            }
        }
        if ($this->query['layout'] === 'records' && $base['byUnit'] !== []
            && ($selection === null || isset($selection[$base['id']]))) {
            yield $this->projectRecord($base);
        }
    }

    /** @return array{allocationId: string, placeId: string, outstanding: string} */
    private static function loanSelection(stdClass $allocation): array
    {
        return ['allocationId' => $allocation->loan_allocation_id, 'placeId' => $allocation->source_place_id,
            'outstanding' => Wire::decimal($allocation->outstanding)];
    }

    /** @param list<string> $scope
     * @return iterable<array<string,mixed>>
     */
    private function counts(stdClass $event, array $scope): iterable
    {
        $base = $this->record($event, $scope);
        $places = [];
        foreach ($this->read($this->countObservations([$event->count_id])) as $row) {
            $this->facts?->retainSearch($base, $row);
            $this->budget?->charge(192 + strlen((string) $row->base_unit));
            $base['_oversizedText'] = $base['_oversizedText'] || ($row->_over_base_unit ?? false);
            $unit = $row->base_unit;
            $difference = BigDecimal::of($row->observed)->minus($row->baseline);
            $metrics = ['difference' => $difference];
            if ($this->operator) {
                $metrics += ['increase' => BigDecimal::max(0, $difference), 'decrease' => BigDecimal::max(0, $difference->negated())];
                $places[$row->place_id] = true;
                $this->categoryFact($base, $row);
            }
            foreach ($metrics as $key => $value) {
                $base['byUnit'][$unit][$key] = ($base['byUnit'][$unit][$key] ?? BigDecimal::zero())->plus($value);
            }
            $base['lineIds'][$event->id.':'.$row->place_id.':'.$row->row_no] = true;
            $base['itemIds'][$row->item_id] = true;
        }
        $count = count($base['lineIds']);
        if ($count > 0 || ($this->emptyRecordMatches($event) && array_intersect_key($base['placeIds'], $this->placeSet) !== [])) {
            $base['cells']['lineCount'] = (string) $count;
            if ($this->operator) {
                $base['_coverPlace'] = count($places) === 1 ? array_key_first($places) : null;
                if ($this->budget === null) {
                    $base['links'] = [...$base['links'], ...$this->visibility->countLinks(
                        $event->count_id, $event->count_owner, array_keys($places ?: array_intersect_key($base['placeIds'], $this->placeSet)), $this->cutoff,
                    )];
                }
            }

            yield $this->projectRecord($base);
        }
    }

    /** @param list<string> $ids */
    private function countObservations(array $ids): Builder
    {
        $query = $this->store->table('count_row as k')->whereIn('k.count_id', $ids)->whereNotNull('k.observed')
            ->whereIn('k.place_id', array_keys($this->placeSet))->select('k.*');
        if ($this->operator && in_array('record', $this->query['searchFields'] ?? [], true)) {
            $query->join('count_session as c', 'c.id', '=', 'k.count_id');
        }

        return $this->items($query, false);
    }

    private function activityQuery(): Builder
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

        return $activities;
    }

    /** @return iterable<array<string,mixed>> */
    private function activities(): iterable
    {
        foreach ($this->activityBatches() as $batch) {
            $links = $this->activityLinks(array_keys($batch));
            foreach ($batch as [$activity, $places]) {
                yield $this->activityRow($activity, $places, self::linksForActivity($links, $activity->id));
            }
        }
    }

    /** @return iterable<array<string,array{stdClass,list<string>}>> */
    private function activityBatches(): iterable
    {
        $query = $this->activityQuery();
        $this->visibility->selectActivityScope($query, 'a.id');
        $rows = $this->budget === null ? $query->lazyById(self::ACTIVITY_BATCH, 'a.id', 'id')
            : $this->read($query->orderBy('a.id'));
        $batch = [];
        foreach ($rows as $activity) {
            $places = $this->visibility->activity($activity->id, $activity->activity_scope);
            if ($places === null || ! $this->visibility->activityInPlaces($places, $this->query)) {
                continue;
            }
            $batch[$activity->id] = [$activity, $places];
            if (count($batch) === self::ACTIVITY_BATCH) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @param  list<string>  $places
     * @param  iterable<stdClass>  $linked
     * @return array<string,mixed>
     */
    private function activityRow(stdClass $activity, array $places, iterable $linked): array
    {
        $scope = array_fill_keys($places, true);
        $movements = $loans = [];
        foreach ($linked as $event) {
            $id = (string) $event->id;
            $endpoints = $this->visibility->event($id);
            if ($endpoints === null || ! $this->activityEventInPlaces($endpoints)) {
                continue;
            }
            $this->budget?->charge(192);
            $scope += array_fill_keys($endpoints, true);
            $movements[$id] = true;
            if ($event->kind === 'checkout') {
                $loans[$id] = true;
            }
        }

        return [
            'id' => $activity->id, 'orderId' => [$activity->id], 'byUnit' => [],
            '_oversizedText' => $this->budget !== null && ReportExportBudget::oversized($activity),
            'itemIds' => [], 'placeIds' => $scope, 'activityIds' => [$activity->id => true], 'eventIds' => $movements,
            'movementIds' => $movements, 'loanIds' => $loans,
            'links' => $this->operator ? [['label' => '查看活动', 'href' => $this->activityHref($activity->id, $places)]] : [],
            'groupKeys' => ['type' => $activity->type_id],
            'cells' => ['activity' => $activity->label, 'type' => $activity->type_label,
                'archived' => $activity->archived, 'from' => $activity->starts_on, 'through' => $activity->ends_on,
                'movementCount' => (string) count($movements), 'loanCount' => (string) count($loans)],
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return Generator<int,stdClass>
     */
    private function activityLinks(array $ids): Generator
    {
        // A single activity can have a long history. Fetch from a PostgreSQL
        // portal so each eligible batch also bounds the buffered link rows.
        yield from ReportExportBudget::fetch($this->activityEventQuery($ids)
            ->select('e.id', 'e.kind', 'a.activity_id')->orderBy('a.activity_id')->orderBy('e.id'));
    }

    /**
     * @param  Generator<int,stdClass>  $links
     * @return iterable<stdClass>
     */
    private static function linksForActivity(Generator $links, string $activity): iterable
    {
        while ($links->valid() && $links->current()->activity_id === $activity) {
            yield $links->current();
            $links->next();
        }
    }

    /** @param list<string> $ids */
    private function activityEventQuery(array $ids): Builder
    {
        return $this->period($this->store->table('event_attribution as a')->join('event as e', 'e.id', '=', 'a.event_id')
            ->where('a.role', 'activity')->whereIn('a.activity_id', $ids)->whereIn('e.kind', explode('|', ReportColumns::KINDS)));
    }

    /** @param list<string> $scope */
    private function activityEventInPlaces(array $scope): bool
    {
        return (! isset($this->query['placeId']) && ! isset($this->query['placeIds']))
            || array_any($scope, fn (string $place): bool => isset($this->placeSet[$place]));
    }

    private function activitiesExceed(int $rowLimit, int $linkLimit): bool
    {
        $rows = $links = 0;
        foreach ($this->activityBatches() as $batch) {
            $rows += count($batch);
            if ($rows > $rowLimit) {
                return true;
            }
            // Checkout links are included in movementCount. Any lost link decreases it.
            $events = $this->activityEventQuery(array_keys($batch))->select('e.id')->lazyById(100, 'e.id', 'id');
            foreach ($events->chunk(100) as $eventBatch) {
                $scopes = $this->visibility->documentScopes(array_map(strval(...), $eventBatch->pluck('id')->all()));
                $links += count(array_filter($scopes, $this->activityEventInPlaces(...)));
                if ($links > $linkLimit) {
                    return true;
                }
            }
        }

        return false;
    }

    private function items(Builder $query, bool $trace = true): Builder
    {
        $query->join('item as i', 'i.id', '=', 'k.item_id');
        $this->text($query, 'i.name', 'item_name');
        $this->text($query, 'i.base_unit', 'base_unit');
        if ($trace && ! $this->countOnly) {
            $query->join('item_code as ic', static fn ($join) => $join->on('ic.item_id', 'i.id')->where('ic.canonical', true))
                ->leftJoin('tracked_unit as serial', 'serial.id', '=', 'k.tracked_unit_id');
            if ($this->facts === null) {
                $query->leftJoin('lot as lot', 'lot.id', '=', 'k.lot_id');
            } else {
                $query->leftJoinSub($this->facts->visibleLots(), 'lot', 'lot.id', '=', 'k.lot_id');
            }
            $this->text($query, 'ic.code', 'item_code');
            $this->text($query, 'lot.code', 'lot_code');
            $this->text($query, 'serial.asset_tag', 'asset_tag');
        }
        foreach (['itemId' => 'item_id', 'lotId' => 'lot_id', 'unitId' => 'tracked_unit_id'] as $field => $column) {
            if (isset($this->query[$field])) {
                $query->where('k.'.$column, $this->query[$field]);
            }
        }
        if ($this->facts !== null) {
            $this->facts->items($query);
            $this->facts->search($query);
        } elseif (isset($this->query['q'])) {
            ItemSearch::apply($this->store, $query, $this->query['q']);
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
        if ($this->countOnly) {
            return;
        }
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
        if ($this->operator) {
            $history['profile'] = 'operator';
            $history += array_intersect_key($this->query, ['from' => true, 'through' => true]);
        }
        if ($this->view === 'loans') {
            $history['state'] = 'all';
        }
        $href = $this->historical ? '/browse/'.$this->view.'?'.http_build_query($history)
            : ($this->view === 'loans' ? '/loans/' : '/events/').$id;

        $row = [
            'id' => $id, 'orderId' => [(int) $id, 0, 0], 'recordId' => $id, 'byUnit' => [],
            '_oversizedText' => ($event->_over_note ?? false) || ($event->_over_display_name ?? false),
            'lineIds' => [], 'itemIds' => [], 'placeIds' => array_fill_keys($scope, true), 'eventIds' => [$id => true],
            'cells' => ['recordId' => $id, 'effectiveAt' => Wire::instant($event->effective_at),
                'siteDay' => $event->business_date, 'note' => $event->note ?? null],
            'links' => [['label' => '查看单据', 'href' => $href]],
        ];
        if ($this->operator) {
            $row['cells']['siteMonth'] = substr(Wire::siteDate(Wire::instant($event->effective_at)), 0, 7);
        }

        return $row;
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
        if ($this->budget !== null && $this->operator && $this->query['layout'] === 'lines' && $entry->lot_code !== null) {
            $base['_projectedTrace'] = ['lot' => $entry->lot_id];
        }
        $this->facts?->retainSearch($base, $entry);
        if ($this->operator) {
            $this->categoryFact($base, $entry);
        }

        return $base;
    }

    /** @param array<string,mixed> $row */
    private function activityFact(array &$row, stdClass $event): bool
    {
        $scope = $event->activity_id === null ? null : $this->visibility->activity($event->activity_id, $event->activity_scope);
        if ($event->activity_id !== null && $scope === null && $this->groupsByActivity()) {
            if ($this->view === 'movements') {
                return false;
            }
            $row['_withheld']['activity'] = true;
        }
        if ($this->view === 'movements' || $this->operator) {
            $row['cells']['activity'] = $scope === null ? null : $event->activity_label;
            $row['groupKeys']['activity'] = $scope === null ? null : $event->activity_id;
            $row['_oversizedText'] = $row['_oversizedText'] || ($scope !== null && ($event->_over_activity_label ?? false));
        }
        if ($scope !== null) {
            $row['activityIds'] = [$event->activity_id => true];
            $row['placeIds'] += array_fill_keys($scope, true);
            if ($this->operator) {
                $overlapsPeriod = (! isset($this->query['from'], $event->activity_ends_on) || $event->activity_ends_on >= $this->query['from'])
                    && (! isset($this->query['through'], $event->activity_starts_on) || $event->activity_starts_on <= $this->query['through']);
                $row['links'][] = ['label' => '查看活动', 'href' => $this->activityHref($event->activity_id, $scope, $overlapsPeriod)];
            }
        }

        return true;
    }

    /** @param list<string> $scope */
    private function activityHref(string $id, array $scope, bool $includePeriod = true): string
    {
        $criteria = $this->historical ? ['asOf' => $this->cutoff] : [];
        if ($includePeriod) {
            $criteria += array_intersect_key($this->query, ['from' => true, 'through' => true]);
        }
        if (isset($this->query['placeId']) && $this->visibility->activityInPlaces($scope, $this->query)) {
            $criteria['placeId'] = $this->query['placeId'];
        }
        $query = http_build_query($criteria);

        return '/activities/'.$id.($query === '' ? '' : '?'.$query);
    }

    private function groupsByActivity(): bool
    {
        return in_array('activity', $this->query['groupBy'], true);
    }

    /** @param array<string,mixed> $row */
    private function categoryFact(array &$row, stdClass $item): void
    {
        $row['cells']['category'] = $item->category_label ?? null;
        if (property_exists($item, 'category_id')) {
            $row['groupKeys']['category'] = $item->category_id;
        } else {
            $row['_withheld']['category'] = true;
        }
    }

    /** @param array<string,mixed> $row
     * @param  list<array<string,mixed>>  $endpoints
     */
    private function endpointFact(array &$row, string $column, array $endpoints): void
    {
        $row['cells'][$column] = ReportEndpointsProjection::ordered($endpoints);
        if (count($endpoints) === 1) {
            $row['groupKeys'][$column] = ReportEndpointsProjection::identity($endpoints[0]);
        }
        $row['groupLabels'][$column] = ReportEndpointsProjection::label($row['cells'][$column]);
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function projectRecord(array $row): array
    {
        if ($this->endpoints === null) {
            return $row;
        }
        $row['cells']['itemCount'] = (string) count($row['itemIds']);
        if (count($row['itemIds']) !== 1) {
            $row['cells']['category'] = null;
        }
        if (isset($row['_coverPlace'])) {
            $place = $this->endpoints->endpoint('place', $row['_coverPlace']);
            $row['cells']['placeCodePath'] = $place['codePath'];
            $row['cells']['placeLabel'] = $place['label'];
        }
        foreach (['sourcePlace', 'destinationPlace', 'origin'] as $column) {
            if (isset($row['_endpoints'][$column])) {
                $this->endpointFact($row, $column, array_values($row['_endpoints'][$column]));
            }
        }

        return $row;
    }

    private function emptyRecordMatches(stdClass $event): bool
    {
        if (isset($this->query['itemId']) || isset($this->query['lotId']) || isset($this->query['unitId'])) {
            return false;
        }
        if ($this->operator && (isset($this->query['baseUnits']) || isset($this->query['tracking']) || isset($this->query['categoryIds'])
            || $this->query['uncategorized'] || $this->query['itemStatus'] !== 'all')) {
            return false;
        }

        return $this->query['q'] === null || ($this->operator && in_array('record', $this->query['searchFields'] ?? [], true)
            && str_contains((string) $event->id, $this->query['q']));
    }

    /** @param array<string,mixed> $base
     * @param  array<string,mixed>  $detail
     */
    private static function rollup(array &$base, array $detail): void
    {
        $base['_oversizedText'] = $base['_oversizedText'] || $detail['_oversizedText'];
        $base['lineIds'] += $detail['lineIds'];
        $base['itemIds'] += $detail['itemIds'];
        if (isset($detail['_searchRequirements'])) {
            $base['_searchRequirements'] = ($base['_searchRequirements'] ?? []) + $detail['_searchRequirements'];
        }
        if (array_key_exists('category', $detail['cells'])) {
            $base['cells']['category'] = $detail['cells']['category'];
        }
        foreach (['sourcePlace', 'destinationPlace', 'origin'] as $column) {
            foreach ($detail['cells'][$column] ?? [] as $endpoint) {
                $base['_endpoints'][$column][Wire::canonical(ReportEndpointsProjection::identity($endpoint))] = $endpoint;
            }
        }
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
