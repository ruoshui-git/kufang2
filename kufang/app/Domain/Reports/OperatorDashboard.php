<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Media\ItemCoverBatch;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Shared\ApiError;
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
     * @return array{data:array<string,mixed>,recentMovementDisplay:list<array<string,mixed>>}
     */
    private function dashboard(array $raw, bool $forPage): array
    {
        $period = Wire::normalize((object) array_intersect_key($raw, ['from' => true, 'through' => true]),
            ['from' => '?date', 'through' => '?date']);
        $allowed = array_diff_key($raw, $period);
        $filter = Wire::normalize((object) array_intersect_key($allowed, ['profile' => true, 'placeId' => true, 'uncategorized' => true]),
            ['profile' => 'operator', 'placeId' => '?uuid', 'uncategorized' => '?queryBool']);
        $unknown = array_diff_key($allowed, $filter, ['categoryIds' => true]);
        ksort($unknown, SORT_STRING);
        ApiError::require($unknown === [], 'INVALID_FIELD', '/'.array_key_first($unknown));
        $criteria = array_filter(['placeId' => $filter['placeId'], 'uncategorized' => $filter['uncategorized']], static fn ($value) => $value !== null);
        if (isset($raw['categoryIds'])) {
            $categories = OperatorReportQuery::normalize('stock', ['profile' => 'operator', 'categoryIds' => $raw['categoryIds']], http: true);
            $criteria['categoryIds'] = $categories['categoryIds'];
        }
        $today = Wire::siteDate($this->now);
        ApiError::require(($period['from'] === null) === ($period['through'] === null), 'INVALID_FIELD',
            $period['from'] === null ? '/from' : '/through');
        $from = $period['from'] ?? ReportQuery::shift($today, -6);
        $through = $period['through'] ?? $today;
        ApiError::require($through >= $from && $through <= ReportQuery::shift($from, 365), 'INVALID_FIELD', '/through');

        $base = ['profile' => 'operator', 'asOf' => $this->now] + $criteria;
        $stockQuery = OperatorReportQuery::normalize('locations', $base);
        $this->visibility->authorize('locations', $stockQuery);
        ApiError::require($through <= $today, 'INVALID_TIME', '/through');

        $native = ReportDashboard::read($this->store, $this->access, $filter['placeId'], $this->now);
        $places = $this->visibility->places($stockQuery);
        $movement = OperatorReportQuery::normalize('movements', ['from' => $from, 'through' => $through] + $base);
        $facets = new ReportDocumentFacets('movements');
        [$recent, $recentDisplay] = $this->preview('movements', $movement, $places, $facets, includeMovementDisplay: $forPage);
        $kinds = [];
        foreach (((array) $facets->result())['kinds'] as $kind) {
            $kinds[] = ['kind' => $kind['key'], 'count' => $kind['count'], 'href' => self::link('movements',
                ['kind' => $kind['key'], 'from' => $from, 'through' => $through] + $base)];
        }
        [$distribution, $empty] = $this->stockPanels($stockQuery, $base, $places);
        [$expiry] = $this->preview('expiry', OperatorReportQuery::normalize('expiry', $base), $places);
        [$loans] = $this->preview('loans', OperatorReportQuery::normalize('loans', ['state' => 'outstanding'] + $base), $places);
        $restrictions = ReportRestrictions::list($this->store, $this->access, 'locations', $stockQuery, $this->now, false, false);
        $restrictions[] = ['key' => 'movementPeriod', 'label' => '流动日期', 'value' => $from.' 至 '.$through];

        return [
            'data' => $native + ['operator' => [
                'restrictions' => $restrictions, 'distribution' => $distribution, 'emptyPlaces' => $empty,
                'kindCounts' => $kinds, 'recentEvents' => $recent,
                'expiryPreview' => $expiry, 'outstandingPreview' => $loans,
            ]],
            'recentMovementDisplay' => $recentDisplay,
        ];
    }

    /** @param array<string,mixed> $query
     * @param  list<string>  $places
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>}
     */
    private function preview(string $view, array $query, array $places, ?ReportDocumentFacets $facets = null, bool $includeMovementDisplay = false): array
    {
        $expiry = $view === 'expiry';
        $relation = $expiry
            ? (new ReportStock($this->store, $this->access, $view, $query, $this->now, $places))->rows()
            : (new ReportDocuments($this->store, $this->access, $this->visibility, $view, $query, $this->now, $places, false))->rows();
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
        $preview = array_map(static function (int $index, array $row) use ($view, $covers): array {
            $id = $row['id'];
            $cells = $row['cells'];
            [$title, $href] = match ($view) {
                'expiry' => [$cells['itemName'].' · '.$cells['lot'], '/lots/'.$id[2]],
                'loans' => ['借用 '.$id, '/loans/'.$id],
                default => [$cells['kind'].' · '.$id, '/events/'.$id],
            };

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
    private function stockPanels(array $query, array $base, array $places): array
    {
        $catalog = $this->access->mode('catalog_read') === 'direct';
        $categories = $catalog ? $this->store->table('category')->get(['id', 'parent_id', 'label'])->keyBy('id')->all() : [];
        $placeReader = new OperatorPlaces($this->store, $this->access);
        $totals = ['category' => [], 'place' => []];
        $populated = [];
        $placesRoot = $query['placeId'];
        foreach ((new ReportStock($this->store, $this->access, 'locations', $query, $this->now, $places))->rows() as $row) {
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
            $distribution[] = ['dimension' => $dimension, 'buckets' => array_slice($rows, 0, 10)];
        }
        $empty = [];
        foreach ($places as $id) {
            if (! isset($populated[$id]) && $this->access->active($id)) {
                $empty[] = ['placeId' => $id, 'codePath' => $placeReader->codePath($id), 'href' => '/places/'.$id];
            }
        }
        usort($empty, static fn ($a, $b): int => [$a['codePath'], $a['placeId']] <=> [$b['codePath'], $b['placeId']]);

        return [$distribution, ['count' => (string) count($empty), 'rows' => array_slice($empty, 0, 10)]];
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
