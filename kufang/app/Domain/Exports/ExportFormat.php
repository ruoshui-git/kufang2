<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/** Runs inside the supervised, memory-limited export task. */
final class ExportFormat
{
    public static function workbook(string $directory, ?int $indexRow): void
    {
        // Use PhpSpreadsheet for the package, styles, relationships and view
        // settings. Stream cell and shared-string XML instead of keeping a
        // PhpSpreadsheet Cell and coordinate index for every output cell.
        $workbook = new Spreadsheet;
        $data = $workbook->getActiveSheet()->setTitle('数据')->freezePane('A2')->setShowSummaryBelow(true);
        $data->setCellValueExplicit('A1', '模板', DataType::TYPE_STRING);
        $data->getStyle('1:1')->getFont()->setBold(true);
        $headerStyle = $data->getCell('A1')->getXfIndex();
        $data->getRowDimension(2)->setOutlineLevel(2);
        $workbook->createSheet()->setTitle('合计');
        $notes = $workbook->createSheet()->setTitle('导出说明');
        $notes->getColumnDimension('A')->setWidth(100);
        if ($indexRow !== null) {
            $notes->getCell('A'.$indexRow)->getHyperlink()->setUrl('attachments.json');
        }
        $path = $directory.'/report.xlsx';
        $writer = new Xlsx($workbook);
        $writer->setPreCalculateFormulas(false);
        $writer->save($path);
        $workbook->disconnectWorksheets();

        $book = new ZipArchive;
        if ($book->open($path) !== true) {
            throw new RuntimeException('Cannot open workbook template');
        }

        $sheets = $endings = $paths = [];
        for ($sheet = 0; $sheet < 3; $sheet++) {
            $member = 'xl/worksheets/sheet'.($sheet + 1).'.xml';
            $xml = $book->getFromName($member);
            if ($xml === false || ! preg_match('~\A(.*?)<sheetData(?:/>|>.*?</sheetData>)(.*)\z~s', $xml, $parts)) {
                throw new RuntimeException('Missing workbook sheet template');
            }
            $sheetPath = $directory.'/sheet-'.$sheet.'.xml';
            $sheets[$sheet] = ExportFiles::open($sheetPath, 'xb');
            $prefix = preg_replace('~<dimension ref="[^"]*"/>~', '', $parts[1]);
            ExportFiles::write($sheets[$sheet], $prefix.'<sheetData>');
            $endings[$sheet] = '</sheetData>'.$parts[2];
            $paths[$member] = $sheetPath;
        }

        $stringPath = $directory.'/strings.xml';
        $strings = ExportFiles::open($stringPath, 'xb');
        $paths['xl/sharedStrings.xml'] = $stringPath;
        $bytes = $stringIndex = 0;
        $rows = [0, 0, 0];
        try {
            ExportFiles::write($strings, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">');
            foreach (self::lines($directory.'/workbook.jsonl') as [$sheet, $depth, $values, $numeric]) {
                $number = ++$rows[$sheet];
                $outline = $depth === null ? '' : ' outlineLevel="'.$depth.'"';
                $xml = '<row r="'.$number.'"'.$outline.'>';
                foreach ($values as $column => $value) {
                    $reference = Coordinate::stringFromColumnIndex($column + 1).$number;
                    $style = $sheet === 0 && $number === 1 ? ' s="'.$headerStyle.'"' : '';
                    if ($numeric[$column]) {
                        $type = 'n';
                        $cell = sprintf('%.15g', ExportRenderer::excelNumber($value));
                    } else {
                        $type = 's';
                        $cell = (string) $stringIndex++;
                        $text = htmlspecialchars(StringHelper::controlCharacterPHP2OOXML($value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                        $text = '<si><t xml:space="preserve">'.$text.'</t></si>';
                        $bytes += strlen($text);
                        ApiError::require($bytes <= ExportFiles::ZIP_BYTES, 'LIMIT');
                        ExportFiles::write($strings, $text);
                    }
                    $xml .= '<c r="'.$reference.'" t="'.$type.'"'.$style.'><v>'.$cell.'</v></c>';
                }
                $xml .= '</row>';
                $bytes += strlen($xml);
                ApiError::require($bytes <= ExportFiles::ZIP_BYTES, 'LIMIT');
                ExportFiles::write($sheets[$sheet], $xml);
            }
            ExportFiles::write($strings, '</sst>');
            foreach ($sheets as $sheet => $file) {
                ExportFiles::write($file, $endings[$sheet]);
            }
        } finally {
            fclose($strings);
            foreach ($sheets as $file) {
                fclose($file);
            }
        }
        foreach ($paths as $member => $source) {
            ExportFiles::storageResult($book->addFile($source, $member, flags: ZipArchive::FL_OPEN_FILE_NOW | ZipArchive::FL_OVERWRITE));
        }
        ExportFiles::storageResult($book->close());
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
