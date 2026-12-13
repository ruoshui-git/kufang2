<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Media\ItemCoverBatch;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;

final class ReportBrowse
{
    private const SOURCE_FIELDS = ['placeIds', 'itemIds', 'eventIds', 'activityIds'];

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function normalize(string $view, array $query): array
    {
        return array_key_exists('profile', $query) ? OperatorReportQuery::normalize($view, $query)
            : ReportQuery::normalize($view, $query);
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function httpQuery(string $view, array $query): array
    {
        return array_key_exists('profile', $query) ? OperatorReportQuery::normalize($view, $query, http: true)
            : ReportQuery::http($view, $query);
    }

    /** @param array<string,mixed> $query */
    public static function authorize(Store $store, Access $access, string $view, array $query): void
    {
        (new ReportAccess($store, $access, Wire::instant($store->db->scalar('SELECT transaction_timestamp()'))))->authorize($view, $query);
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function resolvePeriod(string $view, array $query, string $now): array
    {
        $cutoff = ReportQuery::cutoff($query, $now);

        return ReportQuery::period($view, array_replace($query, ['asOf' => $cutoff, 'asOfDay' => null]), $cutoff);
    }

    /**
     * The caller samples the clock and initializes Access inside its repeatable-read snapshot.
     *
     * @param  array<string,mixed>  $query  Typed normalized filters and presentation
     * @param  array<array-key,mixed>|null  $scope  Export leaf intersection and optional frozen document envelope
     * @return array<string,mixed>
     */
    public static function result(Store $store, Access $access, string $view, array $query, string $now, ?array $scope = null, bool $all = false, ?string $spillPath = null, bool $thumbnails = true): array
    {
        $operator = array_key_exists('profile', $query);
        $query = self::normalize($view, $query);
        $historical = $query['asOf'] !== null || $query['asOfDay'] !== null;
        $visibility = new ReportAccess($store, $access, $now, $scope);
        // Export still checks explicit selectors with the ordinary read authorizers.
        ($scope === null ? $visibility : new ReportAccess($store, $access, $now))->authorize($view, $query);
        // Derive the cutoff and period defaults for the cursor digest; the time checks follow cursor validation.
        $cutoff = ReportQuery::cutoff($query, $now, check: false);
        $query = ReportQuery::periodDefaults($view, $query, $cutoff);

        $paging = $query + ['cursor' => null, 'limit' => 50];
        $resource = ($operator ? 'operator-browse:' : 'm4-browse:').$view;
        if ($operator && ! $all) {
            $paging['_authRevision'] = $access->authorizationRevision();
        }
        $cursor = $all ? null : PageCursor::position($access, $resource, $paging);
        if ($query['stockless'] ?? false) {
            ApiError::require($access->mode('catalog_read') === 'direct' && $visibility->places($query) !== [], 'FORBIDDEN');
        }
        ReportQuery::cutoff($query, $now);
        ReportQuery::validatePeriod($view, $query, $cutoff);
        unset($query['limit'], $query['cursor']);
        $sortType = ReportColumns::column($view, $query['sort'])['type'];

        $rowMode = $scope['rowMode'] ?? null;
        $budget = $rowMode === null ? null : new ReportExportBudget;
        $spill = $spillPath === null ? null : new ReportSpill($spillPath,
            static fn (array $a, array $b): int => self::compare($a, $b, $query, $sortType), $scope['textLimit']);
        $relation = self::relation($store, $access, $visibility, $view, $query, $cutoff, $historical, $budget, $rowMode === 'sources');
        $rollup = new ReportTotals($view);
        $prefixes = $operator ? new ReportPrefixes($view) : null;
        $facets = $operator && $rowMode === null ? new ReportDocumentFacets($view) : null;
        $groupTotals = $rows = $sources = [];
        $sourceFields = ($scope['collectItems'] ?? true) ? self::SOURCE_FIELDS : ['placeIds', 'eventIds', 'activityIds'];
        $maximum = $all ? ($scope['maxRows'] ?? 50000) : null;
        $pageSize = $paging['limit'] + 1;
        $order = static fn ($a, $b) => self::compare($a['_position'], $b['_position'], $query, $sortType);
        $count = 0;
        foreach ($relation as $row) {
            $facets?->add($row);
            if (! ($row['_matchesFacet'] ?? true)) {
                continue;
            }
            $count++;
            ApiError::require($maximum === null || $count <= $maximum, 'LIMIT');
            ($scope['observeRow'] ?? null)?->__invoke($row);
            if ($all) {
                foreach ($sourceFields as $field) {
                    foreach ($row[$field] ?? [] as $id => $present) {
                        if (! isset($sources[$field][$id])) {
                            $budget?->charge(96 + strlen((string) $id));
                            $sources[$field][$id] = true;
                        }
                    }
                }
            }
            if ($rowMode === 'sources') {
                continue;
            }
            if ($operator && $scope !== null) {
                foreach (['sourcePlace', 'destinationPlace', 'origin'] as $endpoint) {
                    if (isset($row['cells'][$endpoint])) {
                        $row['cells'][$endpoint] = ReportEndpointsProjection::label($row['cells'][$endpoint]);
                    }
                }
            }
            if ($spill === null) {
                $budget?->project($row, $query['columns'], $query['sort'], $query['groupBy']);
            } else {
                ApiError::require(! ($row['_oversizedText'] ?? false), 'LIMIT');
            }
            $rollup->add($row);
            $sort = $row['cells'][$query['sort']] ?? null;
            if ($sortType === 'quantity') {
                $metrics = reset($row['byUnit']);
                $sort = $metrics === false ? null : Wire::decimal($metrics[$query['sort']]);
            } elseif (isset($row['groupKeys'][$query['sort']]) && in_array($query['sort'], ['kind', 'state', 'dueState', 'expiry'], true)) {
                $sort = $row['groupKeys'][$query['sort']];
            }
            $group = array_map(static fn ($key) => $row['groupKeys'][$key] ?? $row['cells'][$key] ?? null, $query['groupBy']);
            $position = array_map(static fn ($key) => is_array($key) ? Wire::canonical($key) : $key, $group);
            $row['_position'] = [...$position, $sort, ...$row['orderId']];
            $labels = array_map(static fn ($key) => $row['groupLabels'][$key] ?? match ($row['cells'][$key] ?? null) {
                true => '是',
                false => '否',
                null => '未指定',
                default => $row['cells'][$key],
            }, $query['groupBy']);
            if ($prefixes !== null) {
                $depth = count($group);
                foreach ($query['groupBy'] as $index => $key) {
                    if (isset($row['_withheld'][$key])) {
                        $depth = $index;
                        break;
                    }
                }
                $authorizedGroup = array_slice($group, 0, $depth);
                $prefixes->add($row, $authorizedGroup, $labels);
                if ($authorizedGroup !== []) {
                    $row['_operatorGroup'] = $authorizedGroup;
                    $row['_groupLabels'] = array_slice($labels, 0, $depth);
                }
            } elseif ($group !== []) {
                $groupKey = Wire::canonical($group);
                if ($spill !== null) {
                    $row['_groupLabels'] = $labels;
                } else {
                    $groupTotals[$groupKey] ??= [
                        'key' => $group, 'labels' => $labels, 'label' => implode(' / ', $labels),
                        'totals' => new ReportTotals($view),
                    ];
                    $groupTotals[$groupKey]['totals']->add($row);
                }
                $row['_group'] = $groupKey;
            }
            if ($cursor === null || self::compare($row['_position'], $cursor, $query, $sortType) > 0) {
                $projected = self::project($row, $query['columns'], $view, $all || $scope !== null, $rowMode === 'export');
                if ($spill !== null) {
                    $spill->add($projected, $row);

                    continue;
                }
                $projected['_position'] = $row['_position'];
                if ($operator) {
                    $projected['_coverKey'] = count($row['itemIds'] ?? []) === 1
                        ? ['itemId' => array_key_first($row['itemIds']), 'placeId' => $row['_coverPlace'] ?? null]
                        : null;
                }
                if (isset($row['_group'])) {
                    $projected['_group'] = $row['_group'];
                }
                $rows[] = $projected;
                if (! $all && count($rows) === 2 * $pageSize) {
                    usort($rows, $order);
                    $rows = array_slice($rows, 0, $pageSize);
                }
            }
        }
        if ($rowMode === 'sources') {
            return ['query' => $query, 'sources' => self::sources($sources)];
        }
        $totals = $rollup->result();
        $sourceIds = $all ? self::sources($sources) : [];
        unset($rollup, $sources);
        $spill?->finish($view, count($query['groupBy']), $operator);
        usort($rows, $order);
        $next = null;
        if (! $all && count($rows) > $paging['limit']) {
            $rows = array_slice($rows, 0, $paging['limit']);
            $next = PageCursor::token($access, $resource, $paging, end($rows)['_position']);
        }
        $groups = [];
        $operatorPage = $prefixes?->page($rows, count($query['groupBy']));
        $covers = $operator && $thumbnails && ! $all && $scope === null
            ? ItemCoverBatch::project($store, $access, array_column($rows, '_coverKey')) : [];
        $linkedItems = $operator && $historical && ! $all && $scope === null && $rows !== []
            && in_array($view, ReportColumns::STOCK, true) && $access->mode('catalog_read') !== 'direct'
            ? array_fill_keys($access->visibleItems(array_values(array_unique(array_map(static fn ($row) => $row['id'][1], $rows)))), true)
            : [];
        foreach ($rows as $index => &$row) {
            if (isset($row['_group']) && ! isset($groups[$row['_group']])) {
                $group = $groupTotals[$row['_group']];
                $group['totals'] = $group['totals']->result();
                $groups[$row['_group']] = $group;
                unset($groupTotals[$row['_group']]);
            }
            if ($operator && ! $all && $scope === null) {
                if ($linkedItems !== [] && isset($linkedItems[$row['id'][1]])) {
                    [$place, $item] = $row['id'];
                    $row['links'][] = ['label' => '查看物品', 'href' => '/items/'.$item.'?'.http_build_query([
                        'placeId' => $place ?? $query['placeId'], 'asOf' => $cutoff,
                    ])];
                }
                $row['operator'] = ['thumbnail' => $covers[$index] ?? null, 'links' => $row['links']];
            }
            unset($row['_position'], $row['_group'], $row['_coverKey']);
        }
        unset($row);
        $result = [
            'view' => $view, 'query' => $query, 'asOf' => $cutoff,
            'columns' => array_map(static fn ($key) => ReportColumns::column($view, $key), $query['columns']),
            'restrictions' => ReportRestrictions::list($store, $access, $view, $query, $cutoff, $historical, $scope !== null),
            'rows' => $rows,
            'totals' => $totals, 'groups' => $operatorPage['groups'] ?? array_values($groups), 'nextCursor' => $next,
        ];
        if ($operatorPage !== null) {
            $result['operator'] = $operatorPage['operator'];
            $result['operator']['facets'] = $facets?->result() ?? (object) [];
        }
        if ($spill !== null) {
            $result['spill'] = $spill;
        }
        if ($all) {
            $result['sources'] = $sourceIds;
        }

        return $result;
    }

    /** @param array<string,mixed> $query
     * @return iterable<array<string,mixed>>
     */
    private static function relation(Store $store, Access $access, ReportAccess $visibility, string $view, array $query, string $cutoff, bool $historical, ?ReportExportBudget $budget = null, bool $sourcesOnly = false): iterable
    {
        $places = $visibility->places($query);
        $locationMatches = [];
        if ($view === 'locations' && $query['q'] !== null && ! isset($query['profile'])) {
            $locationMatches = ReportPlaceSearch::matches($store, $access, $places, $query['q'], operator: false);
            $places = array_keys($locationMatches);
        }
        if (in_array($view, ReportColumns::STOCK, true)) {
            return (new ReportStock($store, $access, $view, $query, $cutoff, $places, $budget, $sourcesOnly,
                $budget === null ? [] : $locationMatches))->rows();
        }

        return (new ReportDocuments($store, $access, $visibility, $view, $query, $cutoff, $places, $historical, $budget, $sourcesOnly))->rows();
    }

    /**
     * The preview already validated the query. Compare only counts at its resolved cutoff.
     *
     * @param  array<string,mixed>  $query
     * @param  array<string,mixed>  $exportTotals
     */
    public static function exceedsExportScope(Store $store, Access $access, ReportAccess $visibility, ReportAccess $export, string $view, array $query, string $cutoff, array $exportTotals): bool
    {
        $documents = new ReportDocuments($store, $access, $visibility, $view, $query, $cutoff, $visibility->places($query),
            historical: false, countOnly: true);

        return $documents->exceeds($exportTotals, $export);
    }

    /** @param list<int|string|bool|null> $a
     * @param  list<int|string|bool|null>  $b
     * @param  array<string,mixed>  $query
     */
    private static function compare(array $a, array $b, array $query, string $type): int
    {
        $sort = count($query['groupBy']);
        foreach ($a as $index => $left) {
            $right = $b[$index];
            if ($left === $right) {
                continue;
            }
            if ($left === null || $right === null) {
                // The expiry default keeps undated stock after actual dates.
                $nullFirst = $index !== $sort || $query['sort'] !== 'last';

                return ($left === null ? -1 : 1) * ($nullFirst ? 1 : -1);
            }
            $comparison = match (true) {
                $index === $sort && ($type === 'quantity' || $type === 'count' || $query['sort'] === 'recordId') => BigDecimal::of($left)->compareTo($right),
                is_int($left) || is_bool($left) => $left <=> $right,
                default => strcmp($left, $right),
            };
            if ($comparison !== 0) {
                return $index === $sort && $query['direction'] === 'desc' ? -$comparison : $comparison;
            }
        }

        return 0;
    }

    /** @param array<string,mixed> $row
     * @param  list<string>  $columns
     * @return array<string,mixed>
     */
    private static function project(array $row, array $columns, string $view, bool $private, bool $export): array
    {
        $cells = [];
        foreach ($columns as $column) {
            if (! in_array($column, ReportColumns::metrics($view, true), true)) {
                $cells[$column] = $row['cells'][$column] ?? null;

                continue;
            }
            $parts = [];
            $units = $row['byUnit'];
            ksort($units, SORT_STRING);
            foreach ($units as $name => $metrics) {
                $parts[] = ['baseUnit' => (string) $name, 'quantity' => Wire::decimal($metrics[$column])];
            }
            $cells[$column] = count($parts) <= 1 ? ($parts[0]['quantity'] ?? '0') : $parts;
        }
        $result = ['cells' => $cells];
        if (! $export) {
            $result = ['id' => $row['id']] + $result + ['links' => $row['links'] ?? []];
        }
        if (isset($row['_operatorGroup'])) {
            $result['groupKey'] = $row['_operatorGroup'];
        } elseif (isset($row['_group'])) {
            $result['groupKey'] = array_slice($row['_position'], 0, count($row['_position']) - count($row['orderId']) - 1);
        }
        if ($export) {
            $result['baseUnit'] = count($row['byUnit']) === 1 ? (string) array_key_first($row['byUnit']) : null;
        } elseif ($private) {
            $result['source'] = self::sources($row);
            $result['byUnit'] = ReportTotals::quantities($row['byUnit']);
            $result['quantityUnits'] = array_column($result['byUnit'], 'baseUnit');
            $result['groupKey'] ??= [];
        }

        return $result;
    }

    /** @param array<string,mixed> $row
     * @return array<string,list<string>>
     */
    private static function sources(array $row): array
    {
        $sets = [];
        foreach (self::SOURCE_FIELDS as $field) {
            $ids = array_map('strval', array_keys($row[$field] ?? []));
            sort($ids, SORT_STRING);
            $sets[$field] = $ids;
        }

        return $sets;
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function summary(Store $store, Access $access, string $view, array $query, string $now): array
    {
        $query = self::normalize($view, $query);
        $visibility = new ReportAccess($store, $access, $now);
        $visibility->authorize($view, $query);
        $cutoff = ReportQuery::cutoff($query, $now);
        $query = ReportQuery::period($view, $query, $cutoff);
        $totals = new ReportTotals($view);
        foreach (self::relation($store, $access, $visibility, $view, $query, $cutoff, true) as $row) {
            if ($row['_matchesFacet'] ?? true) {
                $totals->add($row);
            }
        }

        return $totals->result();
    }

    /** @return array<string,mixed> */
    public static function expiryDigest(Store $store, Access $access, string $now): array
    {
        $visibility = new ReportAccess($store, $access, $now);
        $places = [];
        $result = [];
        foreach (['expired', 'soon'] as $expiry) {
            $query = self::normalize('expiry', ['expiry' => $expiry]);
            $totals = new ReportTotals('expiry');
            foreach (self::relation($store, $access, $visibility, 'expiry', $query, $now, false) as $row) {
                $totals->add($row);
                $places += $row['placeIds'];
            }
            $result[$expiry] = $totals->result();
        }
        $ids = array_keys($places);
        sort($ids, SORT_STRING);

        return ['places' => $ids] + $result;
    }
}
