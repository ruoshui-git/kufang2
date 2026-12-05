<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Approvals\Approvals;
use App\Domain\Catalog\Catalog;
use App\Domain\Catalog\CatalogQueries;
use App\Domain\Catalog\Identifiers;
use App\Domain\Counts\Counts;
use App\Domain\Drafts\Drafts;
use App\Domain\Jobs\Worker;
use App\Domain\Loans\LoanQuery;
use App\Domain\People\Attribution;
use App\Domain\People\People;
use App\Domain\Places\Destinations;
use App\Domain\Places\Places;
use App\Domain\Reports\Reports;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use Illuminate\Http\Request;

final class InventoryQueries
{
    /**
     * @param  array<string, string>  $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        $catalog = new Catalog($store, $access);
        $inventory = new InventoryRead($store, $access, $now);
        $query = '';
        if (in_array($command, ['GET /scan', 'GET /scan/candidates'], true)) {
            $query = Wire::normalize((object) self::query($request), ['code' => 'nonempty'])['code'];
        }
        $filter = in_array($command, ['GET /balances', 'GET /fefo', 'GET /holdings', 'GET /losses'], true)
            ? self::filter($command, $request) : [];

        return match ($command) {
            'GET /session' => $access->session(),
            'GET /drafts/{id}' => (new Drafts($store, $access))->read($target['id']),
            'GET /approvals/{id}' => (new Approvals($store, $access))->read($target['id']),
            'GET /reports/{id}' => (new Reports($store, $access))->report($target['id']),
            'GET /jobs/{E}' => Worker::job($store, $access, $target['E']),
            'GET /counts/{id}' => (new Counts($store, $access, [], $now))->review($target['id']),
            'GET /items/{id}' => $catalog->item($target['id']),
            'GET /places/{id}' => (new Places($store, $access))->place($target['id']),
            'GET /scan' => $catalog->scan($query),
            'GET /scan/candidates' => (new Identifiers($store, $access))->candidates($query),
            'GET /catalog/items/{id}' => (new CatalogQueries($store, $access))->item($target['id']),
            'GET /lots/{id}' => (new CatalogQueries($store, $access))->lot($target['id']),
            'GET /units/tracked/{id}' => (new CatalogQueries($store, $access))->unit($target['id']),
            'GET /units/tracked/{id}/history' => (new CatalogQueries($store, $access))->history($target['id'], self::m2Filter($command, $request), $now),
            'GET /catalog/items', 'GET /catalog/categories', 'GET /catalog/units', 'GET /catalog/unit-categories', 'GET /lots', 'GET /units/tracked' => (new CatalogQueries($store, $access))->browse(basename($command), self::m2Filter($command, $request)),
            'GET /places' => (new Places($store, $access))->browse(self::m2Filter($command, $request)),
            'GET /people/members', 'GET /people/attributions', 'GET /activities/types', 'GET /activities' => (new People($store, $access))->browse($command, self::m2Filter($command, $request)),
            'GET /events/{E}/attribution' => (new Attribution($store, $access))->read($target['E']),
            'GET /preferences/destinations/{kind}' => (new Destinations($store, $access))->read($target['kind']),
            'GET /loans/{E}' => (new LoanQuery($store, $access, $now))->loan($target['E']),
            'GET /events/{E}' => $inventory->event($target['E']),
            'GET /balances' => $inventory->balances($filter),
            'GET /fefo' => $inventory->browse($filter, 0, null, true),
            'GET /losses' => $inventory->losses($filter['placeId'], $filter['asOf']),
            'GET /holdings' => $inventory->browse(array_diff_key($filter, ['limit' => 0, 'cursor' => 0]), $filter['limit'], $filter['cursor'], false),
            'GET /drafts', 'GET /events', 'GET /events/{E}/record', 'GET /print-jobs/{id}',
            'GET /preferences/display' => M3Records::read($store, $access, $command, $target, $request, $now),
            'GET /damage/pending', 'GET /approvals', 'GET /rooms/{id}/go-live-status'
                => MovementQueries::read($store, $access, $command, $target, $request, $now),
            'GET /loans', 'GET /loans/eligible', 'GET /counts/holdings', 'GET /checkout/holdings'
                => LoanCountQueries::read($store, $access, $command, $target, $request, $now),
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @return array<array-key, mixed> */
    public static function pageHoldings(Store $store, Access $access, Request $request, string $now): array
    {
        $query = self::query($request);
        $query['limit'] ??= '50';
        $query['direction'] ??= 'asc';
        $input = Wire::normalize((object) $query, Wire::FILTER + [
            'cursor' => '?text', 'limit' => 'pageLimit', 'sort' => '?itemCode|itemName|qty', 'direction' => 'asc|desc',
        ]);
        $filter = array_intersect_key($input, Wire::FILTER);
        $order = ['sort' => $input['sort'], 'direction' => $input['direction']];

        return (new InventoryRead($store, $access, $now))->browse($filter, $input['limit'], $input['cursor'], false, $order);
    }

