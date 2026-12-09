<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;

final class OperatorLoanHistory
{
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly ReportAccess $visibility,
    ) {}

    /** @param array<string,mixed> $raw
     * @return array{rows:list<array<string,mixed>>,nextCursor:?string}
     */
    public function read(string $id, array $raw): array
    {
        $filter = Wire::normalize((object) ($raw + ['limit' => '50']), ['limit' => 'pageLimit', 'cursor' => '?nonempty']);
        $this->visibility->authorize('loans', ['recordId' => $id]);
        $filter['_authRevision'] = $this->access->authorizationRevision();
        $resource = 'operator-loan-history:'.$id;
        $cursor = PageCursor::position($this->access, $resource, $filter);
        $query = $this->relation($id);
        if ($cursor !== null) {
            [$time, $event, $line, $allocation] = $cursor;
            $query->whereRaw('(e.effective_at, e.id, -k.line_no, -k.allocation_no) < (?::timestamptz, ?::bigint, ?::integer, ?::integer)',
                [$time, $event, -$line, -$allocation]);
        }
        $rows = [];
        $position = [];
        foreach ($query->orderByDesc('e.effective_at')->orderByDesc('e.id')->orderBy('k.line_no')->orderBy('k.allocation_no')->lazy(100) as $fact) {
            $event = (string) $fact->event_id;
            if (! $this->access->placeVisible($fact->source_place_id) || $this->visibility->event($event) === null
                || ($fact->original_id !== null && $this->visibility->event((string) $fact->original_id) === null)
                || ($fact->prior_source !== null && $this->visibility->event((string) $fact->prior_source) === null)) {
                continue;
            }
            if (count($rows) === $filter['limit']) {
                return ['rows' => $rows, 'nextCursor' => PageCursor::token($this->access, $resource, $filter, $position)];
            }
            $time = Wire::instant($fact->effective_at);
            $position = [$time, (int) $event, $fact->line_no, $fact->allocation_no];
            $rows[] = [
                'eventId' => $event, 'effectiveAt' => $time, 'lineNo' => $fact->line_no, 'allocationNo' => $fact->allocation_no,
                'kind' => $fact->outcome, 'allocationId' => $fact->loan_allocation_id, 'baseUnit' => $fact->base_unit,
                'quantity' => Wire::decimal(BigDecimal::of($fact->quantity)->abs()), 'trackedUnitId' => $fact->tracked_unit_id,
                'href' => '/events/'.$event,
            ];
        }

        return ['rows' => $rows, 'nextCursor' => null];
    }

    private function relation(string $id): Builder
    {
        $deltas = $this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
            ->where('la.checkout_id', $id)->where('d.outcome', '<>', 'checkout')
            ->select('d.event_id', 'd.line_no', 'd.allocation_no', 'd.loan_allocation_id', 'la.source_place_id', 'd.outcome', 'd.qty');
        // Lost recoveries have no loan delta. The native recovery has one allocation for its tagged unit.
        // A reversal copies that exact line and allocation coordinate.
        $recoveries = $this->store->table('custody_recovery as r')->join('loan_allocation as la', 'la.id', '=', 'r.loan_allocation_id')
            ->join('allocation as original', static fn ($join) => $join->on('original.event_id', 'r.event_id')
                ->on('original.tracked_unit_id', 'r.tracked_unit_id'))
            ->join('event as e', static fn ($join) => $join->on('e.id', 'r.event_id')
                ->orWhere(static fn ($reverse) => $reverse->whereColumn('e.original_id', 'r.event_id')->where('e.kind', 'reverse')))
            ->where('la.checkout_id', $id)->where('r.from_state', 'lost')
            ->whereNotExists($this->store->table('loan_delta as direct')->whereColumn('direct.event_id', 'e.id')
                ->whereColumn('direct.line_no', 'original.line_no')->whereColumn('direct.allocation_no', 'original.allocation_no'))
            ->select('e.id', 'original.line_no', 'original.allocation_no', 'r.loan_allocation_id', 'la.source_place_id')
            ->selectRaw("CASE WHEN e.kind = 'reverse' THEN 'reverse' ELSE 'recovered_by_staff' END, NULL::numeric");

        return $this->store->db->query()->fromSub($deltas->unionAll($recoveries), 'history')
            ->join('event as e', 'e.id', '=', 'history.event_id')
            ->join('allocation as k', static fn ($join) => $join->on('k.event_id', 'history.event_id')
                ->on('k.line_no', 'history.line_no')->on('k.allocation_no', 'history.allocation_no'))
            ->join('item as i', 'i.id', '=', 'k.item_id')
            ->leftJoin('custody_recovery as prior', 'prior.event_id', '=', 'e.original_id')
            ->select('history.event_id', 'history.loan_allocation_id', 'history.source_place_id', 'history.outcome',
                'e.effective_at', 'e.original_id', 'prior.source_event_id as prior_source',
                'k.line_no', 'k.allocation_no', 'k.tracked_unit_id', 'i.base_unit')
            ->selectRaw('coalesce(history.qty, k.qty) AS quantity');
    }
}
