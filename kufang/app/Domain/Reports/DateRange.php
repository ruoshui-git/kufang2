<?php

namespace App\Domain\Reports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final class DateRange
{
    private const PRESETS = 'all|today|this_week|this_month|this_quarter|last_quarter|this_year|last_year|q1|q2|q3|q4|last_7_days|last_30_days|last_90_days|last_365_days';

    /** @return array{defaultDateRange: array<string, mixed>|null} */
    public static function normalize(mixed $body): array
    {
        $input = Wire::normalize($body, ['defaultDateRange' => ['optional', '?body']]);
        $path = '/defaultDateRange';
        ApiError::require(array_key_exists('defaultDateRange', $input), 'INVALID_FIELD', $path);
        $range = $input['defaultDateRange'];
        if ($range === null) {
            return $input;
        }
        $kind = Wire::normalize($range->kind ?? null, 'preset|rolling|fixed', $path.'/kind');
        $fields = match ($kind) {
            'preset' => ['preset' => self::PRESETS],
            'rolling' => ['days' => 'integer'],
            'fixed' => ['from' => 'date', 'through' => 'date'],
            default => throw new LogicException('Unrecognized validated date range kind.'),
        };
        $range = Wire::normalize($range, ['kind' => 'literal:'.$kind] + $fields, $path);
        if ($kind === 'rolling') {
            ApiError::require($range['days'] >= 1 && $range['days'] <= 366, 'INVALID_FIELD', $path.'/days');
        } elseif ($kind === 'fixed') {
            self::validateBounds($range['from'], $range['through'], $path);
        }

        return ['defaultDateRange' => $range];
    }

    public static function validateBounds(string $from, string $through, string $path = ''): void
    {
        ApiError::require($through >= $from && $through <= ReportQuery::shift($from, 365), 'INVALID_FIELD', $path.'/through');
    }

    /** @param array<string, mixed> $range
     * @return array{from:string,through:string}|array{}
     */
    public static function resolve(array $range, string $today): array
    {
        if ($range['kind'] === 'fixed') {
            return ['from' => $range['from'], 'through' => $range['through']];
        }
        if ($range['kind'] === 'rolling') {
            return self::trailing($today, $range['days']);
        }

        $day = new DateTimeImmutable($today, new DateTimeZone('UTC'));
        $year = (int) $day->format('Y');
        $quarter = intdiv((int) $day->format('n') - 1, 3) + 1;
        $quarterStart = self::quarterStart($year, $quarter);
        $previousQuarter = ReportQuery::shift($quarterStart, -1);
        $previousYear = max(1, $year - 1);

        return match ($range['preset']) {
            'all' => [],
            'today' => ['from' => $today, 'through' => $today],
            'this_week' => self::trailing($today, (int) $day->format('N')),
            'this_month' => ['from' => $day->format('Y-m-01'), 'through' => $today],
            'this_quarter' => ['from' => $quarterStart, 'through' => $today],
            'last_quarter' => $quarter === 1 && $year === 1 ? ['from' => $previousQuarter, 'through' => $previousQuarter] : ['from' => self::quarterStart($quarter === 1 ? $previousYear : $year, $quarter === 1 ? 4 : $quarter - 1), 'through' => $previousQuarter],
            'this_year' => ['from' => $day->format('Y-01-01'), 'through' => $today],
            'last_year' => ['from' => sprintf('%04d-01-01', $previousYear), 'through' => sprintf('%04d-12-31', $previousYear)],
            'q1', 'q2', 'q3', 'q4' => self::fullQuarter($year, (int) $range['preset'][1]),
            'last_7_days' => self::trailing($today, 7),
            'last_30_days' => self::trailing($today, 30),
            'last_90_days' => self::trailing($today, 90),
            'last_365_days' => self::trailing($today, 365),
            default => throw new LogicException('Unrecognized stored date preset.'),
        };
    }

    /** @return array{from:string,through:string} */
    private static function trailing(string $today, int $days): array
    {
        return ['from' => ReportQuery::shift($today, 1 - $days), 'through' => $today];
    }

    private static function quarterStart(int $year, int $quarter): string
    {
        return sprintf('%04d-%02d-01', $year, $quarter * 3 - 2);
    }

    /** @return array{from:string,through:string} */
    private static function fullQuarter(int $year, int $quarter): array
    {
        $end = sprintf('%04d-%02d-01', $year, $quarter * 3);

        return ['from' => self::quarterStart($year, $quarter), 'through' => (new DateTimeImmutable($end))->format('Y-m-t')];
    }
}
