<?php

namespace App\Domain\Reports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use DateTimeImmutable;
use DateTimeZone;

final class ReportQuery
{
    public const CUTOFF_SELECTORS = ['asOf' => '?instant', 'asOfDay' => '?date'];

    private const FIRST_DAY = '0001-01-01';

    private const LAST_DAY = '9999-12-31';

    private const LAST_INSTANT = '9999-12-31T23:59:59.999999Z';

    /** @return array<string,string> */
    public static function schema(string $view): array
    {
        ApiError::require(in_array($view, ReportColumns::VIEWS, true), 'INVALID_FIELD', '/view');
        $common = ['placeId' => '?uuid', 'q' => '?query'] + self::CUTOFF_SELECTORS;
        if ($view !== 'activities') {
            $common += ['itemId' => '?uuid', 'lotId' => '?uuid', 'unitId' => '?uuid'];
        }
        if (in_array($view, ReportColumns::PERIOD, true)) {
            $common += ['from' => '?date', 'through' => '?date'];
        }
        if (in_array($view, ReportColumns::STOCK, true)) {
            $common += ['locationDetail' => 'bool', 'lotDetail' => 'bool', 'serialDetail' => 'bool'];
        }
        if (in_array($view, ['loans', 'movements', 'counts'], true)) {
            $common += ['recordId' => '?event'];
        }
        if (in_array($view, ['loans', 'movements'], true)) {
            $common += ['layout' => 'records|lines', 'activityId' => '?uuid'];
        }

        return $common + match ($view) {
            'stock' => ['stockStatus' => 'all|available|loaned|damaged'],
            'expiry' => ['expiry' => 'all|valid|expired|uncertain|unknown|soon'],
            'loans' => ['state' => 'outstanding|settled|all', 'due' => 'overdue|dated|undated|all', 'memberId' => '?uuid'],
            'movements' => ['kind' => '?'.ReportColumns::KINDS, 'purpose' => '?distribution|dispose|loss'],
            'activities' => ['typeId' => '?uuid', 'includeArchived' => 'bool'],
            default => [],
        };
    }

    /** @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function http(string $view, array $raw): array
    {
        $schema = self::schema($view);
        foreach ($raw as $key => &$value) {
            $pointer = '/'.str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            ApiError::require(is_string($value), 'INVALID_FIELD', $pointer);
            if (($schema[$key] ?? null) === 'bool') {
                ApiError::require(in_array($value, ['true', 'false'], true), 'INVALID_FIELD', $pointer);
                $value = $value === 'true';
            } elseif ($key === 'columns' || $key === 'groupBy') {
                $value = $key === 'groupBy' && $value === '' ? [] : explode(',', $value);
            } elseif ($key === 'limit') {
                $value = Wire::normalize($value, 'pageLimit', $pointer);
            }
        }
        unset($value);

        return self::normalize($view, $raw);
    }

    /** @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function normalize(string $view, array $raw, string $path = ''): array
    {
        $schema = self::schema($view);
        $requiredGrain = [
            'locationDetail' => $view === 'locations',
            'lotDetail' => $view === 'expiry' || isset($raw['lotId']),
            'serialDetail' => isset($raw['unitId']),
        ];
        $defaultSort = match ($view) {
            'locations' => 'place',
            'expiry' => 'last',
            'activities' => 'from',
            'loans', 'movements', 'counts' => 'effectiveAt',
            default => 'itemCode',
        };
        $default = [
            'locationDetail' => $requiredGrain['locationDetail'] || $view === 'expiry',
            'lotDetail' => $requiredGrain['lotDetail'], 'serialDetail' => $requiredGrain['serialDetail'],
            'stockStatus' => 'all', 'expiry' => 'all', 'layout' => 'records', 'state' => 'outstanding',
            'due' => 'all', 'includeArchived' => false,
        ];
        foreach (['columns' => 40, 'groupBy' => 2] as $field => $maximum) {
            if (array_key_exists($field, $raw)) {
                ApiError::require(is_array($raw[$field]) && array_is_list($raw[$field]) && count($raw[$field]) <= $maximum,
                    'INVALID_FIELD', $path.'/'.$field);
            }
        }
        $shape = $schema + [
            'columns' => ['optional', ['list', 'nonempty', 40]],
            'groupBy' => ['list', 'nonempty', 2], 'sort' => 'nonempty', 'direction' => 'asc|desc',
            'limit' => ['optional', 'integer'], 'cursor' => ['optional', '?nonempty'],
        ];
        $query = Wire::normalize((object) ($raw + array_intersect_key($default, $schema) + [
            'groupBy' => [], 'sort' => $defaultSort, 'direction' => in_array($defaultSort, ['effectiveAt', 'from'], true) ? 'desc' : 'asc',
        ]), $shape, $path);
        foreach ($requiredGrain as $key => $required) {
            ApiError::require(! isset($schema[$key]) || ! $required || $query[$key], 'INVALID_FIELD', $path.'/'.$key);
        }
        self::validateCutoffSelectors($query, $path);
        ApiError::require(! isset($query['from'], $query['through']) || $query['from'] <= $query['through'], 'INVALID_FIELD', $path.'/through');
        ApiError::require(! isset($query['purpose'], $query['kind']) || $query['kind'] === 'issue', 'INVALID_FIELD', $path.'/purpose');
        ApiError::require(! isset($query['limit']) || ($query['limit'] >= 1 && $query['limit'] <= 200), 'INVALID_FIELD', $path.'/limit');
        $query['columns'] ??= ReportColumns::defaults($view, $query);
        self::selection($query['columns'], ReportColumns::available($view, $query), $path.'/columns', true);
        self::selection($query['groupBy'], ReportColumns::groups($view, $query), $path.'/groupBy');
        ApiError::require(in_array($query['sort'], ReportColumns::sorts($view, $query), true), 'INVALID_FIELD', $path.'/sort');

        return $query;
    }

    /** @param list<string> $keys
     * @param  list<string>  $available
     */
    private static function selection(array $keys, array $available, string $path, bool $required = false): void
    {
        ApiError::require((! $required || $keys !== []) && array_diff($keys, $available) === []
            && count($keys) === count(array_unique($keys)), 'INVALID_FIELD', $path);
    }

