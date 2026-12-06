<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Catalog\ItemSearch;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use stdClass;

final class ReportStock
{
    /** @param array<string,mixed> $query
     * @param  list<string>  $places
     */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly string $view,
        private readonly array $query,
        private readonly string $cutoff,
        private readonly array $places,
        private readonly ?ReportExportBudget $budget = null,
        private readonly bool $sourcesOnly = false,
    ) {}

    /** @return iterable<array<string,mixed>> */
    public function rows(): iterable
    {
        $reconcile = $this->view === 'reconciliation';
        $bounds = $reconcile ? [ReportQuery::start($this->query['from']), min($this->cutoff, ReportQuery::end($this->query['through']))] : null;
        $ledger = $this->stock($bounds);
        if ($reconcile) {
            $ledger->unionAll($this->matchedCounts($bounds));
        } elseif (in_array($this->view, ['stock', 'locations'], true)) {
            $ledger->unionAll($this->loans());
        }
        $day = Wire::siteDate($this->cutoff);
        foreach ($this->grouped($ledger) as $row) {
            $cells = $row['cells'];
            $qty = $row['quantities'];
            if ($reconcile) {
                ApiError::require($qty['opening']->plus($qty['incoming'])->minus($qty['outgoing'])->plus($qty['adjustments'])
                    ->isEqualTo($qty['closing']), 'INTERNAL');
            } elseif ($this->view === 'expiry') {
                $state = InventoryRead::expiry($cells['first'], $cells['last'], $day, true);
                $status = $this->query['expiry'];
                $soon = $cells['last'] !== null && $cells['last'] >= $day && $cells['last'] <= ReportQuery::shift($day, 30);
                if (! $qty['onHand']->isPositive() || ($status !== 'all' && ($status === 'soon' ? ! $soon : $status !== $state))) {
                    continue;
                }
                $row['groupKeys']['expiry'] = $state;
                $row['cells']['expiry'] = ReportColumns::VALUES[$state];
            } elseif ($this->view === 'damage') {
                if (! $qty['damaged']->isPositive()) {
                    continue;
                }
            } else {
                $qty['total'] = $qty['available']->plus($qty['loaned'])->plus($qty['damaged']);
                $bucket = $this->query['stockStatus'] ?? 'all';
                if (($this->view === 'locations' && ! $qty['total']->isPositive()) || ($bucket !== 'all' && ! $qty[$bucket]->isPositive())) {
                    continue;
                }
                if ($qty['total']->isPositive()) {
                    $row['populatedItem'] = $row['id'][1];
                    $row['populatedPlace'] = $row['id'][0];
                }
            }
            $row['byUnit'] = [$cells['baseUnit'] => $qty];
            unset($row['quantities']);

            yield $row;
        }
    }

    /** @param array{string,string}|null $bounds */
    private function stock(?array $bounds): Builder
    {
        $stock = $this->store->table('holding as h')->join('stock_delta as d', 'd.holding_id', '=', 'h.id')
            ->whereIn('h.place_id', $this->places)->where('d.effective_at', '<=', $bounds[1] ?? $this->cutoff)
            ->groupBy('h.id')->select('h.place_id', 'h.item_id', 'h.lot_id', 'h.tracked_unit_id');
        if ($bounds !== null) {
            $stock->join('event as e', 'e.id', '=', 'd.event_id');
            $normal = "e.kind NOT IN ('opening','count','reverse','correction','provenance')";
            $stock->selectRaw("coalesce(sum(d.qty) FILTER (WHERE d.effective_at < ?), 0) AS opening,
                coalesce(sum(d.qty) FILTER (WHERE d.effective_at >= ? AND d.qty > 0 AND {$normal}),0) AS incoming,
                coalesce(-sum(d.qty) FILTER (WHERE d.effective_at >= ? AND d.qty < 0 AND {$normal}),0) AS outgoing,
                coalesce(sum(d.qty) FILTER (WHERE d.effective_at >= ? AND NOT ({$normal})),0) AS adjustments,
                sum(d.qty) AS closing", array_fill(0, 4, $bounds[0]))
                ->havingRaw('sum(d.qty) <> 0 OR coalesce(sum(d.qty) FILTER (WHERE d.effective_at < ?),0) <> 0
                    OR bool_or(d.effective_at >= ?)', [$bounds[0], $bounds[0]]);
        } else {
            $stock->selectRaw("coalesce(sum(d.qty) FILTER (WHERE h.condition = 'fit'),0) AS available,
                coalesce(sum(d.qty) FILTER (WHERE h.condition = 'damaged'),0) AS damaged, sum(d.qty) AS \"onHand\",
                0 AS loaned, 0 AS total");
        }
        if ($this->view === 'expiry') {
            $stock->whereNotNull('h.lot_id');
        }

        return $this->attributes($stock, 'h');
    }

    /** @param array{string,string} $bounds */
    private function matchedCounts(array $bounds): Builder
    {
        $observations = $this->store->table('count_row as h')->join('count_session as c', 'c.id', '=', 'h.count_id')
            ->join('event as e', 'e.id', '=', 'c.event_id')->whereBetween('e.effective_at', $bounds)
            ->whereColumn('h.observed', 'h.baseline')->whereIn('h.place_id', $this->places)
            ->select('h.place_id', 'h.item_id', 'h.lot_id', 'h.tracked_unit_id')
            ->selectRaw('0 AS opening, 0 AS incoming, 0 AS outgoing, 0 AS adjustments, 0 AS closing');

        return $this->attributes($observations, 'h');
    }

    private function loans(): Builder
    {
        $loans = $this->store->table('loan_allocation as la')->join('allocation as a', static fn ($join) => $join
            ->on('a.event_id', 'la.checkout_id')->on('a.line_no', 'la.line_no')->on('a.allocation_no', 'la.allocation_no'))
            ->join('loan_delta as d', 'd.loan_allocation_id', '=', 'la.id')
            ->join('event as e', 'e.id', '=', 'd.event_id')->where('e.effective_at', '<=', $this->cutoff)
            ->whereIn('la.source_place_id', $this->places)
            ->groupBy('la.source_place_id', 'a.item_id', 'a.lot_id', 'a.tracked_unit_id')
            ->select('la.source_place_id as place_id', 'a.item_id', 'a.lot_id', 'a.tracked_unit_id')
            ->selectRaw('0 AS available, 0 AS damaged, 0 AS "onHand", sum(d.qty) AS loaned, 0 AS total')
            ->havingRaw('sum(d.qty) > 0');

        return $this->attributes($loans, 'a');
    }

    private function attributes(Builder $input, string $key): Builder
    {
        foreach (['itemId' => 'item_id', 'lotId' => 'lot_id', 'unitId' => 'tracked_unit_id'] as $field => $column) {
            if (isset($this->query[$field])) {
                $input->where($key.'.'.$column, $this->query[$field]);
            }
        }
        if ($this->query['lotDetail'] && $this->access->mode('catalog_read') !== 'direct') {
            $readable = $this->access->readableStorablePlaces();
            $held = $this->store->table('holding as current_stock')->whereColumn('current_stock.lot_id', $key.'.lot_id')
                ->where('current_stock.qty', '>', 0)->whereIn('current_stock.place_id', $readable);
            $lent = $this->store->table('loan_allocation as current_loan')->join('allocation as trace', static fn ($join) => $join
                ->on('trace.event_id', 'current_loan.checkout_id')->on('trace.line_no', 'current_loan.line_no')
                ->on('trace.allocation_no', 'current_loan.allocation_no'))
                ->whereColumn('trace.lot_id', $key.'.lot_id')->where('current_loan.remaining', '>', 0)
                ->whereIn('current_loan.source_place_id', $readable);
            $input->where(fn (Builder $where) => $where->whereNull($key.'.lot_id')->orWhereExists($held)->orWhereExists($lent));
        }
        if ($this->query['serialDetail']) {
            $units = new UnitVisibility($this->store, $this->access);
            $input->where(fn (Builder $where) => $where->whereNull($key.'.tracked_unit_id')
                ->orWhere(fn (Builder $where) => $units->apply($where, $key.'.tracked_unit_id')));
        }

        $query = $this->store->db->query()->fromSub($input, 'k')
            ->join('item as i', 'i.id', '=', 'k.item_id')
            ->join('item_code as code', static fn ($join) => $join->on('code.item_id', 'i.id')->where('code.canonical', true))
            ->select('k.*');
        $this->text($query, 'i.name', 'name');
        $this->text($query, 'i.base_unit', 'base_unit');
        $this->text($query, 'code.code', 'code');
        if ($this->budget === null || (! $this->sourcesOnly
            && (in_array('note', $this->query['columns'], true) || $this->query['sort'] === 'note'))) {
            $this->text($query, 'i.description', 'description');
        }
        if ($this->query['lotDetail']) {
            $query->leftJoin('lot as lot', 'lot.id', '=', 'k.lot_id');
            $this->text($query, 'lot.code', 'lot_code');
        }
        if ($this->query['serialDetail']) {
            $query->leftJoin('tracked_unit as u', 'u.id', '=', 'k.tracked_unit_id');
            $this->text($query, 'u.asset_tag', 'asset_tag');
        }
        if ($this->view === 'expiry') {
            $query->leftJoinLateral($this->store->table('lot_revision as r')->whereColumn('r.lot_id', 'k.lot_id')
                ->orderByDesc('r.revision')->limit(1), 'r')->addSelect('r.expiry_first', 'r.expiry_last');
        }
        if ($this->view !== 'locations' && isset($this->query['q'])) {
            ItemSearch::apply($this->store, $query, $this->query['q']);
        }

        return $query;
    }

    private function text(Builder $query, string $column, string $alias): void
    {
        if ($this->budget === null) {
            $query->addSelect($column.' as '.$alias);
        } else {
            ReportExportBudget::selectText($query, $column, $alias);
        }
    }

    /** @return iterable<array<string,mixed>> */
    private function grouped(Builder $ledger): iterable
    {
        // Consume adjacent physical and loan entries for each selected grain.
        $entries = $this->store->db->query()->fromSub($ledger, 'entries')->orderBy('item_id');
        foreach (['locationDetail' => 'place_id', 'lotDetail' => 'lot_id', 'serialDetail' => 'tracked_unit_id'] as $filter => $column) {
            if ($this->query[$filter]) {
                $entries->orderBy($column);
            }
        }
        $row = [];
        foreach ($this->budget === null ? $entries->cursor() : ReportExportBudget::fetch($entries) as $entry) {
            $id = [$this->query['locationDetail'] ? $entry->place_id : null, $entry->item_id,
                $this->query['lotDetail'] ? $entry->lot_id : null, $this->query['serialDetail'] ? $entry->tracked_unit_id : null];
            if ($row !== [] && $row['id'] !== $id) {
                yield $row;
                $row = [];
            }
            $this->fold($row, $entry, $id);
        }
        if ($row !== []) {
            yield $row;
        }
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  array{?string,string,?string,?string}  $id
     */
    private function fold(array &$row, stdClass $entry, array $id): void
    {
        [$place, , $lot] = $id;
        if ($row === []) {
            $row = [
                'id' => $id, 'orderId' => $id, 'quantities' => [],
                '_oversizedText' => $this->budget !== null && ReportExportBudget::oversized($entry),
                'cells' => [
                    'itemCode' => $entry->code, 'itemName' => $entry->name, 'baseUnit' => $entry->base_unit,
                    'place' => $place === null ? null : $this->access->places[$place]->label,
                    'lot' => $entry->lot_code ?? null, 'serial' => $entry->asset_tag ?? null,
                    'first' => $entry->expiry_first ?? null, 'last' => $entry->expiry_last ?? null, 'note' => $entry->description ?? null,
                ],
                'groupKeys' => ['place' => $place, 'itemCode' => $entry->item_id, 'lot' => $lot],
                'placeIds' => [], 'itemIds' => [$entry->item_id => true],
            ];
        }
        $row['placeIds'][$entry->place_id] = true;
        foreach (ReportColumns::metrics($this->view) as $name) {
            $row['quantities'][$name] = ($row['quantities'][$name] ?? BigDecimal::zero())->plus($entry->$name);
        }
    }
}
