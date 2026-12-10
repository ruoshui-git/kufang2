<?php

namespace App\Domain\Operator;

use App\Domain\Access\Access;
use App\Domain\Catalog\ItemSearch;
use App\Domain\Catalog\ReceiptOptions;
use App\Domain\Counts\CountBrowse;
use App\Domain\Loans\LoanBrowse;
use App\Domain\Media\ItemCoverBatch;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\DamageArrivals;
use App\Domain\Stock\InventoryRead;
use Brick\Math\BigDecimal;

final class OperatorPicker
{
    private const MODES = 'receipt|issue|transfer|lend|damage|repair|dispose|settle|count';

    private const RESOURCE = 'operator-picker';

    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<array-key, mixed>
     */
    public function read(array $raw, bool $settlementEditor = false): array
    {
        $filter = self::filter($raw, $settlementEditor);
        $mode = $filter['mode'];
        $resourceFilter = $filter + ['authRev' => $this->access->authorizationRevision()];
        $inventory = new InventoryRead($this->store, $this->access, $this->now);
        $stockFilter = array_intersect_key($filter, Wire::FILTER) + array_fill_keys(array_keys(Wire::FILTER), null);
        // Exact holdings can remain visible through their retained place and trace after depletion.
        $exactPlace = $filter['placeId'] !== null && ($this->access->places[$filter['placeId']]->storable ?? false);
        $traceItem = $exactPlace && ! in_array($mode, ['receipt', 'count', 'settle'], true) ? $stockFilter['itemId'] : null;
        $places = $inventory->filterScope(array_replace($stockFilter, ['itemId' => $traceItem === null ? $stockFilter['itemId'] : null]));
        if ($traceItem !== null) {
            if ($this->access->mode('catalog_read') === 'direct') {
                $this->access->visibleItem($traceItem);
            } else {
                $this->access->visibleTraceItem($traceItem);
            }
        }
        foreach ($filter['placeIds'] ?? [] as $place) {
            $this->access->visiblePlace($place);
        }

        $arrival = isset($filter['damageDeltaId']) ? $this->visibleArrival($filter['damageDeltaId'], $places) : null;
        $loan = isset($filter['allocationId'])
            ? $this->loans(array_replace($filter, ['q' => null, 'cursor' => null]))['rows'][0] : null;

        $position = PageCursor::position($this->access, self::RESOURCE, $resourceFilter);
        $filter['cursor'] = $position[0] ?? null;
        if ($loan !== null) {
            $this->access->action('settle', [$loan['origin']['id']]);
        } elseif ($arrival !== null) {
            $this->access->action($mode, [$arrival['placeId']], $mode === 'dispose');
        } elseif ($exactPlace && $mode === 'receipt') {
            $this->access->action($mode, [$filter['placeId']]);
        } elseif ($traceItem !== null && in_array($mode, ['issue', 'transfer', 'lend', 'damage'], true)) {
            $this->access->action($mode, [$filter['placeId']]);
        }

        $scope = new CountBrowse($this->store, $this->access, $this->now);
        $page = match ($mode) {
            'receipt' => $this->receipt($filter, $places, $position),
            'repair', 'dispose' => $this->arrivals($filter, $resourceFilter, $arrival),
            'settle' => $settlementEditor
                ? (new LoanBrowse($this->store, $this->access, $this->now))->settlementCandidates($filter)
                : $this->loans($filter),
            'count' => $scope->holdings($filter),
            default => $this->holdings($inventory, $filter, $stockFilter, $scope, $places, $exactPlace),
        };
        if (! in_array($mode, ['receipt', 'repair', 'dispose'], true) && $page['nextCursor'] !== null) {
            $page['nextCursor'] = PageCursor::token($this->access, self::RESOURCE, $resourceFilter, [$page['nextCursor']]);
        }

        if (! $settlementEditor) {
            $page['rows'] = $this->project($mode, $page['rows'], $mode === 'receipt' && $exactPlace ? $filter['placeId'] : null);
        }

        return $page;
    }