    /** @param array<string,mixed> $query */
    public static function validateCutoffSelectors(array $query, string $path = ''): void
    {
        ApiError::require(! isset($query['asOf'], $query['asOfDay']), 'INVALID_FIELD', $path.'/asOfDay');
    }

    /** @param array<string,mixed> $query
     * @return array{asOf?:string}
     */
    public static function navigationCutoff(array $query, string $cutoff): array
    {
        return isset($query['asOf']) || isset($query['asOfDay']) ? ['asOf' => $cutoff] : [];
    }

    /**
     * With $check false the cutoff is only derived, so a caller can validate the cursor first (CONTRACTS §3 order).
     *
     * @param  array<string,mixed>  $query
     */
    public static function cutoff(array $query, string $now, string $path = '', bool $check = true): string
    {
        $now = Wire::instant($now);
        if ($query['asOf'] !== null) {
            ApiError::require(! $check || $query['asOf'] <= $now, 'INVALID_TIME', $path.'/asOf');

            return $query['asOf'];
        }
        $today = Wire::siteDate($now);
        $day = $query['asOfDay'] ?? $today;
        ApiError::require(! $check || $day <= $today, 'INVALID_TIME', $path.'/asOfDay');

        return $day === $today ? $now : self::end($day);
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function period(string $view, array $query, string $cutoff, string $path = ''): array
    {
        $query = self::periodDefaults($view, $query, $cutoff);
        self::validatePeriod($view, $query, $cutoff, $path);

        return $query;
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function periodDefaults(string $view, array $query, string $cutoff): array
    {
        if ($view === 'reconciliation') {
            $query['through'] ??= Wire::siteDate($cutoff);
            $query['from'] ??= self::shift($query['through'], -29);
        }

        return $query;
    }

    /** @param array<string,mixed> $query */
    public static function validatePeriod(string $view, array $query, string $cutoff, string $path = ''): void
    {
        if ($view === 'reconciliation') {
            ApiError::require($query['from'] <= Wire::siteDate($cutoff), 'INVALID_TIME', $path.'/from');
        }
    }

    public static function start(string $day): string
    {
        return self::utc(self::civil($day));
    }

    public static function end(string $day): string
    {
        if ($day === self::LAST_DAY) {
            return self::LAST_INSTANT;
        }
        $last = self::civil($day)->modify('+1 day')->modify('-1 microsecond');
        $instant = self::utc($last);

        return min($instant, self::LAST_INSTANT);
    }

    public static function shift(string $day, int $days): string
    {
        $result = self::civil($day)->modify(sprintf('%+d days', $days));
        $year = (int) $result->format('Y');

        return match (true) {
            $year < 1 => self::FIRST_DAY,
            $year > 9999 => self::LAST_DAY,
            default => $result->format('Y-m-d'),
        };
    }

    private static function utc(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format(Wire::INSTANT);
    }

    private static function civil(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day, new DateTimeZone('America/New_York'));
    }
}
