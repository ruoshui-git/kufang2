<?php

namespace App\Http\M4;

use App\Domain\Places\DisplayPreferences;
use App\Domain\Reports\DateRange;
use App\Domain\Shared\Wire;

final class BrowserReportPeriod
{
    /** @param array<string,mixed> $query
     * @return array{array<string,mixed>,array<string,mixed>|null}
     */
    public static function apply(array $query, string $command, DisplayPreferences $preferences, string $today): array
    {
        $dashboard = $command === 'GET /dashboard';
        if (! $dashboard && (($query['profile'] ?? null) !== 'operator'
            || ! in_array($command, ['GET /browse/movements', 'GET /browse/loans', 'GET /browse/counts', 'GET /browse/activities'], true))) {
            return [$query, null];
        }

        $mode = Wire::normalize($query['periodMode'] ?? null, '?default|explicit', '/periodMode');
        unset($query['periodMode']);
        if ($mode === 'explicit' || isset($query['from']) || isset($query['through'])
            || isset($query['asOf']) || isset($query['asOfDay']) || isset($query['movementPeriod'])) {
            return [$query, null];
        }

        $range = $preferences->dateRange()['defaultDateRange'];
        if ($range !== null) {
            $bounds = DateRange::resolve($range, $today);
            $query += $dashboard && $bounds === [] ? ['movementPeriod' => 'all'] : $bounds;
        }

        return [$query, $range];
    }
}
