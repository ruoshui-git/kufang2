<?php

namespace App\Domain\Reports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;

final class OperatorReportQuery
{
    private const STOCK_SETS = [
        'baseUnits' => 'nonempty', 'categoryIds' => 'uuid', 'placeIds' => 'uuid', 'tracking' => 'none|lot|serial',
    ];

    /** @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function normalize(string $view, array $raw, bool $http = false, string $path = ''): array
    {
        $stock = in_array($view, ReportColumns::STOCK, true);
        // Until the document lenses migrate, line reads expose the existing M4 relation with page covers.
        ApiError::require($stock || in_array($view, ['movements', 'loans'], true), 'INVALID_FIELD', $path.'/profile');
        $schema = ReportQuery::schema($view);
        if ($stock) {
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
            'uncategorized' => false, 'itemStatus' => 'all', 'stockless' => false,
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
        $singleUnit = $stock && ($http ? is_string($units) && ! str_contains($units, ',')
            : is_array($units) && count($units) === 1);
        $sortKeys = array_values(array_diff($sortKeys, $singleUnit ? ['remainingDays'] : [...ReportColumns::metrics($view), 'remainingDays']));
        $sets = $stock ? self::STOCK_SETS : [];
        $lists = [
            'columns' => [implode('|', $columnKeys), 40],
            'groupBy' => [implode('|', $groupKeys), 2],
        ];
        if ($stock) {
            $lists['searchFields'] = ['item|lot|place|barcode|serial', 12];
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
        ApiError::require(! isset($query['purpose'], $query['kind']) || $query['kind'] === 'issue', 'INVALID_FIELD', $path.'/purpose');
        ApiError::require(! isset($query['limit']) || ($query['limit'] >= 1 && $query['limit'] <= 200), 'INVALID_FIELD', $path.'/limit');
        $query['q'] = self::search($query['q'], $path.'/q');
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
            'loans', 'movements' => 'effectiveAt',
            default => 'itemCode',
        };

        return $query + [
            'columns' => ReportColumns::operatorDefaults($view, $shape), 'groupBy' => [],
            'sort' => $sort, 'direction' => $sort === 'effectiveAt' ? 'desc' : 'asc',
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
