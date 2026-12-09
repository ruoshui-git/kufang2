<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Catalog\Identifiers;
use App\Domain\Catalog\ItemSearch;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;

final class OperatorStockFacts
{
    private readonly bool $catalog;

    private readonly OperatorPlaces $places;

    /** @var list<string> */
    private array $categoryScope = [];

    /** @var list<string> */
    private array $placeMatches = [];

    /** @param array<string,mixed> $query
     * @param  list<string>  $places
     */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly string $view,
        private readonly array $query,
        array $places,
    ) {
        $this->catalog = $access->mode('catalog_read') === 'direct';
        $this->places = new OperatorPlaces($store, $access);
        $roots = $query['categoryIds'] ?? [];
        if ($roots !== []) {
            $closure = $store->db->select(
                'WITH RECURSIVE children AS (SELECT id FROM kufang.category WHERE id IN ('
                .implode(',', array_fill(0, count($roots), '?')).') UNION '
                .'SELECT c.id FROM kufang.category c JOIN children ON c.parent_id = children.id) SELECT id FROM children',
                $roots,
            );
            $this->categoryScope = array_column($closure, 'id');
        }
        if ($query['q'] !== null && in_array('place', $this->fields(), true)) {
            $needle = OperatorPlaces::normalize($query['q']);
            $this->placeMatches = array_values(array_filter($places, fn ($id) => $this->places->rank($id, $needle) !== null));
        }
    }

    /** @return list<'item'|'place'|'barcode'|'lot'|'serial'> */
    private function fields(): array
    {
        return $this->query['searchFields'] ?? [$this->view === 'locations' ? 'place' : 'item'];
    }

    public function items(Builder $query): void
    {
        if ($this->catalog) {
            $query->leftJoin('category as category', 'category.id', '=', 'i.category_id')
                ->addSelect('category.id as category_id', 'category.label as category_label');
        }
        if (isset($this->query['baseUnits'])) {
            $query->whereIn('i.base_unit', $this->query['baseUnits']);
        }
        if (isset($this->query['tracking'])) {
            $query->whereIn('i.tracking', $this->query['tracking']);
        }
        if ($this->query['itemStatus'] !== 'all') {
            $query->where('i.retired', $this->query['itemStatus'] === 'retired');
        }
        if ($this->categoryScope !== [] || $this->query['uncategorized']) {
            $query->where(function (Builder $category): void {
                $category->whereIn('i.category_id', $this->categoryScope);
                if ($this->catalog && $this->query['uncategorized']) {
                    $category->orWhereNull('i.category_id');
                }
            });
        }
    }

    public function search(Builder $query, bool $stockless = false): void
    {
        $needle = $this->query['q'];
        if ($needle === null) {
            return;
        }
        $query->where(function (Builder $match) use ($needle, $stockless): void {
            $match->whereRaw('false');
            foreach ($this->fields() as $field) {
                match ($field) {
                    'item' => $match->orWhere(fn (Builder $item) => ItemSearch::operator($this->store, $item, $needle)),
                    'place' => $stockless ? null : $match->orWhereIn('k.place_id', $this->placeMatches),
                    'barcode' => $this->barcodes($match, $needle, $stockless),
                    'lot' => $stockless ? null : $match->orWhereExists($this->lot($needle)),
                    'serial' => $stockless ? null : $match->orWhereExists($this->serial($needle)),
                };
            }
        });
    }

    private function lot(string $needle, bool $barcode = false): Builder
    {
        $lot = $this->store->table('lot as matched_lot')->whereColumn('matched_lot.id', 'k.lot_id');
        (new Identifiers($this->store, $this->access))->applyLotVisibility($lot, 'matched_lot.id');
        if ($barcode) {
            $lot->whereExists($this->barcode($needle, 'lot', 'matched_lot.id'));
        } else {
            ItemSearch::contains($lot, 'matched_lot.code', $needle);
        }

        return $lot;
    }

    private function serial(string $needle, bool $barcode = false): Builder
    {
        $unit = $this->store->table('tracked_unit as matched_unit')->whereColumn('matched_unit.id', 'k.tracked_unit_id');
        (new UnitVisibility($this->store, $this->access))->apply($unit, 'matched_unit.id');
        if ($barcode) {
            $unit->whereExists($this->barcode($needle, 'unit', 'matched_unit.id'));
        } else {
            $formerly = $this->store->table('scan_identifier as former')->where('former.kind', 'manufacturer')
                ->where('former.target_kind', 'unit')->where('former.code', $needle)
                ->whereColumn('former.target_id', 'matched_unit.id');
            $unit->where(static fn (Builder $serial) => $serial->where('matched_unit.asset_tag', $needle)
                ->orWhere('matched_unit.manufacturer_serial', $needle)->orWhereExists($formerly));
        }

        return $unit;
    }

    private function barcode(string $needle, string $kind, string $column): Builder
    {
        // As in native scan, a retained identifier still resolves to its actual authorized target.
        return $this->store->table('scan_identifier as scan')->where('scan.kind', 'barcode')->where('scan.code', $needle)
            ->where('scan.target_kind', $kind)->whereColumn('scan.target_id', $column);
    }

    private function barcodes(Builder $query, string $needle, bool $stockless): void
    {
        if ($this->catalog) {
            $query->orWhereExists($this->barcode($needle, 'item', 'i.id'));
        }
        if (! $stockless) {
            $query->orWhereExists($this->lot($needle, true))->orWhereExists($this->serial($needle, true))
                ->orWhereExists($this->barcode($needle, 'place', 'k.place_id'));
        }
    }

    /** @param array<string,mixed> $row */
    public function project(array &$row, ?string $place, ?string $category): void
    {
        $path = $place === null ? null : $this->places->codePath($place);
        $row['cells']['placeCodePath'] = $path;
        $row['cells']['placeLabel'] = $row['cells']['place'];
        if ($this->catalog) {
            $row['groupKeys']['category'] = $category;
        } else {
            $row['_withheld']['category'] = true;
        }
        $row['groupKeys']['placeCodePath'] = $place;
        $row['groupKeys']['placeLabel'] = $place;
    }
}
