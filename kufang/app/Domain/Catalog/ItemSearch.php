<?php

namespace App\Domain\Catalog;

use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;

final class ItemSearch
{
    public static function operator(Store $store, Builder $query, string $needle): void
    {
        $alias = $store->table('item_code as alias')->whereColumn('alias.item_id', 'i.id');
        self::contains($alias, 'alias.code', $needle);
        $query->where(fn (Builder $match) => self::contains($match, 'i.name', $needle)->orWhereExists($alias));
    }

    public static function contains(Builder $query, string $column, string $needle): Builder
    {
        return $query->whereRaw('strpos(casefold('.$column.' COLLATE pg_catalog.pg_unicode_fast), casefold(? COLLATE pg_catalog.pg_unicode_fast)) > 0', [$needle]);
    }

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
