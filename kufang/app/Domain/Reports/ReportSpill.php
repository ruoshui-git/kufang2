<?php

namespace App\Domain\Reports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use Generator;
use Pdo\Sqlite;
use PDOStatement;

final class ReportSpill
{
    private Sqlite $db;

    private PDOStatement $insert;

    private PDOStatement $appendGroup;

    private int $textBytes = 0;

    private int $sequence = 0;

    /** @param callable(list<mixed>, list<mixed>): int $order */
    public function __construct(string $path, callable $order, private readonly int $textLimit)
    {
        $this->db = new Sqlite('sqlite:'.$path);
        $this->db->exec('PRAGMA journal_mode=OFF; PRAGMA temp_store=FILE; PRAGMA cache_size=-2048; PRAGMA max_page_count=32768');
        $this->db->createCollation('report_order', static fn (string $a, string $b): int => $order(
            json_decode($a, true, flags: JSON_THROW_ON_ERROR), json_decode($b, true, flags: JSON_THROW_ON_ERROR),
        ));
        $this->db->exec('CREATE TABLE detail (position TEXT COLLATE report_order, sequence INTEGER, row BLOB, stats BLOB, groupOrder TEXT,
                PRIMARY KEY (position, sequence)) WITHOUT ROWID;
            CREATE TABLE rollup (coordinate TEXT UNIQUE, value BLOB, leaf INTEGER, firstPosition TEXT COLLATE report_order)');
        $this->db->beginTransaction();
        $this->insert = $this->db->prepare('INSERT INTO detail VALUES (?, ?, ?, ?, ?)');
        $this->appendGroup = $this->db->prepare('INSERT INTO rollup VALUES (?, ?, ?, ?)');
    }

    /** @param array<string, mixed> $row
     * @param  array<string, mixed>  $source
     */
    public function add(array $row, array $source): void
    {
        foreach ($row['cells'] as $value) {
            if (is_string($value)) {
                $this->textBytes += strlen($value);
            }
        }
        ApiError::require($this->textBytes <= $this->textLimit, 'LIMIT');
        $stats = null;
        $key = $row['groupKey'] ?? [];
        if ($key !== []) {
            $stats = array_intersect_key($source, array_flip([
                'byUnit', 'lineIds', 'movementIds', 'loanIds', 'recordId', 'populatedPlace', 'populatedItem',
            ]));
            $stats['byUnit'] = array_map(
                static fn (array $metrics): array => array_map(Wire::decimal(...), $metrics),
                $stats['byUnit'],
            );
        }
        $order = implode('/', array_map(static fn ($part) => bin2hex(Wire::canonical($part)), $key));
        $this->insert->execute([Wire::canonical($source['_position']), ++$this->sequence, self::encode($row),
            $stats === null ? null : self::encode([$key, $source['_groupLabels'], $stats]), $order]);
    }

    public function finish(string $view, int $depth, bool $operator = false): void
    {
        if ($depth > 0) {
            // Operator rows can stop at a readable ancestor. Order prefixes
            // together even when rows with a suppressed child sort between them.
            $order = $operator ? 'groupOrder, position, sequence' : 'position, sequence';
            $cursor = $this->db->query('SELECT stats, position FROM detail WHERE stats IS NOT NULL ORDER BY '.$order);
            $previous = $labels = $totals = $leaves = $positions = [];
            while (($entry = $cursor->fetch(Sqlite::FETCH_ASSOC)) !== false) {
                [$key, $nextLabels, $row] = self::decode($entry['stats']);
                $row['byUnit'] = array_map(
                    static fn (array $metrics): array => array_map(BigDecimal::of(...), $metrics), $row['byUnit'],
                );
                $common = $this->finishGroups($previous, $key, $labels, $totals, $leaves, $positions);
                for ($index = $common; $index < count($key); $index++) {
                    $totals[$index] = new ReportTotals($view);
                    $leaves[$index] = true;
                    $positions[$index] = $entry['position'];
                }
                foreach ($totals as $index => $total) {
                    $leaves[$index] = $leaves[$index] && $index === count($key) - 1;
                    $total->add($row);
                }
                $previous = $key;
                $labels = $nextLabels;
            }
            $cursor->closeCursor();
            $this->finishGroups($previous, [], $labels, $totals, $leaves, $positions);
        }
        $this->db->commit();
    }

    /** @param list<mixed> $previous
     * @param  list<mixed>  $current
     * @param  list<mixed>  $labels
     * @param  array<int, ReportTotals>  $totals
     * @param  array<int, bool>  $leaves
     * @param  array<int, string>  $positions
     */
    private function finishGroups(array $previous, array $current, array $labels, array &$totals, array &$leaves, array &$positions): int
    {
        $common = 0;
        while ($common < count($previous) && array_key_exists($common, $current) && $previous[$common] === $current[$common]) {
            $common++;
        }
        for ($index = count($previous) - 1; $index >= $common; $index--) {
            $key = array_slice($previous, 0, $index + 1);
            $group = ['key' => $key, 'labels' => array_slice($labels, 0, $index + 1), 'totals' => $totals[$index]->result()];
            $this->appendGroup->execute([Wire::canonical($key), self::encode($group), (int) $leaves[$index], $positions[$index]]);
            unset($totals[$index], $leaves[$index], $positions[$index]);
        }

        return $common;
    }

    /** @return Generator<int, array<string, mixed>> */
    public function rows(): Generator
    {
        yield from $this->read('SELECT row FROM detail ORDER BY position, sequence');
    }

    /** @return Generator<int, array<string, mixed>> */
    public function groups(): Generator
    {
        yield from $this->read('SELECT value FROM rollup WHERE leaf = 1 ORDER BY firstPosition, rowid');
    }

    /** @param list<mixed> $key
     * @return array<string, mixed>
     */
    public function group(array $key): array
    {
        return $this->read('SELECT value FROM rollup WHERE coordinate = ?', [Wire::canonical($key)])->current();
    }

    /** @param array<array-key, mixed> $value */
    private static function encode(array $value): string
    {
        $encoded = gzdeflate(json_encode($value, JSON_THROW_ON_ERROR), 1);
        if ($encoded === false) {
            throw new ApiError('INTERNAL');
        }

        return $encoded;
    }

    /** @return array<array-key, mixed> */
    private static function decode(string $value): array
    {
        $json = gzinflate($value);
        if ($json === false) {
            throw new ApiError('INTERNAL');
        }

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $bindings
     * @return Generator<int, array<string, mixed>>
     */
    private function read(string $sql, array $bindings = []): Generator
    {
        $cursor = $this->db->prepare($sql);
        $cursor->execute($bindings);
        while (($value = $cursor->fetchColumn()) !== false) {
            yield self::decode($value);
        }
    }
}
