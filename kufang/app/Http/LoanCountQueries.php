<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Counts\CountBrowse;
use App\Domain\Counts\Counts;
use App\Domain\Loans\LoanBrowse;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\WriteScope;
use Illuminate\Http\Request;

final class LoanCountQueries
{
    /** @param array<string, string> $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        $query = InventoryQueries::query($request);
        $query['limit'] ??= '50';
        $page = ['limit' => 'pageLimit', 'cursor' => '?text'];
        if ($command === 'GET /loans') {
            $query['status'] ??= 'outstanding';
            $filter = Wire::normalize((object) $query, $page + [
                'status' => 'outstanding|settled|all', 'memberId' => '?uuid', 'placeId' => '?uuid', 'activityId' => '?uuid',
            ]);

            return (new LoanBrowse($store, $access, $now))->page($filter);
        }
        if ($command === 'GET /loans/eligible') {
            $filter = Wire::normalize((object) $query, $page + ['placeId' => '?uuid', 'allocationId' => '?uuid', 'q' => '?query']);

            return (new LoanBrowse($store, $access, $now))->eligible($filter);
        }
        $stock = new CountBrowse($store, $access, $now);
        $filters = ['itemId' => '?uuid', 'lotId' => '?uuid', 'unitId' => '?uuid', 'q' => '?query'];
        if ($command === 'GET /checkout/holdings') {
            $filter = Wire::normalize((object) $query, $page + $filters + ['placeId' => '?uuid']);

            return $stock->checkout($filter);
        }
        ApiError::require($command === 'GET /counts/holdings', 'NOT_FOUND');
        if (isset($query['placeIds']) && is_string($query['placeIds'])) {
            $query['placeIds'] = explode(',', $query['placeIds']);
        }
        $filter = Wire::normalize((object) $query, $page + $filters + [
            'placeIds' => ['set', 'uuid', '', false, 1000], 'placeId' => '?uuid', 'observedAt' => '?instant',
        ]);

        return $stock->holdings($filter);
    }

    /** @return array<string, mixed> */
    public static function loanContext(Store $store, Access $access, string $id, string $now): array
    {
        return (new LoanBrowse($store, $access, $now))->context($id);
    }

    /** @return array<string, mixed> */
    public static function loanFilters(Store $store, Access $access, string $now): array
    {
        return (new LoanBrowse($store, $access, $now))->filters();
    }

    /** @return array<string, mixed> */
    public static function editorOptions(Store $store, Access $access, string $kind, string $now): array
    {
        $operation = match ($kind) {
            'checkout' => 'lend',
            'settlement' => 'settle',
            'count' => 'count',
            default => throw new ApiError('NOT_FOUND'),
        };
        $browse = new CountBrowse($store, $access, $now);
        $places = new Places($store, $access);

        return ['places' => array_map(static fn ($id) => $places->summary($id) + ['selectable' => true],
            $browse->operationPlaces($operation))];
    }

    /** @return array<array-key, mixed> */
    public static function countReview(Store $store, Access $access, string $id, string $now): array
    {
        (new WriteScope($store, $access))->wholeCount($id);

        return (new Counts($store, $access, [], $now))->review($id);
    }

    /** @return array<string, mixed> */
    public static function countContext(Store $store, Access $access, string $id): array
    {
        (new WriteScope($store, $access))->wholeCount($id);

        return (new CountBrowse($store, $access, ''))->context($id);
    }
}
