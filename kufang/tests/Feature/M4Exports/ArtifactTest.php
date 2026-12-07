<?php

use App\Domain\Exports\ExportFiles;
use App\Domain\Exports\ExportRenderer;
use App\Domain\Exports\ExportTable;
use App\Domain\Shared\ApiError;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

function m4ExportFixture(string $quantity = '-123456789.123456'): ExportTable
{
    $total = [
        'rowCount' => '1', 'itemCount' => '1',
        'byUnit' => [['baseUnit' => '千克', 'quantities' => ['closing' => $quantity]]],
    ];

    return new ExportTable([
        'view' => 'reconciliation', 'query' => ['groupBy' => ['item', 'baseUnit']],
        'asOf' => '2026-08-01T23:04:05.000000Z', 'restrictions' => [['label' => '可导出范围', 'value' => '合成库位']],
        'columns' => [
            ['key' => 'itemName', 'label' => '物品名称', 'type' => 'text'],
            ['key' => 'baseUnit', 'label' => '单位', 'type' => 'text'],
            ['key' => 'note', 'label' => '备注', 'type' => 'text'],
            ['key' => 'closing', 'label' => '期末', 'type' => 'quantity'],
        ],
        'rows' => [[
            'id' => 'synthetic', 'groupKey' => ['synthetic', '千克'],
            'cells' => ['itemName' => '　 =合成"测试', 'baseUnit' => '千克', 'note' => 'https://example.test/synthetic', 'closing' => $quantity],
        ]],
        'groups' => [
            ['key' => ['synthetic'], 'label' => '合成物品', 'labels' => ['合成物品'], 'totals' => $total],
            ['key' => ['synthetic', '千克'], 'label' => '合成物品 / 千克', 'labels' => ['合成物品', '千克'], 'totals' => $total],
        ],
        'totals' => $total,
    ]);
}

/** @param array{includeAttachments: bool}|null $archive
 * @return array{ExportFiles, array<string, mixed>}
 */
function m4ExportArtifact(string $format, string $quantity = '-123456789.123456', ?array $archive = null): array
{
    $files = new ExportFiles(uid(89_000));

    try {
        $rendered = ExportRenderer::render($files, m4ExportFixture($quantity), [
            'view' => 'reconciliation', 'query' => ['groupBy' => ['item', 'baseUnit']],
            'format' => $format, 'paper' => ['size' => 'a4', 'orientation' => 'landscape'], 'archive' => $archive,
        ], []);

        return [$files, $rendered];
    } catch (Throwable $error) {
        $files->cleanup();
        throw $error;
    }
}

it('writes exact quoted CSV bytes, preserves numeric text and hashes both outputs', function () {
    [$files, $result] = m4ExportArtifact('csv');
    try {
        $primary = file_get_contents($result['primary']['path']);
        $summary = file_get_contents($result['summary']['path']);
        expect($primary)->toBe("\"物品名称\",\"单位\",\"备注\",\"期末\"\n\"'　 =合成\"\"测试\",\"千克\",\"https://example.test/synthetic\",\"-123456789.123456\"\n")
            ->and($summary)->toContain('"分组小计","合成物品","千克","1","","","1","","千克","-123456789.123456"')
            ->and($summary)->toContain('"总计","","","1","","","1","","千克","-123456789.123456"')
            ->and($result['manifest']['rowCount'])->toBe('1')
            ->and($result['manifest']['digest'])->toBe(hash('sha256', $primary))
            ->and($result['manifest']['summaryDigest'])->toBe(hash('sha256', $summary));
    } finally {
        $files->cleanup();
    }
});

it('escapes every CSV formula delimiter including after whitespace', function (string $raw) {
    expect(ExportRenderer::csvText($raw))->toBe("'".$raw);
})->with(['=A', ' +B', ' -C', '　@D', "\tE", " \rF", "　\nG"]);

