<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Catalog\Identifiers;
use App\Domain\Catalog\ItemSearch;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Database\Query\Builder;
use stdClass;

final class OperatorStockFacts
{
    private readonly bool $catalog;

    private readonly OperatorPlaces $places;

    private readonly bool $documents;

    private readonly bool $tracksSearch;

    /** @var list<string> */
    private array $categoryScope = [];

    /** @var array<string,list<string>> */
    private array $placeMatches = [];

    /** @var array{kind:string,id:string}|null */
    private ?array $barcodeTarget = null;

    /** @var array<string,true> */
    private array $seenRequirements = [];

    /** @param array<string,mixed> $query
     * @param  list<string>  $places
     */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly string $view,
        private readonly array $query,
        array $places,
        private readonly ?ReportExportBudget $budget = null,
    ) {
        $this->catalog = $access->mode('catalog_read') === 'direct';
        $this->places = new OperatorPlaces($store, $access);
        $this->documents = ! in_array($view, ReportColumns::STOCK, true);
        $this->tracksSearch = $budget !== null && $query['q'] !== null
            && array_intersect($this->fields(), ['place', 'barcode', 'lot', 'serial']) !== [];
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
            if ($this->documents) {
                $places = array_values(array_filter(array_keys($access->places), $access->placeVisible(...)));
            }
            $this->placeMatches = ReportPlaceSearch::matches($store, $access, $places, $query['q'], operator: true);
        }
        if ($this->tracksSearch && in_array('barcode', $this->fields(), true)) {
            $target = $store->table('scan_identifier')->where(['kind' => 'barcode', 'code' => $query['q']])
                ->first(['target_kind', 'target_id']);
            if ($target !== null) {
                $this->barcodeTarget = ['kind' => $target->target_kind, 'id' => $target->target_id];
            }
        }
    }

    /** @return list<'item'|'place'|'barcode'|'lot'|'serial'|'record'> */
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
                    'item', 'record' => $this->matchDirect($match, $field, $needle),
                    'place' => $stockless ? null : $this->matchPlace($match),
                    'barcode' => $this->barcodes($match, $needle, $stockless),
                    'lot' => $stockless ? null : $match->orWhereExists($this->lot($needle)),
                    'serial' => $stockless ? null : $match->orWhereExists($this->serial($needle)),
                };
            }
        });
        if ($this->tracksSearch && $this->placeMatches !== [] && $this->view === 'movements') {
            // Use the very same correlated endpoints as the place predicate.
            $matches = null;
            foreach ($this->movementPlaces() as $column => $endpoints) {
                $endpoints->select($column)->whereIn($column, array_keys($this->placeMatches));
                $matches = $matches === null ? $endpoints : $matches->unionAll($endpoints);
            }
            $query->selectRaw('array_to_json(ARRAY('.$matches->toSql().')) AS _matched_paths', $matches->getBindings());
        }
        if ($this->barcodeTarget !== null) {
            $predicate = $this->store->db->query()->selectRaw('1')->whereRaw('false');
            $this->barcodes($predicate, $needle, $stockless);
            $query->selectRaw('EXISTS ('.$predicate->toSql().') AS _matched_barcode', $predicate->getBindings());
        }
        if ($this->tracksSearch) {
            $direct = $this->store->db->query()->selectRaw('1')->whereRaw('false');
            foreach (array_intersect($this->fields(), ['item', 'record']) as $field) {
                $this->matchDirect($direct, $field, $needle);
            }
            $query->selectRaw('EXISTS ('.$direct->toSql().') AS _matched_direct', $direct->getBindings());
            if (in_array('lot', $this->fields(), true)) {
                $stockless ? $query->selectRaw('NULL::uuid AS _matched_lot')
                    : $query->selectSub($this->lot($needle)->select('matched_lot.id'), '_matched_lot');
            }
            if (in_array('serial', $this->fields(), true)) {
                $stockless ? $query->selectRaw('NULL::uuid AS _matched_unit')
                    : $query->selectSub($this->serial($needle)->select('matched_unit.id'), '_matched_unit');
            }
        }
    }

    private function matchDirect(Builder $query, string $field, string $needle): Builder
    {
        return $query->orWhere(function (Builder $match) use ($field, $needle): void {
            if ($field === 'item') {
                ItemSearch::operator($this->store, $match, $needle);
            } else {
                ItemSearch::contains($match, ($this->view === 'counts' ? 'c.event_id' : 'k.event_id').'::text', $needle);
            }
        });
    }

    public function visibleLots(): Builder
    {
        $lot = $this->store->table('lot as authorized_lot')->select('authorized_lot.id', 'authorized_lot.code');
        (new Identifiers($this->store, $this->access))->applyLotVisibility($lot, 'authorized_lot.id');

        return $lot;
    }

    private function matchPlace(Builder $match, ?string $barcode = null): void
    {
        if ($this->view !== 'movements') {
            $column = $this->view === 'loans' ? 'la.source_place_id' : 'k.place_id';
            if ($barcode === null) {
                $match->orWhereIn($column, array_keys($this->placeMatches));
            } else {
                $match->orWhereExists($this->barcode($barcode, 'place', $column));
            }

            return;
        }
        foreach ($this->movementPlaces() as $column => $endpoints) {
            if ($barcode === null) {
                $endpoints->whereIn($column, array_keys($this->placeMatches));
            } else {
                $endpoints->whereExists($this->barcode($barcode, 'place', $column));
            }
            $match->orWhereExists($endpoints);
        }
    }

    /** @return array<string,Builder> */
    private function movementPlaces(): array
    {
        $physical = $this->store->table('stock_delta as leg')->join('holding as h', 'h.id', '=', 'leg.holding_id');
        $origins = $this->store->table('loan_delta as leg')->join('loan_allocation as origin', 'origin.id', '=', 'leg.loan_allocation_id');
        foreach ([$physical, $origins] as $endpoints) {
            foreach (['event_id', 'line_no', 'allocation_no'] as $coordinate) {
                $endpoints->whereColumn('leg.'.$coordinate, 'k.'.$coordinate);
            }
        }
        $recovery = $this->store->table('event as movement')->join('custody_recovery as recovery',
            static fn ($join) => $join->on('recovery.event_id', 'movement.id')->orOn('recovery.event_id', 'movement.original_id'))
            ->whereColumn('movement.id', 'k.event_id')->whereColumn('recovery.tracked_unit_id', 'k.tracked_unit_id');

        return ['h.place_id' => $physical, 'origin.source_place_id' => $origins, 'recovery.origin_id' => $recovery];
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
            $formerly = $this->store->table('scan_identifier as former')->selectRaw('1')->where('former.kind', 'manufacturer')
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
        return $this->store->table('scan_identifier as scan')->selectRaw('1')->where('scan.kind', 'barcode')->where('scan.code', $needle)
            ->where('scan.target_kind', $kind)->whereColumn('scan.target_id', $column);
    }

    private function barcodes(Builder $query, string $needle, bool $stockless): void
    {
        if ($this->catalog) {
            $query->orWhereExists($this->barcode($needle, 'item', 'i.id'));
        }
        if (! $stockless) {
            $query->orWhereExists($this->lot($needle, true))->orWhereExists($this->serial($needle, true));
            $this->matchPlace($query, $needle);
        }
    }

    /** @param array<string,mixed> $row */
    public function retainSearch(array &$row, stdClass $entry): void
    {
        if ($this->budget === null) {
            return;
        }
        if (isset($entry->lot_code) && (($this->query['lotDetail'] ?? false)
            || in_array('lot', [...$this->query['columns'], ...$this->query['groupBy'], $this->query['sort']], true))) {
            $row['_projectedLots'][$entry->lot_id] = true;
        }
        if (($this->query['serialDetail'] ?? false) && isset($entry->tracked_unit_id)) {
            $row['_projectedUnits'][$entry->tracked_unit_id] = true;
        }
        if (! $this->tracksSearch || $entry->_matched_direct) {
            return;
        }
        // Every contribution to the exported row needs one visible admitting target.
        $matches = [];
        if ($this->placeMatches !== []) {
            $matched = $this->view === 'movements'
                ? json_decode($entry->_matched_paths ?? '[]', true, flags: JSON_THROW_ON_ERROR)
                : [$entry->place_id ?? $entry->source_place_id ?? ''];
            foreach ($matched as $place) {
                if (isset($this->placeMatches[$place])) {
                    $matches['path:'.$place] = ['kind' => 'place', 'id' => $place, 'ancestors' => $this->placeMatches[$place]];
                }
            }
        }
        if (($entry->_matched_barcode ?? false) && $this->barcodeTarget !== null) {
            $matches[$this->barcodeTarget['kind'].':'.$this->barcodeTarget['id']] = $this->barcodeTarget;
        }
        if (isset($entry->_matched_lot)) {
            $matches['lot:'.$entry->_matched_lot] = ['kind' => 'lot', 'id' => $entry->_matched_lot];
        }
        if (isset($entry->_matched_unit)) {
            $matches['unit:'.$entry->_matched_unit] = ['kind' => 'unit', 'id' => $entry->_matched_unit];
        }
        ksort($matches, SORT_STRING);
        $alternatives = array_values($matches);
        $key = Wire::canonical($alternatives);
        if (! isset($this->seenRequirements[$key])) {
            $this->budget->charge(192 + strlen($key) + 128 * count($alternatives));
            $this->seenRequirements[$key] = true;
        }
        $row['_searchRequirements'][$key] = $alternatives;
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

    /** @param array<string,mixed> $row */
    public function projectCounts(array &$row): void
    {
        $places = $row['_positivePlaces'];
        $row['cells']['locationCount'] = (string) count($places);
        $row['_pathPlace'] = count($places) === 1 ? array_key_first($places) : null;
        $row['cells']['placeCodePath'] = $row['_pathPlace'] === null ? null : $this->places->codePath($row['_pathPlace']);
        $row['cells']['lotCount'] = $row['_tracking'] === 'none' ? null : (string) count($row['_positiveLots']);
        unset($row['_positivePlaces'], $row['_positiveLots'], $row['_tracking']);
    }
}
