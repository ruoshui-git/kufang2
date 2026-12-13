<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Audit\EventRecords;
use App\Domain\Drafts\Drafts;
use App\Domain\Places\DisplayPreferences;
use App\Domain\Print\PrintJobs;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Http\Request;

final class M3Records
{
    /** @param array<string, string> $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        return match ($command) {
            'GET /drafts' => (new Drafts($store, $access))->page(self::filter($request)),
            'GET /events' => (new EventRecords($store, $access, $now))->page(self::filter($request, true)),
            'GET /events/{E}/record' => (new EventRecords($store, $access, $now))->read($target['E']),
            'GET /print-jobs/{id}' => (new PrintJobs($store, $access, $now))->status($target['id']),
            'GET /preferences/display' => (new DisplayPreferences($store, $access))->read(),
            'GET /operator/preferences/display', 'GET /operator/preferences/date-range' => self::operatorPreferences($store, $access, $request, $command),
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @return array<string,mixed> */
    private static function operatorPreferences(Store $store, Access $access, Request $request, string $command): array
    {
        Wire::normalize((object) InventoryQueries::query($request), []);

        $preferences = new DisplayPreferences($store, $access);

        return $command === 'GET /operator/preferences/display' ? $preferences->operator() : $preferences->dateRange();
    }

    /** @return array<array-key, mixed> */
    public static function filter(Request $request, bool $events = false): array
    {
        $query = InventoryQueries::query($request) + ['limit' => '50'];
        $schema = ['cursor' => '?text', 'limit' => 'pageLimit'];
        if ($events) {
            $schema += ['placeId' => '?uuid', 'kind' => '?'.EventRecords::KINDS];
        }

        return Wire::normalize((object) $query, $schema);
    }
}
