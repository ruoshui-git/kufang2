<?php

namespace App\Domain\Stock;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;

final class StockDependencies
{
    public function __construct(private readonly Store $store) {}

    /**
     * @param  list<string>  $items
     * @param  list<string>  $places
     */
    public function requireEmpty(array $items, array $places): void
    {
        $holding = $this->store->table('holding')->where('qty', '>', 0);
        $loans = $this->store->loan()->where('la.remaining', '>', 0);
        if ($items !== []) {
            $holding->whereIn('item_id', $items);
            $loans->whereIn('a.item_id', $items);
        } else {
            $holding->whereIn('place_id', $places);
            $loans->whereIn('source_place_id', $places);
        }
        ApiError::require(! $holding->exists() && ! $loans->exists(), 'REFERENCE_IN_USE');
    }
}
