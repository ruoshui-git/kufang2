<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Drafts\Drafts;
use App\Domain\Reports\EligibleSelection;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Http\Request;

final class WorkflowEndpoints
{
    public const READS = ['GET /operator/drafts', 'GET /operator/eligible-selection'];

    public const WRITES = [];

    public const PAGES = ['/drafts' => ['drafts.index', 'DraftList', 'GET /operator/drafts']];

    /**
     * @param  array<string, string>  $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        if ($command === 'GET /operator/eligible-selection') {
            ApiError::require(strlen((string) $request->server('QUERY_STRING')) <= EligibleSelection::QUERY_BYTES, 'LIMIT');

            return (new EligibleSelection($store, $access, $now))->read(InventoryQueries::query($request));
        }
        $filter = Wire::normalize((object) (InventoryQueries::query($request) + ['limit' => '50']), [
            'kind' => '?'.Drafts::KINDS, 'status' => '?draft|posted', 'q' => '?query',
            'limit' => 'pageLimit', 'cursor' => '?text',
        ]);

        return (new Drafts($store, $access))->page($filter, operator: true);
    }
}