    /** @param array<array-key, mixed> $raw
     * @return array<string, mixed>
     */
    private static function filter(array $raw, bool $settlementEditor): array
    {
        $mode = $settlementEditor ? 'settle' : Wire::normalize($raw['mode'] ?? null, self::MODES, '/mode');
        $shape = ['placeId' => '?uuid', 'q' => '?query', 'limit' => 'pageLimit', 'cursor' => '?nonempty'];
        if (! $settlementEditor) {
            $shape = ['mode' => self::MODES] + $shape;
        }
        if ($mode !== 'settle') {
            $shape['itemId'] = '?uuid';
        }
        if (! in_array($mode, ['receipt', 'settle'], true)) {
            $shape += ['lotId' => '?uuid', 'unitId' => '?uuid'];
        }
        $shape += match ($mode) {
            'repair', 'dispose' => ['damageDeltaId' => '?event'],
            'settle' => $settlementEditor ? [] : ['allocationId' => '?uuid'],
            'count' => ['placeIds' => ['set', 'uuid', '', false, 1000], 'observedAt' => '?instant'],
            default => [],
        };
        if (is_string($raw['placeIds'] ?? null)) {
            $raw['placeIds'] = explode(',', $raw['placeIds']);
        }
        $filter = Wire::normalize((object) ($raw + ['limit' => '50']), $shape);
        ApiError::require($filter['q'] === null || mb_strlen($filter['q']) <= 120, 'INVALID_FIELD', '/q');
        if ($mode === 'count' && $filter['placeId'] !== null) {
            ApiError::require(in_array($filter['placeId'], $filter['placeIds'], true), 'INVALID_FIELD', '/placeId');
        }

        return $settlementEditor ? ['mode' => $mode] + $filter + ['allocationId' => null] : $filter;
    }

    /** @param array<string, mixed> $filter
     * @param  list<string>  $places
     * @param  list<string|int>|null  $position
     * @return array{rows:list<array<string,mixed>>, nextCursor:?string}
     */
    private function receipt(array $filter, array $places, ?array $position): array
    {
        $options = new ReceiptOptions($this->store, $this->access);
        $eligible = array_filter($options->places(), static fn ($place) => $place['selectable'] && in_array($place['id'], $places, true));
        if ($filter['placeId'] !== null && ($this->access->places[$filter['placeId']]->storable ?? false)) {
            $eligible = array_filter($eligible, static fn ($place) => $place['id'] === $filter['placeId']);
        }
        if ($eligible === []) {
            return ['rows' => [], 'nextCursor' => null];
        }
        $limit = $filter['limit'];
        $items = $options->itemQuery($filter['q'])
            ->reorder()->orderByRaw('c.code COLLATE "C", i.id')
            ->when($filter['itemId'] !== null, static fn ($query) => $query->where('i.id', $filter['itemId']))
            ->when($position !== null, static fn ($query) => $query->whereRaw('(c.code COLLATE "C", i.id) > (?, ?)', $position))
            ->limit($limit + 1)->get();
        $cursor = null;
        if ($items->count() > $limit) {
            $items->pop();
            $last = $items->last();
            $cursor = PageCursor::token($this->access, self::RESOURCE,
                $filter + ['authRev' => $this->access->authorizationRevision()], [$last->code, $last->id]);
        }

        return ['rows' => $items->map(static fn ($item) => ['itemId' => $item->id])->all(), 'nextCursor' => $cursor];
    }

    /** @param list<string> $places
     * @return array<string, mixed>
     */
    private function visibleArrival(string $id, array $places): array
    {
        $row = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->where('d.id', $id)->where('d.qty', '>', 0)->where('h.condition', 'damaged')
            ->where('d.effective_at', '<=', $this->now)->first(['h.*']);
        ApiError::require($row !== null && in_array($row->place_id, $places, true), 'NOT_FOUND');
        if ($row->tracked_unit_id !== null) {
            $this->access->visibleUnit($row->tracked_unit_id);
        }

        return Store::key($row);
    }

    /** @param array<string, mixed> $filter
     * @param  array<string, mixed>  $resourceFilter
     * @param  array<string, mixed>|null  $arrival
     * @return array{rows:list<array<string,mixed>>,nextCursor:?string}
     */
    private function arrivals(array $filter, array $resourceFilter, ?array $arrival): array
    {
        $rows = (new DamageArrivals($this->store, $this->access, $this->now))->rows(
            $arrival['placeId'] ?? $filter['placeId'],
            $filter['itemId'],
            $arrival === null ? null : [$filter['damageDeltaId']],
        );
        $matching = null;
        if ($rows !== [] && $filter['q'] !== null) {
            $items = $this->store->table('item as i')->whereIn('i.id', array_column(array_column($rows, 'key'), 'itemId'));
            ItemSearch::apply($this->store, $items, $filter['q']);
            $matching = array_fill_keys($items->pluck('i.id')->all(), true);
        }
        $rows = array_values(array_filter($rows, function (array $row) use ($filter, $matching): bool {
            $key = $row['key'];
            $grant = $this->access->mode($filter['mode'], $key['placeId']);

            return ($grant === 'direct' || ($filter['mode'] === 'dispose' && $grant === 'approval'))
                && ($filter['lotId'] === null || $filter['lotId'] === $key['lotId'])
                && ($filter['unitId'] === null || $filter['unitId'] === $key['unitId'])
                && ($matching === null || isset($matching[$key['itemId']]));
        }));

        return PageCursor::page($this->access, self::RESOURCE, $resourceFilter, $rows, static fn ($row) => [(int) $row['arrivalDeltaId']]);
    }

