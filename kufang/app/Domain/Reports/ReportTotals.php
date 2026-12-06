<?php

namespace App\Domain\Reports;

use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;

final class ReportTotals
{
    private int $rows = 0;

    /** @var array<string,array<string,BigDecimal>> */
    private array $units = [];

    /** @var array<string,array<array-key,true>> */
    private array $sets = [];

    public function __construct(private readonly string $view) {}

    /** @param array<string,mixed> $row */
    public function add(array $row): void
    {
        $this->rows++;
        foreach ($row['byUnit'] as $unit => $metrics) {
            foreach ($metrics as $key => $qty) {
                $this->units[$unit][$key] = ($this->units[$unit][$key] ?? BigDecimal::zero())->plus($qty);
            }
        }
        foreach (['lineIds', 'movementIds', 'loanIds'] as $field) {
            foreach (array_keys($row[$field] ?? []) as $id) {
                $this->sets[$field][$id] = true;
            }
        }
        foreach (['recordId', 'populatedPlace', 'populatedItem'] as $field) {
            if (isset($row[$field])) {
                $this->sets[$field][$row[$field]] = true;
            }
        }
    }

    /** @return array<string,mixed> */
    public function result(): array
    {
        $result = ['rowCount' => (string) $this->rows, 'byUnit' => self::quantities($this->units)];
        $counts = match ($this->view) {
            'stock' => ['itemCount' => 'populatedItem'],
            'locations' => ['itemCount' => 'populatedItem', 'placeCount' => 'populatedPlace'],
            'loans', 'movements', 'counts' => ['recordCount' => 'recordId', 'lineCount' => 'lineIds'],
            'activities' => ['movementCount' => 'movementIds', 'loanCount' => 'loanIds'],
            default => [],
        };
        foreach ($counts as $key => $field) {
            $result[$key] = (string) count($this->sets[$field] ?? []);
        }
        if ($this->view === 'activities') {
            $result['recordCount'] = $result['rowCount'];
        }

        return $result;
    }

    /** @param array<string,array<string,BigDecimal>> $units
     * @return list<array{baseUnit:string,quantities:array<string,string>}>
     */
    public static function quantities(array $units): array
    {
        ksort($units, SORT_STRING);
        $result = [];
        foreach ($units as $unit => $metrics) {
            $result[] = ['baseUnit' => (string) $unit, 'quantities' => array_map(Wire::decimal(...), $metrics)];
        }

        return $result;
    }
}
