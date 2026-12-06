<?php

namespace App\Domain\Reports;

use App\Domain\Shared\ApiError;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

final class ReportExportBudget
{
    private const PROJECTED_BYTES = 12 * 1024 * 1024;

    private const FETCH_ROWS = 16;

    // Keep a single SQL fetch small even when the underlying text is TOASTed.
    private const FIELD_BYTES = 128 * 1024;

    private int $projectedBytes = 0;

    public function charge(int $bytes): void
    {
        $this->projectedBytes += $bytes;
        ApiError::require($this->projectedBytes <= self::PROJECTED_BYTES, 'LIMIT');
    }

    /** @param array<string,mixed> $row
     * @param  list<string>  $columns
     * @param  list<string>  $grouping
     */
    public function project(array $row, array $columns, string $sort, array $grouping): void
    {
        // Charge text before building the selected cells, including sort keys
        // retained until sorting and the bookkeeping for each possible group.
        ApiError::require(! ($row['_oversizedText'] ?? false), 'LIMIT');
        $bytes = $grouping !== [] ? 2_048 : 512;
        foreach ($columns as $column) {
            $bytes += 48 + self::textBytes($row['cells'][$column] ?? null);
        }
        foreach (array_diff([$sort, ...$grouping], $columns) as $column) {
            $bytes += self::textBytes($row['cells'][$column] ?? null);
        }
        foreach (['lineIds', 'movementIds', 'loanIds'] as $field) {
            $bytes += count($row[$field] ?? []) * 96;
        }
        foreach ($row['byUnit'] as $unit => $metrics) {
            $bytes += 256 + strlen((string) $unit) + count($metrics) * 128;
        }
        $this->charge($bytes);
    }

    private static function textBytes(mixed $value): int
    {
        return is_string($value) ? strlen($value) : 0;
    }

    /**
     * An ordinary PDO cursor still buffers the result with libpq. Fetch from a
     * PostgreSQL portal in the caller's repeatable-read transaction instead.
     *
     * @return iterable<stdClass>
     */
    public static function fetch(Builder $query): iterable
    {
        $cursor = 'export_'.str_replace('-', '', (string) Str::uuid());
        $db = $query->getConnection();
        $db->statement("DECLARE {$cursor} NO SCROLL CURSOR FOR ".$query->toSql(), $query->getBindings());
        do {
            $batch = $db->select('FETCH FORWARD '.self::FETCH_ROWS." FROM {$cursor}");
            yield from $batch;
        } while (count($batch) === self::FETCH_ROWS);
        // On failure the caller rolls back, closing the cursor alongside the snapshot.
        $db->statement("CLOSE {$cursor}");
    }

    public static function oversized(stdClass $entry): bool
    {
        foreach (get_object_vars($entry) as $key => $value) {
            if ($value === true && str_starts_with($key, '_over_')) {
                return true;
            }
        }

        return false;
    }

    public static function selectText(Builder $query, string $column, string $alias): void
    {
        $over = 'octet_length('.$column.') > '.self::FIELD_BYTES;
        $query->selectRaw("CASE WHEN {$over} THEN NULL ELSE {$column} END AS {$alias}, ({$over}) AS _over_{$alias}");
    }
}