it('writes explicit XLSX text, safe relative links, two outline levels and exact numeric cells', function () {
    [$files, $result] = m4ExportArtifact('xlsx', archive: ['includeAttachments' => true]);
    $zip = new ZipArchive;
    try {
        expect($zip->open($result['primary']['path']))->toBeTrue()
            ->and($zip->getFromName('attachments.json'))->toBe("{\"attachments\":[]}\n");
        $bytes = $zip->getFromName('report.xlsx');
        $index = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($index['entries']['report.xlsx'])->toBe(hash('sha256', $bytes))
            ->and($result['manifest']['digest'])->toBe(hash_file('sha256', $result['primary']['path']));
        file_put_contents($files->path('read.xlsx'), $bytes);
        $book = (new Xlsx)->load($files->path('read.xlsx'));
        $sheet = $book->getSheetByName('数据');
        expect($book->getSheetNames())->toBe(['数据', '合计', '导出说明'])
            ->and($sheet->getCell('A2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('A2')->getValue())->toBe('　 =合成"测试')
            ->and($sheet->getCell('C2')->getHyperlink()->getUrl())->toBe('')
            ->and($sheet->getCell('D2')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($sheet->getCell('D2')->getValue())->toBe(-123456789.123456)
            ->and($sheet->getRowDimension(2)->getOutlineLevel())->toBe(2)
            ->and($sheet->getRowDimension(3)->getOutlineLevel())->toBe(1)
            ->and($book->getSheetByName('导出说明')->getCell('A5')->getHyperlink()->getUrl())->toBe('attachments.json');
        $book->disconnectWorksheets();
    } finally {
        $zip->close();
        $files->cleanup();
    }
});

it('fails XLSX when 15 significant digits cannot round-trip and preserves those exact bytes in CSV', function () {
    expect(ExportRenderer::excelNumber('123456789012345'))->toBe(123456789012345);
    expect(fn () => m4ExportArtifact('xlsx', '1234567890123456'))->toThrow(ApiError::class, 'LIMIT');
    [$files, $result] = m4ExportArtifact('csv', '1234567890123456');
    try {
        expect(file_get_contents($result['primary']['path']))->toContain('"1234567890123456"');
    } finally {
        $files->cleanup();
    }
});

it('renders a private A4 landscape PDF and retains exact signed decimal text in the render input', function () {
    [$files, $result] = m4ExportArtifact('pdf', '-1234567890123456.123456');
    try {
        $bytes = file_get_contents($result['primary']['path']);
        expect($bytes)->toStartWith('%PDF-')
            ->and($bytes)->toContain('/MediaBox [ 0 0 841.89 595.28 ]')
            ->and(hash('sha256', $bytes))->toBe($result['manifest']['digest'])
            ->and(file_get_contents($files->path('render.jsonl')))->toContain('-1234567890123456.123456');
    } finally {
        $files->cleanup();
    }
});

it('expands compound quantity cells into adjacent sorted base unit columns in preview and CSV', function () {
    $projection = [
        'view' => 'movements', 'query' => ['layout' => 'records', 'groupBy' => []], 'groups' => [],
        'asOf' => '2026-08-01T23:04:05.000000Z', 'restrictions' => [],
        'columns' => [['key' => 'touched', 'label' => '流动数量', 'type' => 'quantity']],
        'rows' => [
            ['id' => '1', 'cells' => ['touched' => '5.5'], 'quantityUnits' => ['kg']],
            ['id' => '2', 'cells' => ['touched' => [['baseUnit' => 'kg', 'quantity' => '4.2'], ['baseUnit' => 'ea', 'quantity' => '3']]]],
        ],
        'totals' => ['rowCount' => '2', 'byUnit' => [
            ['baseUnit' => 'kg', 'quantities' => ['touched' => '9.7']], ['baseUnit' => 'ea', 'quantities' => ['touched' => '3']],
        ]],
    ];
    $preview = ExportTable::preview($projection);
    expect(array_column($preview['columns'], 'label'))->toBe(['流动数量（ea）', '流动数量（kg）'])
        ->and(array_values($preview['rows'][0]['cells']))->toBe([null, '5.5'])
        ->and(array_values($preview['rows'][1]['cells']))->toBe(['3', '4.2']);
    $files = new ExportFiles(uid(89_001));
    try {
        $artifacts = ExportRenderer::render($files, new ExportTable($projection), [
            'view' => 'movements', 'query' => [], 'format' => 'csv', 'archive' => null,
        ], []);
        expect(file_get_contents($artifacts['primary']['path']))->toBe("\"流动数量（ea）\",\"流动数量（kg）\"\n\"\",\"5.5\"\n\"3\",\"4.2\"\n");
    } finally {
        $files->cleanup();
    }
});

it('fails safely at the printable row and page ceilings', function () {
    $projection = m4ExportFixture()->result;
    $files = new ExportFiles(uid(89_002));
    try {
        $request = [
            'view' => 'reconciliation', 'query' => [], 'format' => 'pdf', 'archive' => null,
            'paper' => ['size' => 'letter', 'orientation' => 'portrait'],
        ];
        $tooMany = $projection;
        $tooMany['rows'] = array_fill(0, 251, $projection['rows'][0]);
        expect(fn () => ExportRenderer::render($files, new ExportTable($tooMany), $request, []))->toThrow(ApiError::class, 'LIMIT');
        $projection['rows'][0]['cells']['note'] = str_repeat("合成备注\n", 2500);
        expect(fn () => ExportRenderer::render($files, new ExportTable($projection), $request, []))->toThrow(ApiError::class, 'LIMIT');
    } finally {
        $files->cleanup();
    }
});

it('writes site time with its actual offset for both sides of a fall-back overlap', function () {
    $projection = [
        'view' => 'movements', 'query' => [], 'groups' => [], 'asOf' => '2026-11-01T07:00:00.000000Z',
        'restrictions' => [], 'columns' => [['key' => 'effectiveAt', 'label' => '生效时间', 'type' => 'instant']],
        'rows' => [
            ['id' => '1', 'cells' => ['effectiveAt' => '2026-11-01T05:30:00.123456Z']],
            ['id' => '2', 'cells' => ['effectiveAt' => '2026-11-01T06:30:00.123456Z']],
        ],
        'totals' => ['rowCount' => '2', 'byUnit' => []],
    ];
    $files = new ExportFiles(uid(89_003));
    try {
        $result = ExportRenderer::render($files, new ExportTable($projection), [
            'view' => 'movements', 'query' => [], 'format' => 'csv', 'archive' => null,
        ], []);
        expect(file_get_contents($result['primary']['path']))->toBe(
            "\"生效时间\"\n\"2026-11-01 01:30:00.123456 -04:00（纽约时间）\"\n\"2026-11-01 01:30:00.123456 -05:00（纽约时间）\"\n");
    } finally {
        $files->cleanup();
    }
});

it('includes exactly 100000 XLSX cells and refuses the next cell', function () {
    $columns = [];
    $cells = [];
    for ($column = 0; $column < 20; $column++) {
        $key = 'synthetic'.$column;
        $columns[] = ['key' => $key, 'label' => $key, 'type' => 'text'];
        $cells[$key] = 'text';
    }
    $result = m4ExportFixture()->result;
    $result['query']['groupBy'] = [];
    $result['groups'] = [];
    $result['columns'] = $columns;
    $result['rows'] = array_fill(0, 4998, ['cells' => $cells]);
    $result['restrictions'][] = ['label' => '合成限制', 'value' => '最后一格'];
    $table = new ExportTable($result, 'xlsx');
    expect((count($result['rows']) + 1) * count($columns) + count($table->summaryHeadings())
        + array_sum(array_map(count(...), iterator_to_array($table->summaryRows()))) + count($table->restrictions()))->toBe(100000);

    $request = ['view' => 'reconciliation', 'query' => ['groupBy' => []], 'format' => 'xlsx', 'archive' => null];
    $exact = new ExportFiles(uid(89_100));
    $over = new ExportFiles(uid(89_101));
    try {
        expect(ExportRenderer::render($exact, $table, $request, [])['primary']['bytes'])->toBeGreaterThan(0);
        $result['restrictions'][] = ['label' => '合成限制', 'value' => '多一格'];
        expect(fn () => ExportRenderer::render($over, new ExportTable($result, 'xlsx'), $request, []))->toThrow(ApiError::class, 'LIMIT')
            ->and(is_file($over->path('report.xlsx')))->toBeFalse();
    } finally {
        $exact->cleanup();
        $over->cleanup();
    }
});

it('includes exactly 32 MiB of CSV data and refuses the next byte', function () {
    $result = m4ExportFixture()->result;
    $result['query']['groupBy'] = [];
    $result['groups'] = [];
    $result['columns'] = [['key' => 'note', 'label' => 'note', 'type' => 'text']];
    $result['rows'] = array_fill(0, 511, ['cells' => ['note' => str_repeat('a', 65536)]]);
    $remaining = ExportFiles::TABLE_BYTES - strlen("\"note\"\n") - 511 * (65536 + 3) - 3;
    $result['rows'][] = ['cells' => ['note' => str_repeat('a', $remaining)]];
    $table = new ExportTable($result, 'csv');
    $request = ['view' => 'reconciliation', 'query' => ['groupBy' => []], 'format' => 'csv', 'archive' => null];
    $exact = new ExportFiles(uid(89_102));
    $over = new ExportFiles(uid(89_103));
    try {
        expect(ExportRenderer::render($exact, $table, $request, [])['primary']['bytes'])->toBe(ExportFiles::TABLE_BYTES);
        $result['rows'][511]['cells']['note'] .= 'a';
        expect(fn () => ExportRenderer::render($over, new ExportTable($result, 'csv'), $request, []))->toThrow(ApiError::class, 'LIMIT');
    } finally {
        $exact->cleanup();
        $over->cleanup();
    }
});
