<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Reports\ReportColumns;
use App\Domain\Shared\Store;

final class ExportReadDependencies
{
    private const ENDPOINT_COLUMNS = ['sourcePlace', 'destinationPlace', 'origin'];

    private readonly Places $places;

    /** @var list<string> */
    private readonly array $endpointColumns;

    private readonly bool $placeCodePath;

    private readonly bool $catalogRead;

    private readonly bool $projectsLots;

    private readonly bool $projectsUnits;

    /** @var array<string,list<array{kind:string,id:string,ancestors?:list<string>}>> */
    private array $searchRequirements = [];

    /** @var array<string,true> */
    private array $readPlaces = [];

    /** @var array<string,true> */
    private array $recordedPaths = [];

    /** @var array<string,true> */
    private array $projectedLots = [];

    /** @var array<string,true> */
    private array $projectedUnits = [];

    /** @param array<string,mixed> $query */
    public function __construct(Store $store, Access $access, string $view, array $query)
    {
        $this->places = new Places($store, $access);
        $fields = self::projectionFields($query);
        $this->endpointColumns = array_values(array_intersect(self::ENDPOINT_COLUMNS, $fields));
        $this->placeCodePath = in_array('placeCodePath', $fields, true);
        $trace = self::currentTraceFields($view, $query);
        $this->projectsLots = $trace['lots'];
        $this->projectsUnits = $trace['units'];
        $this->catalogRead = $access->mode('catalog_read') === 'direct' && (isset($query['categoryIds']) || ($query['stockless'] ?? false)
            || ($query['uncategorized'] ?? false) || in_array('category', $fields, true));
    }

    /** @param array<string,mixed> $query */
    public static function needsProjectionEvidence(array $query): bool
    {
        return array_intersect([...self::ENDPOINT_COLUMNS, 'placeCodePath'], self::projectionFields($query)) !== [];
    }

    /** @param array<string,mixed> $query */
    public static function needsTraceProjection(string $view, array $query): bool
    {
        return in_array(true, self::currentTraceFields($view, $query), true);
    }

    /**
     * @param  array<string,mixed>  $query
     * @return array{lots:bool,units:bool}
     */
    public static function currentTraceFields(string $view, array $query): array
    {
        $stock = in_array($view, ReportColumns::STOCK, true);
        $operatorLines = ($query['profile'] ?? null) === 'operator' && in_array($view, ['movements', 'loans'], true);

        // Whole-event authorization covers native document lots and document serials.
        return [
            'lots' => ($stock || $operatorLines) && self::projectsTrace($query, 'lot', 'lotDetail'),
            'units' => $stock && self::projectsTrace($query, 'serial', 'serialDetail'),
        ];
    }

    /** @param array<string,mixed> $query */
    private static function projectsTrace(array $query, string $column, string $dimension): bool
    {
        return ($query[$dimension] ?? false) || in_array($column, self::projectionFields($query), true);
    }

    /** @param array<string,mixed> $query */
    public static function needsSearchEvidence(string $view, array $query): bool
    {
        return isset($query['q']) && (($query['profile'] ?? null) === 'operator'
            ? array_intersect(['place', 'barcode'], $query['searchFields'] ?? [$view === 'locations' ? 'place' : 'item']) !== []
            : $view === 'locations');
    }

    /** @param array<string,mixed> $query */
    public static function needsTraceEvidence(array $query): bool
    {
        return ($query['profile'] ?? null) === 'operator' && isset($query['q'])
            && array_intersect(['lot', 'serial'], $query['searchFields'] ?? []) !== [];
    }

    /** @param array<string,mixed> $query */
    public static function tracksSearchRequirements(string $view, array $query): bool
    {
        return ($query['profile'] ?? null) === 'operator'
            && (self::needsSearchEvidence($view, $query) || self::needsTraceEvidence($query));
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    private static function projectionFields(array $query): array
    {
        return [...$query['columns'], ...$query['groupBy'], $query['sort']];
    }

    /** @param array<string,mixed> $row */
    public function observe(array $row): void
    {
        $this->searchRequirements += $row['_searchRequirements'] ?? [];
        $this->readPlaces += $row['_searchReadPlaces'] ?? [];
        if ($this->projectsLots && isset($row['_projectedTrace']['lot'])) {
            $this->projectedLots[$row['_projectedTrace']['lot']] = true;
        }
        if ($this->projectsUnits && isset($row['_projectedTrace']['unit'])) {
            $this->projectedUnits[$row['_projectedTrace']['unit']] = true;
        }
        foreach ($this->endpointColumns as $column) {
            foreach ($row['cells'][$column] ?? [] as $endpoint) {
                if ($endpoint['placeId'] !== null) {
                    $this->recordPath($endpoint['placeId']);
                }
            }
        }
        if ($this->placeCodePath && isset($row['cells']['placeCodePath'])) {
            $place = $row['_pathPlace'] ?? $row['groupKeys']['placeCodePath'] ?? $row['_coverPlace'] ?? null;
            if ($place !== null) {
                $this->recordPath($place);
            }
        }
    }

    private function recordPath(string $place): void
    {
        if (isset($this->recordedPaths[$place])) {
            return;
        }
        $this->recordedPaths[$place] = true;
        // Report authority applies to the source. The path can also use read-only ancestors.
        foreach (array_slice($this->places->visiblePath($place), 1) as $ancestor) {
            $this->readPlaces[$ancestor] = true;
        }
    }

    public function catalogRead(): bool
    {
        return $this->catalogRead;
    }

    /** @return list<list<array{kind:string,id:string,ancestors?:list<string>}>> */
    public function searchRequirements(): array
    {
        return array_values($this->searchRequirements);
    }

    /** @return list<string> */
    public function readPlaces(): array
    {
        $places = array_keys($this->readPlaces);
        sort($places, SORT_STRING);

        return $places;
    }

    /** @return array{lots:list<string>,units:list<string>} */
    public function traceProjection(): array
    {
        return ['lots' => array_keys($this->projectedLots), 'units' => array_keys($this->projectedUnits)];
    }
}
