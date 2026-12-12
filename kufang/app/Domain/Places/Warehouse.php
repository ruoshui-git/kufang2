<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Commissioning\GoLiveQueries;
use App\Domain\Counts\CountBrowse;
use App\Domain\Reports\OperatorReportQuery;
use App\Domain\Reports\ReportAccess;
use App\Domain\Reports\ReportStock;
use App\Domain\Reports\ReportTotals;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class Warehouse
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /**
     * @param  array<array-key,mixed>  $query
     * @return array<string,mixed>
     */
    public function browse(array $query): array
    {
        $page = (new OperatorPlaces($this->store, $this->access))->browse($query, 'operator-warehouse');
        $asOf = Wire::instant($this->now);
        $structure = new PlaceStructure($this->store, $this->access);
        if ($page['rows'] === []) {
            return ['asOf' => $asOf, 'canCreateRoot' => $structure->canCreateRoot()] + $page;
        }

        $selected = array_fill_keys(array_column($page['rows'], 'id'), true);
        [$own, $subtree] = $this->stock($selected, $asOf);
        $eligibleCounts = array_fill_keys((new CountBrowse($this->store, $this->access, $this->now))->operationPlaces('count'), true);
        $eligibleRooms = array_fill_keys((new GoLiveQueries($this->store, $this->access))->linkIds(), true);
        foreach ($page['rows'] as &$row) {
            $id = $row['id'];
            $row['own'] = self::rollup($own[$id] ?? null);
            $row['subtree'] = self::rollup($subtree[$id] ?? null);
            $canEdit = $structure->canEdit($id);
            $row['actions'] = [
                'stockHref' => self::stockHref($id),
                'countHref' => isset($eligibleCounts[$id]) && ($row['roomPhase'] ?? null) === 'live' ? '/counts/new?placeId='.$id : null,
                'goLiveHref' => isset($eligibleRooms[$id]) ? '/admin/places/rooms/'.$id.'/go-live' : null,
                'canCreateChild' => $canEdit,
                'canEdit' => $canEdit,
                'canRetire' => $structure->canRetire($id),
            ];
        }
        unset($row);

        return ['asOf' => $asOf, 'canCreateRoot' => $structure->canCreateRoot()] + $page;
    }

    public static function stockHref(string $id): string
    {
        return '/browse/locations?profile=operator&placeId='.$id;
    }

    /**
     * @param  array<string,true>  $selected
     * @return array{array<string,ReportTotals>,array<string,ReportTotals>}
     */
    private function stock(array $selected, string $cutoff): array
    {
        $visibility = new ReportAccess($this->store, $this->access, $this->now);
        $query = OperatorReportQuery::normalize('locations', ['profile' => 'operator']);
        // The physical subtree can cross an unreadable edge. Only selected readable ancestors receive totals.
        $places = array_values(array_filter($visibility->places($query), fn (string $id) => array_any($this->access->path($id), static fn (string $ancestor) => isset($selected[$ancestor]))));
        $own = $subtree = [];
        foreach ((new ReportStock($this->store, $this->access, 'locations', $query, $cutoff, $places))->rows() as $stock) {
            $place = $stock['id'][0];
            if (isset($selected[$place])) {
                ($own[$place] ??= new ReportTotals('locations'))->add($stock);
            }
            foreach ($this->access->path($place) as $ancestor) {
                if (isset($selected[$ancestor])) {
                    ($subtree[$ancestor] ??= new ReportTotals('locations'))->add($stock);
                }
            }
        }

        return [$own, $subtree];
    }

    /** @return array<string,mixed> */
    private static function rollup(?ReportTotals $totals): array
    {
        $result = $totals?->result();

        return [
            'itemCount' => $result['itemCount'] ?? '0',
            'byUnit' => array_map(static fn (array $unit) => [
                'baseUnit' => $unit['baseUnit'],
                'quantities' => array_intersect_key($unit['quantities'], ['available' => true, 'damaged' => true, 'loaned' => true, 'total' => true]),
            ], $result['byUnit'] ?? []),
        ];
    }
}
