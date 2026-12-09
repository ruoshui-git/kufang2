<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use Generator;

final class ExportTable
{
    private const COUNTS = [
        'rowCount' => '明细行数', 'recordCount' => '记录数', 'lineCount' => '业务行数', 'itemCount' => '物品数',
        'placeCount' => '库位数',
    ];

    private const ACTIVITY_COUNTS = ['movementCount' => '流动记录数', 'loanCount' => '借用记录数'];

    /** @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function preview(array $result): array
    {
        $table = new self($result);
        $result['columns'] = array_map(static fn (array $column): array => [
            'key' => $column['key'], 'label' => $column['label'], 'type' => $column['type'],
        ], $table->columns);
        foreach ($result['rows'] as &$row) {
            $row['cells'] = array_column($table->cells($row), 'raw', 'key');
            unset($row['source'], $row['groupKey'], $row['quantityUnits'], $row['byUnit'], $row['baseUnit']);
        }
        unset($row, $result['sources']);

        return $result;
    }

    /** @var list<array<string, mixed>> */
    public readonly array $columns;

    /** @var array<string, string> */
    private readonly array $metricLabels;

    /** @var list<string> */
    private readonly array $groupLabels;

    /** @param array<string, mixed> $result */
    public function __construct(public readonly array $result, ?string $format = null)
    {
        $units = array_column($result['totals']['byUnit'], 'baseUnit');
        sort($units, SORT_STRING);
        $columns = [];
        $multiUnitRecords = in_array($result['view'], ['loans', 'movements', 'counts'], true)
            && ($result['query']['layout'] ?? 'records') === 'records' && count($units) > 1;
        if ($format !== null) {
            $quantityColumns = count(array_filter($result['columns'], static fn (array $column): bool => $column['type'] === 'quantity'));
            $width = count($result['columns']) + ($multiUnitRecords ? $quantityColumns * (count($units) - 1) : 0);
            $cells = $width * ($this->rowCount() + 1);
            $fits = match ($format) {
                'xlsx' => $width <= 16_384 && $cells <= 100_000,
                'csv' => $cells * 3 <= ExportFiles::TABLE_BYTES, // Quoted empty cells still need three bytes each.
                'pdf' => $width <= 51, // A4 landscape is the widest supported layout.
                default => false,
            };
            ApiError::require($fits, 'LIMIT');
        }
        foreach ($result['columns'] as $column) {
            if ($column['type'] === 'quantity' && $multiUnitRecords) {
                foreach ($units as $index => $unit) {
                    $columns[] = [
                        'key' => $column['key'].'@'.$index, 'source' => $column['key'], 'type' => $column['type'],
                        'label' => $column['label'].'（'.$unit.'）', 'unit' => $unit,
                    ];
                }
            } else {
                $columns[] = $column + ['source' => $column['key'], 'unit' => null];
            }
        }
        $this->columns = $columns;
        $this->metricLabels = $this->metrics();
        $this->groupLabels = $this->groupHeadings();
    }

    public function rowCount(): int
    {
        return isset($this->result['spill']) ? (int) $this->result['totals']['rowCount'] : count($this->result['rows']);
    }

    /** @return iterable<array<string, mixed>> */
    public function rows(): iterable
    {
        return isset($this->result['spill']) ? $this->result['spill']->rows() : $this->result['rows'];
    }

    /** @return list<string> */
    public function headings(): array
    {
        return array_column($this->columns, 'label');
    }

    /** @param array<string, mixed> $row
     * @return list<array{key: string, value: string, numeric: bool, raw: mixed}>
     */
    public function cells(array $row): array
    {
        $cells = [];
        foreach ($this->columns as $column) {
            $value = $row['cells'][$column['source']] ?? null;
            $unit = $column['unit'];
            if ($unit !== null) {
                $value = is_array($value)
                    ? (array_column($value, 'quantity', 'baseUnit')[$unit] ?? null)
                    : ($this->scalarUnit($row, $column['source']) === $unit ? $value : null);
            } elseif (is_array($value)) {
                $value = count($value) === 1 ? $value[0]['quantity'] : null;
            }
            $cells[] = [
                'key' => $column['key'],
                'value' => $column['type'] === 'instant' && is_string($value) ? self::siteInstant($value).'（纽约时间）' : self::text($value),
                'raw' => $value,
                'numeric' => $value !== null && in_array($column['type'], ['quantity', 'count'], true),
            ];
        }

        return $cells;
    }

    /** @param array<string, mixed> $row */
    private function scalarUnit(array $row, string $metric): ?string
    {
        $unit = $row['cells']['baseUnit'] ?? $row['baseUnit'] ?? $row['quantityUnits'][$metric] ?? $row['quantityUnits'][0] ?? null;
        ApiError::require(is_string($unit) || (($row['cells'][$metric] ?? null) === '0' && $unit === null), 'INTERNAL');

        return $unit;
    }

