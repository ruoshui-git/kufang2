<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Places\Places;
use App\Domain\Shared\Store;

final class ReportPlaceSearch
{
    /**
     * @param  list<string>  $places
     * @return array<string,list<string>> Matching places and the shortest readable ancestor chain needed for each match
     */
    public static function matches(Store $store, Access $access, array $places, string $q, bool $operator): array
    {
        $tree = new Places($store, $access);
        $normalize = $operator ? OperatorPlaces::normalize(...) : mb_strtolower(...);
        $tokens = $operator ? explode(' ', $normalize($q)) : [$normalize($q)];
        $matches = [];
        foreach ($places as $id) {
            $label = $normalize($access->places[$id]->label);
            $ancestors = [];
            $codes = [];
            foreach ($tree->visiblePath($id) as $part) {
                if ($part !== $id) {
                    $ancestors[] = $part;
                }
                array_unshift($codes, $access->places[$part]->code);
                $path = $normalize(implode('/', $codes));
                if (array_all($tokens, static fn (string $token): bool => str_contains($path, $token) || str_contains($label, $token))) {
                    $matches[$id] = $ancestors;
                    break;
                }
            }
        }

        return $matches;
    }
}
