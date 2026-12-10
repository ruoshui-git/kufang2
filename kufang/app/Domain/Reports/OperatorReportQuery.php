<?php

namespace App\Domain\Reports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;

final class OperatorReportQuery
{
    private const ITEM_SETS = [
        'baseUnits' => 'nonempty', 'categoryIds' => 'uuid', 'tracking' => 'none|lot|serial',
    ];

    /** @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function normalize(string $view, array $raw, bool $http = false, string $path = ''): array
    {
        $stock = in_array($view, ReportColumns::STOCK, true);
        $schema = ReportQuery::schema($view);
        $items = $view !== 'activities';
        if ($items) {
            $schema += ['uncategorized' => 'bool', 'itemStatus' => 'active|retired|all'];
            if ($view === 'stock') {
                $schema['stockless'] = 'bool';
            }
        }
        $grain = [
            'locationDetail' => in_array($view, ['locations', 'expiry'], true),
            'lotDetail' => $view === 'expiry' || isset($raw['lotId']),
            'serialDetail' => isset($raw['unitId']),
        ];
        $default = [
            'stockStatus' => 'all', 'expiry' => 'all', 'layout' => 'records', 'state' => 'outstanding', 'due' => 'all',
            'uncategorized' => false, 'itemStatus' => 'all', 'stockless' => false, 'includeArchived' => false,
        ] + $grain;
        $shape = array_replace(array_intersect_key($default, $schema), array_intersect_key($raw, $schema));
        $shape['profile'] = 'operator';
        foreach ($grain as $key => $enabled) {
            $shape[$key] = in_array($shape[$key] ?? $enabled, [true, 'true'], true);
        }
        $groupKeys = ReportColumns::groups($view, $shape);
        $columnKeys = ReportColumns::available($view, $shape);
        $sortKeys = ReportColumns::sorts($view, $shape);
        $units = $raw['baseUnits'] ?? null;
        $singleUnit = ($stock || ($shape['layout'] ?? null) === 'lines') && ($http ? is_string($units) && ! str_contains($units, ',')
            : is_array($units) && count($units) === 1);
        $sortKeys = array_values(array_diff($sortKeys, $singleUnit ? ['remainingDays'] : [...ReportColumns::metrics($view, true), 'remainingDays']));
        $sets = ['placeIds' => 'uuid'] + ($items ? self::ITEM_SETS : []);
        if ($view === 'movements') {
            $sets['kinds'] = ReportColumns::KINDS;
        }
        $lists = [
            'columns' => [implode('|', $columnKeys), 40],
            'groupBy' => [implode('|', $groupKeys), 2],
        ];
        if ($items) {
            $lists['searchFields'] = ['item|lot|place|barcode|serial'.($stock ? '' : '|record'), 12];
        }
        foreach ($sets as $key => $rule) {
            $lists[$key] = [$rule, 20];
        }
        $schema = array_replace($schema, [
            'profile' => 'operator', 'q' => '?text', 'sort' => implode('|', $sortKeys),
            'direction' => 'asc|desc', 'cursor' => '?nonempty', 'limit' => $http ? 'pageLimit' : 'integer',
        ]);
        ksort($raw, SORT_STRING);
        $query = [];
        foreach ($raw as $key => $value) {
            $field = $path.'/'.str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            if ($http) {
                ApiError::require(is_string($value), 'INVALID_FIELD', $field);
                if (($schema[$key] ?? null) === 'bool') {
                    $value = Wire::normalize($value, 'true|false', $field) === 'true';
                } elseif (isset($lists[$key])) {
                    $value = $key === 'groupBy' && $value === '' ? [] : explode(',', $value);
                }
            }
            if (isset($lists[$key])) {
                [$rule, $limit] = $lists[$key];
                $query[$key] = self::list($value, $rule, $limit, $field, $key === 'groupBy', isset($sets[$key]));

                continue;
            }
            ApiError::require(isset($schema[$key]), 'INVALID_FIELD', $field);
            $query[$key] = Wire::normalize($value, $schema[$key], $field);
            if ($key === 'q') {
                $query[$key] = self::search($query[$key], $field);
                ApiError::require($items || $query[$key] === null, 'INVALID_FIELD', $field);
            }
        }

        foreach ($schema as $field => $rule) {
            if (str_starts_with($rule, '?') && ! in_array($field, ['cursor'], true)) {
                $query[$field] ??= null;
            }
        }
        $query += array_intersect_key($default, $schema);
        foreach (['locationDetail' => $view === 'locations', 'lotDetail' => $grain['lotDetail'], 'serialDetail' => $grain['serialDetail']] as $key => $required) {
            ApiError::require(! $stock || ! $required || $query[$key], 'INVALID_FIELD', $path.'/'.$key);
        }
        ApiError::require($query['asOf'] === null || $query['asOfDay'] === null, 'INVALID_FIELD', $path.'/asOfDay');
        ApiError::require(! isset($query['from'], $query['through']) || $query['from'] <= $query['through'], 'INVALID_FIELD', $path.'/through');
        ApiError::require(! isset($query['placeId'], $query['placeIds']), 'INVALID_FIELD', $path.'/placeIds');
        ApiError::require(! isset($query['kind'], $query['kinds']), 'INVALID_FIELD', $path.'/kinds');
        $kinds = $query['kinds'] ?? (isset($query['kind']) ? [$query['kind']] : []);
        ApiError::require(! isset($query['purpose']) || array_diff($kinds, ['issue']) === [], 'INVALID_FIELD', $path.'/purpose');
        ApiError::require(! isset($query['limit']) || ($query['limit'] >= 1 && $query['limit'] <= 200), 'INVALID_FIELD', $path.'/limit');
        ApiError::require(! isset($query['searchFields']) || $query['q'] !== null, 'INVALID_FIELD', $path.'/searchFields');

        if ($query['stockless'] ?? false) {
            $incompatible = ['locationDetail', 'lotDetail', 'serialDetail', 'stockStatus'];
            ApiError::require(array_intersect_key($raw, array_fill_keys($incompatible, true)) === []
                && ! isset($query['lotId']) && ! isset($query['unitId']), 'INVALID_FIELD', $path.'/stockless');
            $query = array_diff_key($query, array_fill_keys($incompatible, true));
        }

        $sort = match ($view) {
            'locations' => 'place',
            'expiry' => 'last',
            'loans', 'movements', 'counts' => 'effectiveAt',
            'activities' => 'from',
            default => 'itemCode',
        };

        return $query + [
            'columns' => ReportColumns::operatorDefaults($view, $shape), 'groupBy' => [],
            'sort' => $sort, 'direction' => in_array($sort, ['effectiveAt', 'from'], true) ? 'desc' : 'asc',
        ];
    }

    public static function search(?string $value, string $path): ?string
    {
        ApiError::require($value === null || mb_strlen($value, 'UTF-8') <= 120, 'INVALID_FIELD', $path);

        return $value !== null && preg_match('/\S/u', $value) === 1 ? $value : null;
    }

    /** @return list<string> */
    private static function list(mixed $value, string $rule, int $limit, string $path, bool $empty, bool $unordered): array
    {
        ApiError::require(is_array($value) && array_is_list($value) && ($empty || $value !== []), 'INVALID_FIELD', $path);
        $seen = [];
        $result = [];
        foreach ($value as $index => $entry) {
            $pointer = $path.'/'.$index;
            ApiError::require($index < $limit, 'INVALID_FIELD', $pointer);
            $entry = Wire::normalize($entry, $rule, $pointer);
            ApiError::require(! isset($seen[$entry]), 'INVALID_FIELD', $pointer);
            $seen[$entry] = true;
            $result[] = $entry;
        }
        if ($unordered) {
            sort($result, SORT_STRING);
        }

        return $result;
    }
}
