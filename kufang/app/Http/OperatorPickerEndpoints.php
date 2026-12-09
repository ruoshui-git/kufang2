<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Operator\OperatorPicker;
use App\Domain\Shared\Store;
use Illuminate\Http\Request;

final class OperatorPickerEndpoints
{
    public const READS = ['GET /operator/picker'];

    public const WRITES = [];

    public const PAGES = [];

    /**
     * @param  array<string, string>  $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        return (new OperatorPicker($store, $access, $now))->read(InventoryQueries::query($request));
    }
}