    /** @return list<string> */
    public function restrictions(): array
    {
        $lines = ['生效截止（纽约时间）：'.self::siteInstant($this->result['asOf'])];
        foreach ($this->result['restrictions'] as $restriction) {
            $lines[] = $restriction['label'].'：'.self::text($restriction['value']);
        }
        $grouping = $this->result['query']['groupBy'] ?? [];
        if ($grouping !== [] && $grouping !== '') {
            $lines[] = '分组：'.implode('、', $this->groupLabels);
        }
        $lines[] = '明细行数按导出行计算，记录数和业务行数分别去重，数量按基本单位分别汇总。';

        return $lines;
    }

    /** @return list<string> */
    private function groupHeadings(): array
    {
        $labels = array_column($this->result['columns'], 'label', 'key');
        $grouping = $this->result['query']['groupBy'] ?? [];
        if (is_string($grouping)) {
            $grouping = $grouping === '' ? [] : explode(',', $grouping);
        }

        return array_map(static fn (string $key): string => $labels[$key] ?? match ($key) {
            'day', 'siteDay' => '日期',
            'kind' => '类型',
            'itemCode' => '物品编号',
            'place' => '库位',
            'lot' => '批次',
            'baseUnit' => '单位',
            'type' => '类型',
            'dueState' => '到期状态',
            'state' => '状态',
            'activity' => '活动',
            'expiry' => '效期状态',
            'archived' => '归档',
            default => '分组',
        }, $grouping);
    }

    /** @return list<array{key: string, value: string, numeric: bool}> */
    public function summaryHeadings(): array
    {
        return self::row(['范围', ...$this->groupLabels, ...array_values($this->countLabels()), '单位', ...array_values($this->metricLabels)]);
    }

    /** @return Generator<int, list<array{key: string, value: string, numeric: bool}>> */
    public function summaryRows(): Generator
    {
        foreach (isset($this->result['spill']) ? $this->result['spill']->groups() : $this->result['groups'] as $group) {
            yield from $this->totalRows($group['totals'], '分组小计', $this->groupLabels($group));
        }
        yield from $this->totalRows($this->result['totals'], '总计', []);
    }

    /** @return Generator<int, array<string, mixed>> */
    public function sections(): Generator
    {
        if (isset($this->result['spill'])) {
            $getGroup = $this->result['spill']->group(...);
        } else {
            $groups = $this->outlineGroups();
            $getGroup = static fn (array $key): ?array => $groups[Wire::canonical($key)] ?? null;
        }
        $previous = [];
        foreach ($this->rows() as $row) {
            $key = $row['groupKey'] ?? [];
            $common = 0;
            while ($common < min(count($key), count($previous)) && $key[$common] === $previous[$common]) {
                $common++;
            }
            yield from $this->closeGroups($getGroup, $previous, $common);
            for ($depth = $common + 1; $depth <= count($key); $depth++) {
                $group = $getGroup(array_slice($key, 0, $depth));
                if ($group !== null) {
                    yield ['label' => implode(' / ', $this->groupLabels($group))];
                }
            }
            yield ['row' => $row, 'depth' => count($key)];
            $previous = $key;
        }
        yield from $this->closeGroups($getGroup, $previous, 0);
    }

    /** @return array<string, array<string, mixed>> */
    private function outlineGroups(): array
    {
        $groups = $parents = [];
        foreach ($this->result['groups'] as $group) {
            $groups[Wire::canonical($group['key'])] = $group;
            if (count($group['key']) !== 2) {
                continue;
            }
            $prefix = Wire::canonical([$group['key'][0]]);
            $parents[$prefix] ??= ['labels' => [$this->groupLabels($group)[0]], 'units' => []];
            foreach ($group['totals']['byUnit'] as $unit) {
                $name = $unit['baseUnit'];
                $parents[$prefix]['units'][$name] ??= [];
                foreach ($unit['quantities'] as $metric => $quantity) {
                    $previous = $parents[$prefix]['units'][$name][$metric] ?? '0';
                    $parents[$prefix]['units'][$name][$metric] = Wire::decimal(BigDecimal::of($previous)->plus($quantity));
                }
            }
        }
        foreach ($parents as $key => $parent) {
            if (isset($groups[$key])) {
                continue;
            }
            $byUnit = [];
            foreach ($parent['units'] as $unit => $quantities) {
                $byUnit[] = ['baseUnit' => (string) $unit, 'quantities' => $quantities];
            }
            $groups[$key] = ['labels' => $parent['labels'], 'totals' => ['byUnit' => $byUnit]];
        }

        return $groups;
    }

