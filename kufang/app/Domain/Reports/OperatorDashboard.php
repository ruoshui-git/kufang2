<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Media\ItemCoverBatch;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class OperatorDashboard
{
    private readonly ReportAccess $visibility;

    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now)
    {
        $this->visibility = new ReportAccess($store, $access, $now);
    }

    /** @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public function read(array $raw): array
    {
        return $this->dashboard($raw, forPage: false)['data'];
    }

    /** @param array<string,mixed> $raw
     * @return array{data:array<string,mixed>,recentMovementDisplay:list<array<string,mixed>>}
     */
    public function page(array $raw): array
    {
        return $this->dashboard($raw, forPage: true);
    }

    /** @param array<string,mixed> $raw
     * @return array{asOf:string,panel:string,count:string,rows:list<array<string,mixed>>,nextCursor:?string}
     */
    public function list(array $raw): array
    {
        $fields = ['panel' => 'category|place|empty', 'placeId' => '?uuid', 'uncategorized' => '?queryBool']
            + ReportQuery::CUTOFF_SELECTORS;
        $filter = Wire::normalize((object) array_intersect_key($raw, $fields), $fields);
        $unknown = array_diff_key($raw, $filter, ['categoryIds' => true, 'limit' => true, 'cursor' => true]);
        ksort($unknown, SORT_STRING);
        ApiError::require($unknown === [], 'INVALID_FIELD', '/'.array_key_first($unknown));
        ReportQuery::validateCutoffSelectors($filter);
        if (isset($raw['categoryIds'])) {
            $categories = OperatorReportQuery::normalize('stock', [
                'profile' => 'operator', 'categoryIds' => $raw['categoryIds'],
            ], http: true);
            $filter['categoryIds'] = $categories['categoryIds'];
        } else {
            $filter['categoryIds'] = [];
        }
        $filter['uncategorized'] ??= false;
        $paging = Wire::normalize((object) (array_intersect_key($raw, ['limit' => true, 'cursor' => true]) + ['limit' => '50']),
            ['limit' => 'pageLimit', 'cursor' => '?nonempty']);
        $scope = array_filter([
            'profile' => 'operator', 'placeId' => $filter['placeId'],
            'categoryIds' => $filter['categoryIds'] ?: null,
            'uncategorized' => $filter['uncategorized'] ? true : null,
        ], static fn ($value) => $value !== null);
        $query = OperatorReportQuery::normalize('locations', $scope);
        $visibility = new ReportAccess($this->store, $this->access, $this->now);
        $visibility->authorize('locations', $query);
        if ($filter['panel'] === 'category') {
            ApiError::require($this->access->mode('catalog_read') === 'direct', 'NOT_FOUND');
        }

        $cursorFilter = $paging + [
            'panel' => $filter['panel'], 'placeId' => $filter['placeId'],
            'categoryIds' => $filter['categoryIds'], 'uncategorized' => $filter['uncategorized'],
            'asOf' => $filter['asOf'], 'asOfDay' => $filter['asOfDay'],
            '_authRevision' => $this->access->authorizationRevision(),
        ];
        $position = PageCursor::position($this->access, 'operator-dashboard-list', $cursorFilter);
        $cutoff = ReportQuery::cutoff($filter, $this->now);
        if ($position !== null && $filter['asOfDay'] !== null) {
            // A date cursor retains the first page's exact instant, even when the date is today.
            $pinned = array_shift($position);
            ApiError::require(is_string($pinned) && $pinned <= $cutoff, 'INVALID_FIELD', '/cursor');
            $cutoff = $pinned;
        }
        $criteria = $scope + ReportQuery::navigationCutoff($filter, $cutoff);
        $stockQuery = OperatorReportQuery::normalize('locations', $criteria);
        $places = $visibility->places($stockQuery);

        [$distribution, $empty] = $this->stockPanels($stockQuery, $criteria, $places, $cutoff, full: true);
        $allRows = $filter['panel'] === 'empty' ? $empty['rows'] : (array_column($distribution, 'buckets', 'dimension')[$filter['panel']] ?? []);
        $count = count($allRows);
        $key = $filter['panel'] === 'empty'
            ? static fn (array $row): array => [$row['codePath'], $row['placeId']]
            : static fn (array $row): array => [-(int) $row['itemCount'], $row['key'] ?? ''];
        usort($allRows, static fn ($a, $b): int => $key($a) <=> $key($b));
        if ($position !== null) {
            $allRows = array_values(array_filter($allRows, static fn ($row): bool => $key($row) > $position));
        }
        $next = null;
        if (count($allRows) > $paging['limit']) {
            $allRows = array_slice($allRows, 0, $paging['limit']);
            $last = $key($allRows[array_key_last($allRows)]);
            $next = PageCursor::token($this->access, 'operator-dashboard-list', $cursorFilter,
                $filter['asOfDay'] === null ? $last : [$cutoff, ...$last]);
        }

        return ['asOf' => $cutoff, 'panel' => $filter['panel'], 'count' => (string) $count, 'rows' => $allRows, 'nextCursor' => $next];
    }

    /** @param array<string,mixed> $raw
     * @return array{data:array<string,mixed>,recentMovementDisplay:list<array<string,mixed>>}
     */
    private function dashboard(array $raw, bool $forPage): array
    {
        $periodFields = ['from' => '?date', 'through' => '?date', 'movementPeriod' => '?all'];
        $period = Wire::normalize((object) array_intersect_key($raw, $periodFields), $periodFields);
        $allowed = array_diff_key($raw, $period);
        $fields = ['profile' => 'operator', 'placeId' => '?uuid', 'uncategorized' => '?queryBool'] + ReportQuery::CUTOFF_SELECTORS;
        $filter = Wire::normalize((object) array_intersect_key($allowed, $fields), $fields);
        $unknown = array_diff_key($allowed, $filter, ['categoryIds' => true]);
        ksort($unknown, SORT_STRING);
        ApiError::require($unknown === [], 'INVALID_FIELD', '/'.array_key_first($unknown));
        ReportQuery::validateCutoffSelectors($filter);
        $criteria = array_filter(['placeId' => $filter['placeId'], 'uncategorized' => $filter['uncategorized']], static fn ($value) => $value !== null);
        if (isset($raw['categoryIds'])) {
            $categories = OperatorReportQuery::normalize('stock', ['profile' => 'operator', 'categoryIds' => $raw['categoryIds']], http: true);
            $criteria['categoryIds'] = $categories['categoryIds'];
        }
        $all = $period['movementPeriod'] === 'all';
        ApiError::require(! $all || (! isset($period['from']) && ! isset($period['through'])), 'INVALID_FIELD', '/movementPeriod');
        ApiError::require(($period['from'] === null) === ($period['through'] === null), 'INVALID_FIELD',
            $period['from'] === null ? '/from' : '/through');
        if (isset($period['from'], $period['through'])) {
            DateRange::validateBounds($period['from'], $period['through']);
        }

        $base = ['profile' => 'operator'] + $criteria;
        $stockQuery = OperatorReportQuery::normalize('locations', $base);
        $this->visibility->authorize('locations', $stockQuery);
        $cutoff = ReportQuery::cutoff($filter, $this->now);
        $pin = ReportQuery::navigationCutoff($filter, $cutoff);
        $base += $pin;
        $day = Wire::siteDate($cutoff);
        $movementPeriod = $all ? [] : ['from' => $period['from'] ?? ReportQuery::shift($day, -6), 'through' => $period['through'] ?? $day];

        $native = ReportDashboard::read($this->store, $this->access, $filter['placeId'], $cutoff, historical: $pin !== []);
        $places = $this->visibility->places($stockQuery);
        $movement = $movementPeriod + $base;
        $facets = new ReportDocumentFacets('movements');
        [$recent, $recentDisplay] = $this->preview('movements', $movement, $places, $cutoff, $facets, includeMovementDisplay: $forPage);
        $kinds = [];
        foreach (((array) $facets->result())['kinds'] as $kind) {
            $kinds[] = ['kind' => $kind['key'], 'count' => $kind['count'], 'href' => self::link('movements', ['kind' => $kind['key'], 'periodMode' => 'explicit'] + $movement)];
        }
        [$distribution, $empty] = $this->stockPanels($stockQuery, $base, $places, $cutoff);
        [$expiry] = $this->preview('expiry', $base, $places, $cutoff);
        [$loans] = $this->preview('loans', ['state' => 'outstanding'] + $base, $places, $cutoff);
        $restrictions = ReportRestrictions::list($this->store, $this->access, 'locations',
            array_replace($stockQuery, ['asOfDay' => $filter['asOfDay']]), $cutoff, $pin !== [], false);
        $restrictions[] = ['key' => 'movementPeriod', 'label' => '流动日期', 'value' => $all ? '全部时间' : $movementPeriod['from'].' 至 '.$movementPeriod['through']];

        return [
            'data' => $native + ['operator' => [
                'restrictions' => $restrictions, 'distribution' => $distribution, 'emptyPlaces' => $empty,
                'kindCounts' => $kinds, 'recentEvents' => $recent,
                'expiryPreview' => $expiry, 'outstandingPreview' => $loans,
            ]],
            'recentMovementDisplay' => $recentDisplay,
        ];
    }

    /** @param array<string,mixed> $criteria
     * @param  list<string>  $places
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>}
     */
    private function preview(string $view, array $criteria, array $places, string $cutoff, ?ReportDocumentFacets $facets = null, bool $includeMovementDisplay = false): array
    {
        $expiry = $view === 'expiry';
        $query = OperatorReportQuery::normalize($view, $criteria);
        $historical = isset($criteria['asOf']);
        $relation = $expiry
            ? (new ReportStock($this->store, $this->access, $view, $query, $cutoff, $places))->rows()
            : (new ReportDocuments($this->store, $this->access, $this->visibility, $view, $query, $cutoff, $places, $historical))->rows();
        $rows = [];
        $order = match ($view) {
            'expiry' => static fn ($row): array => [$row['cells']['last'], $row['id'][2], $row['id'][0]],
            'loans' => static fn ($row): array => [$row['cells']['dueOn'] ?? '9999-12-32', (int) $row['id']],
            default => static fn ($row): array => [$row['cells']['effectiveAt'], (int) $row['id']],
        };
        foreach ($relation as $row) {
            if ($expiry && $row['cells']['last'] === null) {
                continue;
            }
            $facets?->add($row);
            if (! ($row['_matchesFacet'] ?? true)) {
                continue;
            }
            $rows[] = $row;
            usort($rows, static fn ($a, $b): int => ($order($a) <=> $order($b)) * ($view === 'movements' ? -1 : 1));
            if (count($rows) > 10) {
                array_pop($rows);
            }
        }
        $subjects = array_map(static function ($row): ?array {
            return count($row['itemIds'] ?? []) === 1
                ? ['itemId' => (string) array_key_first($row['itemIds']), 'placeId' => $row['_coverPlace'] ?? null]
                : null;
        }, $rows);
        $covers = ItemCoverBatch::project($this->store, $this->access, $subjects);
        $preview = array_map(static function (int $index, array $row) use ($view, $covers, $criteria, $historical): array {
            $id = $row['id'];
            $cells = $row['cells'];
            [$title, $href] = match ($view) {
                'expiry' => [$cells['itemName'].' · '.$cells['lot'], '/lots/'.$id[2]],
                'loans' => ['借用 '.$id, '/loans/'.$id],
                default => [$cells['kind'].' · '.$id, '/events/'.$id],
            };

            if ($historical) {
                $href = self::link($view, $view === 'expiry' ? ['lotId' => $id[2], 'placeId' => $id[0]] + $criteria
                    : ['recordId' => $id] + ($view === 'movements' ? ['periodMode' => 'explicit'] : []) + $criteria);
            }

            return ['id' => $id, 'title' => $title, 'href' => $href,
                'effectiveAt' => $cells['effectiveAt'] ?? null, 'dueOn' => $cells['dueOn'] ?? null,
                'expiryLast' => $cells['last'] ?? null, 'byUnit' => ReportTotals::quantities($row['byUnit']),
                'thumbnail' => $covers[$index]];
        }, array_keys($rows), $rows);
        $display = [];
        if ($includeMovementDisplay) {
            $itemIds = array_unique(array_column($subjects, 'itemId'));
            $itemNames = $itemIds === [] ? []
                : $this->store->table('item')->whereIn('id', $itemIds)->pluck('name', 'id')->all();
            foreach ($rows as $index => $row) {
                $display[] = [
                    'eventId' => $row['id'], 'kind' => $row['groupKeys']['kind'],
                    'itemCount' => (string) count($row['itemIds'] ?? []),
                    'itemName' => $itemNames[$subjects[$index]['itemId'] ?? ''] ?? null,
                    'thumbnail' => $covers[$index],
                ];
            }
        }

        return [$preview, $display];
    }

    /** @param array<string,mixed> $query
     * @param  array<string,mixed>  $base
     * @param  list<string>  $places
     * @return array{list<array<string,mixed>>,array{count:string,rows:list<array<string,string>>}}
     */
    private function stockPanels(array $query, array $base, array $places, string $cutoff, bool $full = false): array
    {
        $catalog = $this->access->mode('catalog_read') === 'direct';
        $categories = $catalog ? $this->store->table('category')->get(['id', 'parent_id', 'label'])->keyBy('id')->all() : [];
        $placeReader = new OperatorPlaces($this->store, $this->access);
        $totals = ['category' => [], 'place' => []];
        $populated = [];
        $placesRoot = $query['placeId'];
        foreach ((new ReportStock($this->store, $this->access, 'locations', $query, $cutoff, $places))->rows() as $row) {
            $place = $row['id'][0];
            $populated[$place] = true;
            foreach ($this->access->path($place) as $ancestor) {
                if ($this->access->placeVisible($ancestor) && ($this->access->places[$ancestor]->storable
                    || $this->access->places[$ancestor]->kind === 'room')) {
                    ($totals['place'][$ancestor] ??= new ReportTotals('locations'))->add($row);
                }
                if ($ancestor === $placesRoot) {
                    break;
                }
            }
            if ($catalog) {
                $category = $row['groupKeys']['category'] ?? null;
                if ($category === null) {
                    ($totals['category'][''] ??= new ReportTotals('locations'))->add($row);
                }
                while ($category !== null) {
                    ($totals['category'][$category] ??= new ReportTotals('locations'))->add($row);
                    $category = $categories[$category]->parent_id ?? null;
                }
            }
        }
        $distribution = [];
        foreach ($totals as $dimension => $buckets) {
            if ($dimension === 'category' && ! $catalog) {
                continue;
            }
            $rows = [];
            foreach ($buckets as $id => $rollup) {
                $result = $rollup->result();
                $drill = $base;
                if ($dimension === 'place') {
                    $label = $placeReader->codePath($id);
                    $drill['placeId'] = $id;
                } else {
                    $label = $categories[$id]->label ?? '未分类';
                    $drill['uncategorized'] = $id === '';
                    $roots = $base['categoryIds'] ?? [];
                    $descendantRoots = array_values(array_filter($roots, static function ($root) use ($categories, $id): bool {
                        for ($current = $root; $current !== null; $current = $categories[$current]->parent_id ?? null) {
                            if ($current === $id) {
                                return true;
                            }
                        }

                        return false;
                    }));
                    $drill['categoryIds'] = $id === '' ? [] : ($descendantRoots ?: [$id]);
                }
                $rows[] = ['key' => $id === '' ? null : $id, 'label' => $label, 'itemCount' => $result['itemCount'],
                    'quantities' => $result['byUnit'], 'href' => self::link('locations', $drill)];
            }
            usort($rows, static fn ($a, $b): int => [(int) $b['itemCount'], $a['key'] ?? ''] <=> [(int) $a['itemCount'], $b['key'] ?? '']);
            $distribution[] = ['dimension' => $dimension, 'count' => (string) count($rows),
                'allHref' => self::dashboardListLink($dimension, $base),
                'buckets' => $full ? $rows : array_slice($rows, 0, 10)];
        }
        $empty = [];
        foreach ($places as $id) {
            if (! isset($populated[$id]) && $this->access->active($id)) {
                $empty[] = ['placeId' => $id, 'codePath' => $placeReader->codePath($id),
                    'href' => isset($base['asOf']) ? self::link('stock', ['placeId' => $id] + $base) : '/places/'.$id];
            }
        }
        usort($empty, static fn ($a, $b): int => [$a['codePath'], $a['placeId']] <=> [$b['codePath'], $b['placeId']]);

        return [$distribution, ['count' => (string) count($empty), 'allHref' => self::dashboardListLink('empty', $base),
            'rows' => $full ? $empty : array_slice($empty, 0, 10)]];
    }

    /** @param array<string,mixed> $criteria */
    private static function dashboardListLink(string $panel, array $criteria): string
    {
        $query = ['panel' => $panel];
        foreach (['placeId', 'categoryIds', 'uncategorized', 'asOf'] as $key) {
            if (isset($criteria[$key]) && $criteria[$key] !== []) {
                $query[$key] = is_array($criteria[$key]) ? implode(',', $criteria[$key]) : $criteria[$key];
            }
        }

        return '/dashboard/lists?'.http_build_query($query, encoding_type: PHP_QUERY_RFC3986);
    }

    /** @param array<string,mixed> $criteria */
    private static function link(string $view, array $criteria): string
    {
        $query = [];
        foreach ($criteria as $key => $value) {
            if ($value !== null && $value !== []) {
                $query[$key] = is_array($value) ? implode(',', $value) : (is_bool($value) ? ($value ? 'true' : 'false') : $value);
            }
        }

        return '/browse/'.$view.'?'.http_build_query($query, encoding_type: PHP_QUERY_RFC3986);
    }
}
