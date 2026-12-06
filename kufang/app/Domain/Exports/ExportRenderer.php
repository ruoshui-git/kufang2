<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Settings;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use ZipArchive;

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
            'xlsx' => self::xlsx($files, $table, $name, $index),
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
            $entries += ExportDependencies::originals($attachments);
            if ($index) {
                $entries['attachments.json'] = self::attachmentIndex($files, $attachments);
            }
            $primary = self::archive($files, $entries, $manifest);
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

    private static function xlsx(ExportFiles $files, ExportTable $table, string $name, bool $index): void
    {
        $defaultCache = Settings::getCache();
        Settings::setCache(new ExportCellCache($files->path('cells.sqlite')));
        $workbook = new Spreadsheet;
        $precision = ini_set('precision', '15');
        try {
            $data = $workbook->getActiveSheet()->setTitle('数据')->freezePane('A2')->setShowSummaryBelow(true);
            $totals = $workbook->createSheet()->setTitle('合计');
            $notes = $workbook->createSheet()->setTitle('导出说明');
            $written = 0;
            self::sheetRow($data, 1, ExportTable::row($table->headings()), $written);
            $data->getStyle('1:1')->getFont()->setBold(true);
            $rowNumber = 1;
            foreach ($table->sections() as $section) {
                $files->remaining();
                if (isset($section['row'])) {
                    self::sheetRow($data, ++$rowNumber, $table->cells($section['row']), $written);
                    $data->getRowDimension($rowNumber)->setOutlineLevel($section['depth']);
                } elseif (isset($section['subtotal'])) {
                    foreach ($section['subtotal'] as $subtotal) {
                        self::sheetRow($data, ++$rowNumber, $subtotal, $written);
                        $data->getRowDimension($rowNumber)->setOutlineLevel($section['depth']);
                    }
                }
            }
            $summaryRow = 1;
            self::sheetRow($totals, $summaryRow, $table->summaryHeadings(), $written);
            foreach ($table->summaryRows() as $row) {
                $files->remaining();
                self::sheetRow($totals, ++$summaryRow, $row, $written);
            }
            $noteRow = 0;
            foreach ($table->restrictions() as $line) {
                self::sheetRow($notes, ++$noteRow, ExportTable::row([$line]), $written);
            }
            if ($index) {
                self::sheetRow($notes, ++$noteRow, ExportTable::row(['附件索引']), $written);
                $notes->getCell('A'.$noteRow)->getHyperlink()->setUrl('attachments.json');
            }
            $notes->getColumnDimension('A')->setWidth(100);
            $writer = new Xlsx($workbook);
            $writer->setPreCalculateFormulas(false);
            $writer->setUseDiskCaching(true, dirname($files->path($name)));
            $writer->save($files->path($name));
            $files->remaining();
        } finally {
            $workbook->disconnectWorksheets();
            Settings::setCache($defaultCache);
            if ($precision !== false) {
                ini_set('precision', $precision);
            }
        }
    }

    /** @param list<array{key: string, value: string, numeric: bool}> $row */
    private static function sheetRow(Worksheet $sheet, int $number, array $row, int &$written): void
    {
        $written += count($row);
        ApiError::require($written <= 100_000 && count($row) <= 16_384, 'LIMIT');
        foreach ($row as $index => $cell) {
            $coordinate = Coordinate::stringFromColumnIndex($index + 1).$number;
            $value = $cell['value'];
            ApiError::require(mb_strlen($value, 'UTF-8') <= 32_767, 'LIMIT');
            $sheet->setCellValueExplicit($coordinate, $cell['numeric'] ? self::excelNumber($value) : $value,
                $cell['numeric'] ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        }
    }

    /** @param array<string, string> $paper */
    private static function pdf(ExportFiles $files, ExportTable $table, string $name, array $paper): void
    {
        $input = ExportFiles::open($files->path('render.jsonl'), 'x+b');
        $output = ExportFiles::open($files->path($name), 'xb');
        try {
            $inputBytes = $outputBytes = 0;
            $write = static function (array $line) use ($input, &$inputBytes): void {
                self::append($input, Wire::canonical($line)."\n", $inputBytes, ExportFiles::PDF_BYTES);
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
            $process->setTimeout($files->remaining());
            $process->setInput($input);
            $process->run(static function (string $type, string $chunk) use ($output, &$outputBytes, $process): void {
                if ($type === Process::OUT) {
                    self::append($output, $chunk, $outputBytes, ExportFiles::PDF_BYTES);
                    $process->clearOutput();
                }
            });
            ApiError::require($process->getExitCode() !== 42, 'LIMIT');
            ApiError::require($process->isSuccessful() && $outputBytes > 0, 'INTERNAL');
        } catch (ProcessTimedOutException) {
            throw new ApiError('LIMIT');
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * @param  array<string, array{path: string, bytes: int, digest: string}>  $entries
     * @param  array<string, mixed>  $manifest
     * @return array{path: string, bytes: int, digest: string}
     */
    private static function archive(ExportFiles $files, array $entries, array $manifest): array
    {
        $manifest['entries'] = array_map(static fn (array $entry): string => $entry['digest'], $entries);
        $json = Wire::canonical($manifest)."\n";
        ApiError::require(strlen($json) + array_sum(array_column($entries, 'bytes')) <= ExportFiles::ZIP_BYTES, 'LIMIT');
        $path = $files->path('report.zip');
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot open export archive');
        }
        try {
            foreach ($entries as $name => $entry) {
                $files->remaining();
                if (! $archive->addFile($entry['path'], $name, flags: ZipArchive::FL_OPEN_FILE_NOW)) {
                    throw new RuntimeException('Cannot add export archive member');
                }
            }
            if (! $archive->addFromString('manifest.json', $json) || ! $archive->close()) {
                throw new RuntimeException('Cannot close export archive');
            }
        } finally {
            unset($archive);
        }
        $files->remaining();

        return $files->artifact('report.zip', ExportFiles::ZIP_BYTES);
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
