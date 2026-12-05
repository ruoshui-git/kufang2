<?php

namespace App\Domain\Catalog;

use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;

final class ItemSearch
{
    public static function apply(Store $store, Builder $query, string $search): void
    {
        $pattern = '%'.strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%';
        $query->where(function (Builder $match) use ($store, $pattern): void {
            $match->whereRaw('lower(i.name COLLATE "C") LIKE ?', [$pattern])
                ->orWhereExists($store->table('item_code as code')->whereColumn('code.item_id', 'i.id')
                    ->whereRaw('lower(code.code) LIKE ?', [$pattern]));
        });
    }
}
