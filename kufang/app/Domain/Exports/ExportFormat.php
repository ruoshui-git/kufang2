<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Generator;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Settings;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/** Runs only in the memory- and time-limited format process. */
final class ExportFormat
{
    public static function workbook(string $directory, bool $index): void
    {
        Settings::setCache(new ExportCellCache($directory.'/cells.cache'));
        ini_set('precision', '15');
        $workbook = new Spreadsheet;
        $data = $workbook->getActiveSheet()->setTitle('数据')->freezePane('A2')->setShowSummaryBelow(true);
        $totals = $workbook->createSheet()->setTitle('合计');
        $notes = $workbook->createSheet()->setTitle('导出说明');
        $sheets = [$data, $totals, $notes];
        $rows = [0, 0, 0];
        foreach (self::lines($directory.'/workbook.jsonl') as [$sheet, $depth, $values, $numeric]) {
            $worksheet = $sheets[$sheet];
            $number = ++$rows[$sheet];
            foreach ($values as $column => $value) {
                $worksheet->setCellValueExplicit([$column + 1, $number], $numeric[$column] ? ExportRenderer::excelNumber($value) : $value,
                    $numeric[$column] ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
            if ($depth !== null) {
                $worksheet->getRowDimension($number)->setOutlineLevel($depth);
            }
        }
        $data->getStyle('1:1')->getFont()->setBold(true);
        if ($index) {
            $notes->setCellValueExplicit('A'.(++$rows[2]), '附件索引', DataType::TYPE_STRING);
            $notes->getCell('A'.$rows[2])->getHyperlink()->setUrl('attachments.json');
        }
        $notes->getColumnDimension('A')->setWidth(100);
        $writer = new Xlsx($workbook);
        $writer->setPreCalculateFormulas(false);
        $writer->setUseDiskCaching(true, $directory);
        $writer->save($directory.'/report.xlsx');
    }

    public static function archive(string $directory): void
    {
        $lines = self::lines($directory.'/archive.jsonl');
        [$entries, $manifest] = $lines->current();
        for ($lines->next(); $lines->valid(); $lines->next()) {
            $attachment = $lines->current();
            if (! isset($entries[$attachment['entry']])) {
                $entries += ExportDependencies::originals([$attachment]);
            }
        }
        $manifest['query']['query'] = (object) $manifest['query']['query'];
        $manifest['entries'] = array_map(static fn (array $entry): string => $entry['digest'], $entries);
        $json = Wire::canonical($manifest)."\n";
        ApiError::require(strlen($json) + array_sum(array_column($entries, 'bytes')) <= ExportFiles::ZIP_BYTES, 'LIMIT');

        $archive = new ZipArchive;
        if ($archive->open($directory.'/report.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot open export archive');
        }
        foreach ($entries as $name => $entry) {
            if (! $archive->addFile($entry['path'], $name, flags: ZipArchive::FL_OPEN_FILE_NOW)) {
                throw new RuntimeException('Cannot add export archive member');
            }
        }
        if (! $archive->addFromString('manifest.json', $json) || ! $archive->close()) {
            throw new RuntimeException('Cannot close export archive');
        }
    }

    /** @return Generator<int, array<array-key,mixed>> */
    private static function lines(string $path): Generator
    {
        $file = ExportFiles::open($path, 'rb');
        try {
            while (($line = fgets($file)) !== false) {
                yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($file);
        }
    }
}
