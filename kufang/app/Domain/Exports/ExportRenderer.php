<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ExportRenderer
{
    /**
     * @param  array<string, mixed>  $request
     * @param  list<array<string, mixed>>  $attachments
     * @return array<string, mixed>
     */
    public static function render(ExportFiles $files, ExportTable $table, array $request, array $attachments): array
    {
        $format = $request['format'];
        ApiError::require(count($table->result['rows']) <= ExportQuery::maxRows($format), 'LIMIT');
        $name = 'report.'.$format;
        $index = $request['archive']['includeAttachments'] ?? false;
        match ($format) {
            'csv' => self::csv($files, $table, $name),
            'xlsx' => self::xlsx($files, $table, $index),
            'pdf' => self::pdf($files, $table, $name, $request['paper']),
            default => throw new ApiError('INTERNAL'),
        };
        $primary = $files->artifact($name, $format === 'pdf' ? ExportFiles::PDF_BYTES : ExportFiles::TABLE_BYTES);
        $summary = $format === 'csv' ? $files->artifact('summary.csv', ExportFiles::TABLE_BYTES) : null;
        $request['query'] = (object) $request['query'];
        $manifest = [
            'query' => $request, 'asOf' => $table->result['asOf'], 'rowCount' => (string) count($table->result['rows']),
            'digest' => $primary['digest'],
        ];
        if ($summary !== null) {
            $manifest['summaryDigest'] = $summary['digest'];
        }
        if ($request['archive'] !== null) {
            $entries = [$name => $primary];
            if ($summary !== null) {
                $entries['summary.csv'] = $summary;
            }
            if ($index) {
                $entries['attachments.json'] = self::attachmentIndex($files, $attachments);
            }
            $primary = self::archive($files, $entries, $manifest, $attachments);
            $manifest['digest'] = $primary['digest'];
        }

        return ['primary' => $primary, 'summary' => $summary, 'manifest' => $manifest];
    }

    private static function csv(ExportFiles $files, ExportTable $table, string $name): void
    {
        $primary = ExportFiles::open($files->path($name), 'xb');
        $summary = ExportFiles::open($files->path('summary.csv'), 'xb');
        try {
            $bytes = $summaryBytes = 0;
            self::csvRow($primary, ExportTable::row($table->headings()), $bytes);
            foreach ($table->result['rows'] as $row) {
                $files->remaining();
                self::csvRow($primary, $table->cells($row), $bytes);
            }
            self::csvRow($summary, $table->summaryHeadings(), $summaryBytes);
            foreach ($table->summaryRows() as $row) {
                $files->remaining();
                self::csvRow($summary, $row, $summaryBytes);
            }
        } finally {
            fclose($primary);
            fclose($summary);
        }
    }

    public static function csvText(string $value): string
    {
        return preg_match('/\A(?:[\p{Z}\x20\v\f]*[=+@\-\t\r\n])/u', $value) === 1 ? "'".$value : $value;
    }

    /** @param resource $file
     * @param  list<array{key: string, value: string, numeric: bool}>  $row
     */
    private static function csvRow($file, array $row, int &$bytes): void
    {
        $values = array_map(static fn (array $cell): string => '"'.str_replace('"', '""',
            $cell['numeric'] ? $cell['value'] : self::csvText($cell['value'])).'"', $row);
        self::append($file, implode(',', $values)."\n", $bytes, ExportFiles::TABLE_BYTES);
    }

    public static function excelNumber(string $value): int|float
    {
        if (! is_numeric($value)) {
            throw new ApiError('INTERNAL');
        }
        $number = $value + 0;
        $decimal = BigDecimal::of($value);
        ApiError::require(is_finite($number) && $decimal->isEqualTo(BigDecimal::of(sprintf('%.15g', $number))), 'LIMIT');

        return $number;
    }

    private static function xlsx(ExportFiles $files, ExportTable $table, bool $index): void
    {
        $input = ExportFiles::open($files->path('workbook.jsonl'), 'xb');
        try {
            $bytes = $written = 0;
            $write = static function (int $sheet, array $row, ?int $depth = null) use ($files, $input, &$bytes, &$written): void {
                $files->remaining();
                $written += count($row);
                ApiError::require($written <= 100_000 && count($row) <= 16_384, 'LIMIT');
                $values = array_column($row, 'value');
                ApiError::require(array_all($values, static fn (string $value): bool => mb_strlen($value, 'UTF-8') <= 32_767), 'LIMIT');
                $line = [$sheet, $depth, $values, array_column($row, 'numeric')];
                self::append($input, Wire::canonical($line)."\n", $bytes, ExportFiles::TABLE_BYTES);
            };
            $write(0, ExportTable::row($table->headings()));
            foreach ($table->sections() as $section) {
                if (isset($section['row'])) {
                    $write(0, $table->cells($section['row']), $section['depth']);
                } elseif (isset($section['subtotal'])) {
                    foreach ($section['subtotal'] as $subtotal) {
                        $write(0, $subtotal, $section['depth']);
                    }
                }
            }
            $write(1, $table->summaryHeadings());
            foreach ($table->summaryRows() as $row) {
                $write(1, $row);
            }
            foreach ($table->restrictions() as $line) {
                $write(2, ExportTable::row([$line]));
            }
        } finally {
            fclose($input);
        }
        ApiError::require(! $index || $written < 100_000, 'LIMIT');
        self::formatProcess($files, ExportFiles::TABLE_BYTES, 'xlsx', $index ? '1' : '0');
    }

    /** @param array<string, string> $paper */
    private static function pdf(ExportFiles $files, ExportTable $table, string $name, array $paper): void
    {
        $input = ExportFiles::open($files->path('render.jsonl'), 'x+b');
        $output = ExportFiles::open($files->path($name), 'xb');
        try {
            $inputBytes = $outputBytes = 0;
            $write = static function (array $line) use ($files, $input, &$inputBytes): void {
                $files->remaining();
                $encoded = Wire::canonical($line)."\n";
                // Pango lays out a complete row at once before applying the page cap.
                ApiError::require(strlen($encoded) <= 128 * 1024, 'LIMIT');
                self::append($input, $encoded, $inputBytes, ExportFiles::PDF_BYTES);
            };
            $write(['paper' => $paper, 'headings' => $table->headings(), 'restrictions' => $table->restrictions()]);
            foreach ($table->sections() as $section) {
                if (isset($section['row'])) {
                    $write(['row' => array_column($table->cells($section['row']), 'value')]);
                } elseif (isset($section['label'])) {
                    $write(['label' => $section['label']]);
                }
            }
            $write(['headings' => array_column($table->summaryHeadings(), 'value')]);
            foreach ($table->summaryRows() as $row) {
                $write(['row' => array_column($row, 'value')]);
            }
            rewind($input);
            $process = new Process(['/usr/bin/python3', __DIR__.'/render_export.py']);
            $process->setInput($input);
            $files->run($process, static function (string $type, string $chunk) use ($output, &$outputBytes, $process): void {
                if ($type === Process::OUT) {
                    self::append($output, $chunk, $outputBytes, ExportFiles::PDF_BYTES);
                    $process->clearOutput();
                } else {
                    $process->clearErrorOutput();
                }
            });
            ApiError::require($outputBytes > 0, 'INTERNAL');
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * @param  array<string, array{path: string, bytes: int, digest: string}>  $entries
     * @param  array<string, mixed>  $manifest
     * @param  list<array<string, mixed>>  $attachments
     * @return array{path: string, bytes: int, digest: string}
     */
    private static function archive(ExportFiles $files, array $entries, array $manifest, array $attachments): array
    {
        $input = ExportFiles::open($files->path('archive.jsonl'), 'xb');
        try {
            $bytes = 0;
            $write = static function (array $entry) use ($files, $input, &$bytes): void {
                $files->remaining();
                self::append($input, Wire::canonical($entry)."\n", $bytes, ExportFiles::TABLE_BYTES);
            };
            $write([$entries, $manifest]);
            foreach ($attachments as $attachment) {
                $write($attachment);
            }
        } finally {
            fclose($input);
        }
        self::formatProcess($files, ExportFiles::ZIP_BYTES, 'zip');

        return $files->artifact('report.zip', ExportFiles::ZIP_BYTES);
    }

    private static function formatProcess(ExportFiles $files, int $fileLimit, string ...$arguments): void
    {
        $directory = dirname($files->path('lock'));
        // The workbook writer and ZIP close can spend their entire runtime in
        // library calls. Bound the child while those calls are still running.
        $process = new Process([
            '/usr/bin/prlimit', '--fsize='.$fileLimit, '--', PHP_BINARY, '-d', 'memory_limit=48M',
            __DIR__.'/render_format.php', $directory, ...$arguments,
        ], env: ['TMPDIR' => $directory]);
        $process->disableOutput();
        $files->run($process);
    }

    /** @param list<array<string, mixed>> $attachments
     * @return array{path: string, bytes: int, digest: string}
     */
    private static function attachmentIndex(ExportFiles $files, array $attachments): array
    {
        $handle = ExportFiles::open($files->path('attachments.json'), 'xb');
        try {
            $bytes = 0;
            self::append($handle, '{"attachments":[', $bytes, ExportFiles::ZIP_BYTES);
            foreach ($attachments as $index => $attachment) {
                $files->remaining();
                self::append($handle, ($index === 0 ? '' : ',').Wire::canonical($attachment), $bytes, ExportFiles::ZIP_BYTES);
            }
            self::append($handle, "]}\n", $bytes, ExportFiles::ZIP_BYTES);
        } finally {
            fclose($handle);
        }

        return $files->artifact('attachments.json', ExportFiles::ZIP_BYTES);
    }

    /** @param resource $file */
    private static function append($file, string $chunk, int &$bytes, int $limit): void
    {
        $length = strlen($chunk);
        $bytes += $length;
        ApiError::require($bytes <= $limit, 'LIMIT');
        if (fwrite($file, $chunk) !== $length) {
            throw new RuntimeException('Cannot write export artifact');
        }
    }
}
