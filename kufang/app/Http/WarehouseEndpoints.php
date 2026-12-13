<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Places\Warehouse;
use App\Domain\Shared\Store;
use Illuminate\Http\Request;

final class WarehouseEndpoints
{
    public const READS = ['GET /operator/warehouse'];

    public const WRITES = [];

    public const PAGES = ['/warehouse' => ['warehouse', 'Warehouse', 'GET /operator/warehouse']];

    /** @param array<string,string> $target
     * @return array<string,mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        return (new Warehouse($store, $access, $now))->browse(InventoryQueries::query($request));
    }
}