    /** @param array<string, mixed> $filter
     * @return array{rows:list<array<string,mixed>>,nextCursor:?string}
     */
    private function loans(array $filter): array
    {
        return (new LoanBrowse($this->store, $this->access, $this->now))->eligible($filter, operatorActivitySearch: true);
    }

    /** @param array<string, mixed> $filter
     * @param  array<string, mixed>  $stockFilter
     * @param  list<string>  $places
     * @return array{rows:list<array<string,mixed>>,nextCursor:?string}
     */
    private function holdings(InventoryRead $inventory, array $filter, array $stockFilter, CountBrowse $scope, array $places, bool $exactPlace): array
    {
        $mode = $filter['mode'];
        $stockFilter = array_replace($stockFilter, [
            'condition' => $mode === 'transfer' ? null : 'fit',
            'activeItemsOnly' => true, 'exactPlace' => $exactPlace,
        ]);
        $eligible = array_values(array_intersect($scope->operationPlaces($mode), $places));
        $reader = new DamageArrivals($this->store, $this->access, $this->now);
        $arrivals = null;
        $rows = [];
        $cursor = $filter['cursor'];
        do {
            $page = $inventory->browsePlaces($stockFilter, $eligible, $filter['limit'] - count($rows), $cursor, interactive: true);
            foreach ($page['rows'] as $row) {
                if ($mode === 'transfer' && $row['condition'] === 'damaged') {
                    if ($arrivals === null) {
                        $arrivals = [];
                        foreach ($reader->rows($filter['placeId'], $filter['itemId']) as $arrival) {
                            $key = Wire::canonical(Wire::keyTuple($arrival['key']));
                            $arrivals[$key] = ($arrivals[$key] ?? BigDecimal::zero())->plus($arrival['remaining']);
                        }
                    }
                    $remaining = $arrivals[Wire::canonical(Wire::keyTuple($row))] ?? null;
                    if ($remaining === null) {
                        continue;
                    }
                    $row['qty'] = Wire::decimal(BigDecimal::min($row['qty'], $remaining));
                }
                $rows[] = $row;
            }
            $cursor = $page['nextCursor'];
        } while ($cursor !== null && count($rows) < $filter['limit']);

        return ['rows' => $rows, 'nextCursor' => $cursor];
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function project(string $mode, array $rows, ?string $receiptPlace): array
    {
        if ($mode === 'settle') {
            $rows = array_values(array_filter($rows, static fn ($row) => $row['eligible']));
        }
        if ($rows === []) {
            return [];
        }
        $keys = array_map(static fn ($row) => [
            'itemId' => $row['key']['itemId'] ?? $row['itemId'],
            'placeId' => $row['key']['placeId'] ?? $row['origin']['id'] ?? $row['placeId'] ?? $receiptPlace,
        ], $rows);
        $ids = array_unique(array_column($keys, 'itemId'));
        $items = $this->store->table('item as i')->join('item_code as c', 'i.id', '=', 'c.item_id')
            ->where('c.canonical', true)->whereIn('i.id', $ids)->get(['i.id', 'c.code', 'i.name', 'i.tracking', 'i.base_unit'])->keyBy('id');
        $conversions = in_array($mode, ['settle', 'count'], true) ? collect() : $this->store->table('conversion')
            ->whereIn('item_id', $ids)->orderByRaw('entry_unit COLLATE "C"')->get()->groupBy('item_id');
        $covers = ItemCoverBatch::project($this->store, $this->access, $keys);
        $places = new Places($this->store, $this->access);
        $labels = [];
        foreach (array_unique(array_filter(array_column($keys, 'placeId'))) as $place) {
            $labels[$place] = $places->summary($place);
        }
        $result = [];
        foreach ($rows as $index => $row) {
            ['itemId' => $itemId, 'placeId' => $placeId] = $keys[$index];
            $item = $items[$itemId];
            $source = match ($mode) {
                'receipt' => $itemId,
                'settle' => $row['id'],
                'repair', 'dispose' => $row['arrivalDeltaId'],
                default => array_intersect_key($row, array_flip(['placeId', 'itemId', 'condition', 'lotId', 'unitId'])),
            };
            $result[] = [
                'key' => $source,
                'item' => ['id' => $itemId, 'code' => $item->code, 'name' => $item->name, 'tracking' => $item->tracking],
                'place' => $labels[$placeId] ?? null,
                'baseUnit' => $item->base_unit,
                'entryUnits' => [$item->base_unit, ...($conversions->get($itemId)?->pluck('entry_unit')->all() ?? [])],
                'remaining' => $row['remaining'] ?? $row['qty'] ?? null,
                'thumbnail' => $covers[$index],
                'eligibility' => $mode === 'dispose' ? $this->access->mode('dispose', $placeId) : 'direct',
            ] + ($mode === 'settle' ? ['checkoutId' => $row['checkoutId']] : []);
        }

        return $result;
    }
}
