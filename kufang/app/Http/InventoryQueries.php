<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Approvals\Approvals;
use App\Domain\Catalog\Catalog;
use App\Domain\Counts\Counts;
use App\Domain\Drafts\Drafts;
use App\Domain\Jobs\Worker;
use App\Domain\Loans\LoanQuery;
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
        if ($command === 'GET /scan') {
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
            'GET /loans/{E}' => (new LoanQuery($store, $access, $now))->loan($target['E']),
            'GET /events/{E}' => $inventory->event($target['E']),
            'GET /balances' => $inventory->balances($filter),
            'GET /fefo' => $inventory->browse($filter, 0, null, true),
            'GET /losses' => $inventory->losses($filter['placeId'], $filter['asOf']),
            'GET /holdings' => $inventory->browse(array_diff_key($filter, ['limit' => 0, 'cursor' => 0]), $filter['limit'], $filter['cursor'], false),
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
