<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Drafts\Drafts;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Http\Request;

final class WorkflowEndpoints
{
    public const READS = ['GET /operator/drafts'];

    public const WRITES = [];

    public const PAGES = ['/drafts' => ['drafts.index', 'DraftList', 'GET /operator/drafts']];

    /**
     * @param  array<string, string>  $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        $filter = Wire::normalize((object) (InventoryQueries::query($request) + ['limit' => '50']), [
            'kind' => '?'.Drafts::KINDS, 'status' => '?draft|posted', 'q' => '?query',
            'limit' => 'pageLimit', 'cursor' => '?text',
        ]);

        return (new Drafts($store, $access))->page($filter, operator: true);
    }
}
