<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Places\Places;
use App\Domain\Shared\Store;

final class OperatorExportDependencies
{
    private const ENDPOINT_COLUMNS = ['sourcePlace', 'destinationPlace', 'origin'];

    private readonly Places $places;

    private readonly OperatorPlaces $operatorPlaces;

    /** @var list<string> */
    private readonly array $endpointColumns;

    private readonly bool $placeCodePath;

    private readonly ?string $placeNeedle;

    private readonly ?string $barcodeItem;

    private bool $catalogRead;

    /** @var array<string,true> */
    private array $readPlaces = [];

    /** @var array<string,true> */
    private array $recordedPaths = [];

    /** @var array<string,bool> */
    private array $matchedPaths = [];

    /** @param array<string,mixed> $query */
    public function __construct(Store $store, private readonly Access $access, string $view, array $query)
    {
        $this->places = new Places($store, $access);
        $this->operatorPlaces = new OperatorPlaces($store, $access);
        $fields = self::projectionFields($query);
        $this->endpointColumns = array_values(array_intersect(self::ENDPOINT_COLUMNS, $fields));
        $this->placeCodePath = in_array('placeCodePath', $fields, true);
        $search = self::searchFields($view, $query);
        $needle = $query['q'] ?? null;
        $this->placeNeedle = $needle !== null && in_array('place', $search, true) && ! ($query['stockless'] ?? false)
            ? OperatorPlaces::normalize($needle) : null;
        $catalog = $access->mode('catalog_read') === 'direct';
        $this->catalogRead = $catalog && (isset($query['categoryIds']) || ($query['stockless'] ?? false)
            || ($query['uncategorized'] ?? false) || in_array('category', $fields, true));
        $this->barcodeItem = $catalog && ! $this->catalogRead && $needle !== null && in_array('barcode', $search, true)
            ? $store->table('scan_identifier')->where(['kind' => 'barcode', 'code' => $needle, 'target_kind' => 'item'])->value('target_id')
            : null;
    }

    /** @param array<string,mixed> $query */
    public static function needsRetainedEvidence(string $view, array $query): bool
    {
        return array_intersect([...self::ENDPOINT_COLUMNS, 'placeCodePath'], self::projectionFields($query)) !== []
            || (isset($query['q']) && array_intersect(['place', 'barcode'], self::searchFields($view, $query)) !== []);
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    private static function projectionFields(array $query): array
    {
        return [...$query['columns'], ...$query['groupBy'], $query['sort']];
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    private static function searchFields(string $view, array $query): array
    {
        return $query['searchFields'] ?? [$view === 'locations' ? 'place' : 'item'];
    }

    /** @param array<string,mixed> $row */
    public function observe(array $row): void
    {
        if ($this->barcodeItem !== null && isset($row['itemIds'][$this->barcodeItem])) {
            $this->catalogRead = true;
        }
        foreach ($this->endpointColumns as $column) {
            foreach ($row['cells'][$column] ?? [] as $endpoint) {
                if ($endpoint['placeId'] !== null) {
                    $this->recordPath($endpoint['placeId']);
                }
            }
        }
        if ($this->placeCodePath && isset($row['cells']['placeCodePath'])) {
            $this->recordProjectedPath($row);
        }
        if ($this->placeNeedle !== null) {
            foreach (array_keys($row['placeIds'] ?? []) as $place) {
                if ($this->matchedPaths[$place] ??= $this->matchesPath($place, $this->placeNeedle)) {
                    $this->recordPath($place);
                }
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function recordProjectedPath(array $row): void
    {
        $place = $row['groupKeys']['placeCodePath'] ?? $row['_coverPlace'] ?? null;
        if ($place !== null) {
            $this->recordPath($place);

            return;
        }
        // Aggregate stock can have one positive place and zero balances at other source places.
        foreach (array_keys($row['placeIds']) as $place) {
            if ($this->operatorPlaces->codePath($place) === $row['cells']['placeCodePath']) {
                $this->recordPath($place);
            }
        }
    }

    private function matchesPath(string $place, string $needle): bool
    {
        if ($this->operatorPlaces->rank($place, $needle) === null) {
            return false;
        }
        $node = $this->access->places[$place];
        $code = OperatorPlaces::normalize($node->code);
        $label = OperatorPlaces::normalize($node->label);

        return ! array_all(explode(' ', $needle), static fn (string $token): bool => str_contains($code, $token) || str_contains($label, $token));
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

    /** @return list<string> */
    public function readPlaces(): array
    {
        $places = array_keys($this->readPlaces);
        sort($places, SORT_STRING);

        return $places;
    }
}
