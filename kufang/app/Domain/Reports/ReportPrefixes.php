<?php

namespace App\Domain\Reports;

use App\Domain\Shared\Wire;

final class ReportPrefixes
{
    /** @var array<string,array{key:list<mixed>,parentKey:list<mixed>|null,labels:list<string>,totals:ReportTotals,children:array<string,true>,rows:int}> */
    private array $prefixes = [];

    /** @var array<string,true> */
    private array $items = [];

    public function __construct(private readonly string $view) {}

    /** @param array<string,mixed> $row
     * @param  list<mixed>  $group
     * @param  list<string>  $labels
     */
    public function add(array $row, array $group, array $labels): void
    {
        $this->items += $row['itemIds'] ?? [];
        $parent = null;
        foreach ($group as $depth => $value) {
            $prefix = array_slice($group, 0, $depth + 1);
            $key = Wire::canonical($prefix);
            $this->prefixes[$key] ??= [
                'key' => $prefix, 'parentKey' => $depth === 0 ? null : array_slice($prefix, 0, $depth),
                'labels' => array_slice($labels, 0, $depth + 1), 'totals' => new ReportTotals($this->view),
                'children' => [], 'rows' => 0,
            ];
            $this->prefixes[$key]['totals']->add($row);
            if ($parent !== null) {
                $this->prefixes[$parent]['children'][$key] = true;
            }
            if ($depth + 1 === count($group)) {
                $this->prefixes[$key]['rows']++;
            }
            $parent = $key;
        }
    }

    /** @param list<array<string,mixed>> $rows
     * @return array{groups:list<array<string,mixed>>,operator:array<string,mixed>}
     */
    public function page(array $rows, int $depth): array
    {
        $prefixes = $groups = [];
        foreach ($rows as $row) {
            $group = $row['groupKey'] ?? [];
            foreach ($group as $level => $value) {
                $key = Wire::canonical(array_slice($group, 0, $level + 1));
                if (isset($prefixes[$key])) {
                    continue;
                }
                $entry = $this->prefixes[$key];
                $totals = $entry['totals']->result();
                $label = $entry['labels'][$level];
                $prefixes[$key] = [
                    'key' => $entry['key'], 'parentKey' => $entry['parentKey'], 'label' => $label,
                    'totals' => $totals,
                    'childCount' => (string) ($level + 1 === $depth ? $entry['rows'] : count($entry['children'])),
                ];
                if ($level + 1 === $depth) {
                    $groups[] = [
                        'key' => $entry['key'], 'labels' => $entry['labels'],
                        'label' => implode(' / ', $entry['labels']), 'totals' => $totals,
                    ];
                }
            }
        }

        return [
            'groups' => $groups,
            'operator' => ['prefixGroups' => array_values($prefixes),
                'matchedItemCount' => $this->view === 'activities' ? null : (string) count($this->items)],
        ];
    }
}