    /** @return array<array-key, mixed> */
    public static function query(Request $request): array
    {
        $query = [];
        $raw = (string) $request->server('QUERY_STRING');
        if ($raw === '') {
            return [];
        }
        foreach (explode('&', $raw) as $member) {
            [$name, $value] = array_pad(explode('=', $member, 2), 2, '');
            $key = urldecode($name);
            $query[$key] = array_key_exists($key, $query) ? [] : urldecode($value);
        }

        return $query;
    }

    /** @return array<array-key,mixed> */
    private static function m2Filter(string $command, Request $request): array
    {
        $query = self::query($request);
        $query['limit'] ??= '50';
        $search = ['q' => '?text'];
        $endpointFilter = ['placeIds' => ['nullable', ['set', 'uuid', '', false, 1000]],
            'operation' => '?receipt|issue|transfer|lend|dispose|adjust'];
        if (isset($query['placeIds']) && is_string($query['placeIds'])) {
            $query['placeIds'] = explode(',', $query['placeIds']);
        }
        $fields = match ($command) {
            'GET /catalog/items' => $search + ['categoryId' => '?uuid', 'uncategorized' => '?queryBool', 'includeRetired' => '?queryBool'],
            'GET /catalog/categories' => $search + ['parentId' => '?uuid'],
            'GET /catalog/units', 'GET /catalog/unit-categories', 'GET /activities/types' => $search,
            'GET /places' => $search + ['parentId' => '?uuid', 'includeRetired' => '?queryBool'],
            'GET /people/members' => $search + ['placeId' => '?uuid'],
            'GET /people/attributions' => $search + $endpointFilter + ['role' => '?recorder|handler|witness'],
            'GET /activities' => $search + $endpointFilter + ['from' => '?date', 'through' => '?date', 'includeArchived' => '?queryBool'],
            'GET /lots' => ['code' => '?nonempty', 'itemId' => '?uuid'],
            'GET /units/tracked' => ['q' => '?nonempty', 'itemId' => '?uuid'],
            default => [],
        };
        $result = Wire::normalize((object) $query, $fields + ['limit' => 'pageLimit', 'cursor' => '?text']);
        foreach (['uncategorized', 'includeRetired', 'includeArchived'] as $field) {
            if (array_key_exists($field, $result)) {
                $result[$field] ??= false;
            }
        }
        if (isset($result['from'], $result['through'])) {
            ApiError::require($result['from'] <= $result['through'], 'INVALID_FIELD', '/through');
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    private static function filter(string $command, Request $request): array
    {
        $query = self::query($request);
        $basic = ['placeId' => 'uuid', 'itemId' => 'uuid', 'asOf' => '?instant'];
        if ($command === 'GET /losses') {
            unset($basic['itemId']);
        }
        if ($command !== 'GET /holdings') {
            $filter = Wire::normalize((object) $query, $basic);

            return $filter + array_fill_keys(array_keys(Wire::FILTER), null);
        }
        $query['limit'] ??= '50';

        return Wire::normalize((object) $query, Wire::FILTER + ['cursor' => '?text', 'limit' => 'pageLimit']);
    }
}