    /**
     * @param  callable(list<mixed>): (array<string, mixed>|null)  $getGroup
     * @param  list<mixed>  $key
     * @return Generator<int, array<string, mixed>>
     */
    private function closeGroups(callable $getGroup, array $key, int $common): Generator
    {
        for ($depth = count($key); $depth > $common; $depth--) {
            $group = $getGroup(array_slice($key, 0, $depth));
            if ($group !== null) {
                yield ['subtotal' => $this->subtotal($group), 'depth' => $depth - 1];
            }
        }
    }

    /** @param array<string, mixed> $group
     * @return Generator<int, list<array{key: string, value: string, numeric: bool}>>
     */
    private function subtotal(array $group): Generator
    {
        $labels = $this->groupLabels($group);
        $units = $group['totals']['byUnit'];
        $labelColumn = array_find_key($this->columns, static fn (array $column): bool => $column['key'] !== 'baseUnit' && ! in_array($column['type'], ['quantity', 'count'], true));
        foreach ($units ?: [['baseUnit' => '', 'quantities' => []]] as $unit) {
            $cells = [];
            $label = '分组小计：'.implode(' / ', $labels).($unit['baseUnit'] === '' ? '' : ' · '.$unit['baseUnit']);
            foreach ($this->columns as $index => $column) {
                $metric = ((array) $unit['quantities'])[$column['source']] ?? null;
                $value = match (true) {
                    $index === $labelColumn => $label,
                    $column['key'] === 'baseUnit' => $unit['baseUnit'],
                    $column['unit'] !== null && $column['unit'] !== $unit['baseUnit'] => null,
                    default => $metric,
                };
                $cells[] = self::value($value, $index !== $labelColumn && $metric !== null);
            }
            if ($labelColumn === null) {
                $cells[] = self::value($label);
            }
            yield $cells;
        }
    }

    /** @param array<string, mixed> $group
     * @return list<string>
     */
    public function groupLabels(array $group): array
    {
        return isset($group['labels']) ? array_map(self::text(...), $group['labels']) : [self::text($group['label'])];
    }

    /** @param array<string, mixed> $totals
     * @param  list<string>  $groups
     * @return Generator<int, list<array{key: string, value: string, numeric: bool}>>
     */
    private function totalRows(array $totals, string $label, array $groups): Generator
    {
        $groups = array_pad(array_slice($groups, 0, count($this->groupLabels)), count($this->groupLabels), '');
        $byUnit = $totals['byUnit'];
        usort($byUnit, static fn (array $a, array $b): int => strcmp($a['baseUnit'], $b['baseUnit']));
        foreach ($byUnit ?: [['baseUnit' => '', 'quantities' => []]] as $part) {
            $row = self::row([$label, ...$groups]);
            foreach (array_keys($this->countLabels()) as $key) {
                $row[] = self::value($totals[$key] ?? null, true);
            }
            $row[] = self::value($part['baseUnit']);
            foreach (array_keys($this->metricLabels) as $key) {
                $quantities = (array) $part['quantities'];
                $row[] = self::value($quantities[$key] ?? null, true);
            }
            yield $row;
        }
    }

    /** @return array<string, string> */
    private function countLabels(): array
    {
        return $this->result['view'] === 'activities' ? self::COUNTS + self::ACTIVITY_COUNTS : self::COUNTS;
    }

    /** @return array<string, string> */
    private function metrics(): array
    {
        $labels = [
            'available' => '可用', 'loaned' => '借出', 'damaged' => '损坏', 'total' => '合计', 'onHand' => '在库',
            'lent' => '借出', 'outstanding' => '未归还', 'touched' => '流动数量', 'netAvailable' => '可用变化',
            'difference' => '盘点差异', 'opening' => '期初', 'incoming' => '入库', 'outgoing' => '出库',
            'adjustments' => '调整', 'closing' => '期末',
            'availableIn' => '可用增加', 'availableOut' => '可用减少', 'increase' => '盘盈', 'decrease' => '盘亏',
        ];
        $metrics = [];
        foreach ($this->result['totals']['byUnit'] as $part) {
            foreach (array_keys((array) $part['quantities']) as $key) {
                $metrics[$key] = $labels[$key] ?? $key;
            }
        }

        return $metrics;
    }

    /** @param list<mixed> $values
     * @return list<array{key: string, value: string, numeric: bool}>
     */
    public static function row(array $values): array
    {
        return array_map(static fn (mixed $value): array => self::value($value), $values);
    }

    /** @return array{key: string, value: string, numeric: bool} */
    private static function value(mixed $value, bool $numeric = false): array
    {
        return ['key' => '', 'value' => self::text($value), 'numeric' => $numeric && $value !== null];
    }

    private static function siteInstant(string $instant): string
    {
        return (new DateTimeImmutable($instant))->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d H:i:s.u P');
    }

    public static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '是' : '否',
            is_scalar($value) => (string) $value,
            is_array($value) && array_is_list($value) => implode('、', array_map(self::text(...), $value)),
            default => Wire::canonical($value),
        };
    }
}
