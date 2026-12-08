<?php

namespace Tests\Feature\M4Blackbox;

use RuntimeException;
use SimpleXMLElement;
use Tests\Feature\M5Blackbox\Barrier;
use ZipArchive;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../M5Blackbox/Http.php';

/** @param array<string, mixed> $query */
function queueExport(string $view, string $format, array $query, int $actor = ADMIN): string
{
    $queued = post('/exports', ['view' => $view, 'query' => (object) $query, 'format' => $format,
        'paper' => null, 'archive' => null], actor: $actor, status: 202);
    expect($queued['status'])->toBe('queued');

    return '/exports/'.$queued['id'];
}

/** @return array<string, mixed> */
function completeExport(string $path, int $actor = ADMIN): array
{
    return workUntil(
        fn () => get($path, actor: $actor),
        fn (array $job) => in_array($job['status'], ['ready', 'failed'], true),
    );
}

/** @return list<list<string|null>> */
function csvRows(string $bytes): array
{
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $bytes);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, separator: ',', enclosure: '"', escape: '')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);

    return $rows;
}

/** @param list<list<string>> $rows */
function quotedCsv(array $rows): string
{
    $quoted = static fn (array $row): string => implode(',', array_map(
        static fn (string $cell): string => '"'.str_replace('"', '""', $cell).'"', $row
    ));

    return implode("\n", array_map($quoted, $rows))."\n";
}

/** @return array<string, list<array{cells: array<string, array{type: string, value: string}>, outline: int}>> */
function workbook(string $bytes): array
{
    $file = tmpfile();
    fwrite($file, $bytes);
    $zip = new ZipArchive;
    if ($zip->open(stream_get_meta_data($file)['uri']) !== true) {
        fclose($file);
        throw new RuntimeException('The export did not contain an XLSX package.');
    }

    try {
        $xml = static function (string $name) use ($zip): SimpleXMLElement {
            $content = $zip->getFromName($name);
            if ($content === false) {
                throw new RuntimeException("Workbook part absent: $name");
            }

            return new SimpleXMLElement($content, LIBXML_NONET);
        };
        $paths = [];
        foreach ($xml('xl/_rels/workbook.xml.rels')->Relationship as $relationship) {
            $target = (string) $relationship['Target'];
            $paths[(string) $relationship['Id']] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
        }
        $shared = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            foreach ($xml('xl/sharedStrings.xml')->si as $string) {
                $shared[] = (string) $string->t;
            }
        }
        $result = [];
        foreach ($xml('xl/workbook.xml')->sheets->sheet as $sheet) {
            $id = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $document = $xml($paths[$id]);
            $rows = [];
            foreach ($document->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $cell) {
                    expect(isset($cell->f))->toBeFalse();
                    $type = (string) $cell['t'];
                    $value = match ($type) {
                        's' => $shared[(int) $cell->v],
                        'inlineStr' => (string) $cell->is->t,
                        default => (string) $cell->v,
                    };
                    $column = rtrim((string) $cell['r'], '0123456789');
                    $cells[$column] = ['type' => $type, 'value' => $value];
                }
                $rows[] = ['cells' => $cells, 'outline' => (int) $row['outlineLevel']];
            }
            $result[(string) $sheet['name']] = $rows;
        }

        return $result;
    } finally {
        $zip->close();
        fclose($file);
    }
}

/**
 * @param  array{cells: array<string, array{type: string, value: string}>, outline: int}  $row
 * @return list<string>
 */
function workbookValues(array $row): array
{
    return array_column($row['cells'], 'value');
}

// M4 §§A/D, REP-04/05. Three details span two place groups and more than one screen page.
test('CSV and XLSX preserve filtered group order, Chinese headings, quantities and totals', function (): void {
    $fixture = seed();
    $unsafe = '  =SUM(1,2)';
    $fixture->sql('UPDATE item SET name = ? WHERE id = ?', [$unsafe, uid(ITEM)]);
    post('/receipts', receipt(A, qty: '7'), BASELINE);
    post('/receipts', receipt(B, qty: '13'), BASELINE);
    post('/lots', lot(430, '2026-10-31', '2026-10-31'), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '11', [allocation('11', 430)]), BASELINE);

    $columns = ['itemCode', 'itemName', 'place', 'baseUnit', 'available'];
    $headings = ['物品编号', '物品名称', '库位', '单位', '可用'];
    $query = ['columns' => $columns, 'groupBy' => ['place'], 'locationDetail' => true, 'asOf' => NOW];
    $flat = array_replace($query, ['columns' => implode(',', $columns), 'groupBy' => 'place', 'locationDetail' => 'true']);
    $browse = get('/browse/stock', $flat + ['limit' => 1]);
    expect($browse['rows'])->toHaveCount(1);
    expect($browse['nextCursor'])->toBeString();
    $last = get('/browse/stock', $flat + ['cursor' => $browse['nextCursor'], 'limit' => 2]);
    expect($last['rows'])->toHaveCount(2);
    expect($last['totals'])->toEqual($browse['totals']);
    expect($last['nextCursor'])->toBeNull();
    error(request('GET', path('/browse/stock', $flat + ['cursor' => $browse['nextCursor']]), actor: READER), 422, 'INVALID_FIELD', '/cursor');
    $preview = get('/exports/preview', ['view' => 'stock'] + $flat);
    expect(array_column($preview['columns'], 'label'))->toBe($headings);
    expect(array_column($preview['rows'], 'cells'))->toEqual(array_column([...$browse['rows'], ...$last['rows']], 'cells'));
    expect($preview['totals'])->toEqual($last['totals']);
    expect($preview['totals']['rowCount'])->toBe('3');
    expect(quantities($preview['totals'])['m2ea']['available'])->toBe('31');
    expect(array_map(fn (array $group) => quantities($group['totals'])['m2ea']['available'], $preview['groups']))
        ->toEqualCanonicalizing(['18', '13']);

    $details = array_map(fn (array $row) => array_map(fn (string $key) => $row['cells'][$key], $columns), $preview['rows']);
    $csvExport = queueExport('stock', 'csv', $query);
    $xlsxExport = queueExport('stock', 'xlsx', $query);

    foreach ([$csvExport, $xlsxExport] as $export) {
        $ready = completeExport($export);
        expect($ready)->toMatchArray(['status' => 'ready', 'progress' => 100, 'errorCode' => null]);
        expect($ready['manifest'])->toMatchArray(['rowCount' => '3', 'asOf' => NOW]);
        expect($ready['totals'])->toEqual($preview['totals']);
        $artifact = privateBytes($export.'/download');
        expect($ready['manifest']['digest'])->toBe(hash('sha256', $artifact));

        if ($export === $csvExport) {
            $escaped = array_map(static function (array $row) use ($unsafe): array {
                if ($row[1] === $unsafe) {
                    $row[1] = "'".$row[1];
                }

                return $row;
            }, $details);
            expect($artifact)->toBe(quotedCsv([$headings, ...$escaped]));
            $summaryRows = csvRows(privateBytes($export.'/summary'));
            $summaryHeaders = array_shift($summaryRows);
            $metricColumns = array_keys(array_filter($summaryHeaders ?? [], fn (?string $label) => str_starts_with($label ?? '', '可用')));
            expect($metricColumns)->toHaveCount(1);
            expect(array_column($summaryRows, $metricColumns[0]))->toEqualCanonicalizing(['18', '13', '31']);

            continue;
        }

        $sheets = workbook($artifact);
        expect(array_keys($sheets))->toEqualCanonicalizing(['数据', '合计', '导出说明']);
        expect(workbookValues($sheets['数据'][0]))->toBe($headings);
        $itemCodes = array_column($details, 0);
        $detailRows = array_values(array_filter($sheets['数据'], fn (array $row) => in_array($row['cells']['A']['value'] ?? null, $itemCodes, true)));
        expect(array_map(workbookValues(...), $detailRows))->toBe($details);
        foreach ($detailRows as $row) {
            expect($row['outline'])->toBe(1);
            expect($row['cells']['B']['type'])->toBeIn(['s', 'inlineStr', 'str']);
            expect($row['cells']['E']['type'])->toBeIn(['', 'n']);
        }
        expect(array_merge(...array_map(workbookValues(...), $sheets['合计'])))->toContain('31');
    }
})->group(GROUP);

// D-069 M4-02. Both values fit the ledger's 6 fractional places and <10^15 magnitude.
test('Excel precision is explicit while CSV preserves the full ledger decimal', function (string $qty, bool $fits): void {
    $fixture = seed();
    weightedItem($fixture);
    post('/receipts', ['lines' => [line(WEIGHT, $qty, entryUnit: 'm4kg') + ['to' => uid(A)]]], BASELINE);
    $query = ['itemId' => uid(WEIGHT), 'columns' => ['baseUnit', 'available'], 'asOf' => NOW];
    $xlsx = queueExport('stock', 'xlsx', $query);
    $status = completeExport($xlsx);
    if ($fits) {
        expect($status['status'])->toBe('ready');
        $book = workbook(privateBytes($xlsx.'/download'));
        $cell = $book['数据'][1]['cells']['B'];
        expect($cell['type'])->toBeIn(['', 'n']);
        expect(sprintf('%.15g', (float) $cell['value']))->toBe($qty);
    } else {
        expect($status)->toMatchArray(['status' => 'failed', 'errorCode' => 'LIMIT', 'manifest' => null, 'downloadUrl' => null]);
        error(request('GET', $xlsx.'/download'), 404, 'NOT_FOUND');
    }

    $csv = queueExport('stock', 'csv', $query);
    expect(completeExport($csv)['status'])->toBe('ready');
    expect(csvRows(privateBytes($csv.'/download')))->toBe([['单位', '可用'], ['m4kg', $qty]]);
})->with([
    '15 significant digits' => ['999999999.123456', true],
    '16 significant digits' => ['1000000000.123456', false],
])->group(GROUP);

// M4 §D. Revoking just report authority preserves the cookie and local browse read.
test('export execution denies a queued request when its frozen report grant is revoked', function (): void {
    seed();
    $query = ['placeId' => uid(A), 'asOf' => NOW];
    $export = queueExport('stock', 'csv', $query, WEST);
    error(request('GET', $export.'/download', actor: WEST), 409, 'FILE_PENDING');
    error(request('GET', $export, actor: READER), 404, 'NOT_FOUND');

    grants(WEST, [A => ['read']]);
    expect(get('/browse/stock', ['placeId' => uid(A)], WEST)['rows'])->toBe([]);
    error(request('POST', '/exports', ['view' => 'stock', 'query' => $query, 'format' => 'csv',
        'paper' => null, 'archive' => null], WEST), 403, 'FORBIDDEN');
    worker();
    grants(WEST, [A => ['read', 'report']]);
    expect(get($export, actor: WEST))->toMatchArray(['status' => 'failed', 'errorCode' => 'FORBIDDEN',
        'manifest' => null, 'downloadUrl' => null, 'summaryUrl' => null]);
    error(request('GET', $export.'/download', actor: WEST), 404, 'NOT_FOUND');
    error(request('GET', $export.'/summary', actor: WEST), 404, 'NOT_FOUND');

    $retry = post($export.'/retry', [], actor: WEST, status: 202);
    $ready = completeExport('/exports/'.$retry['id'], WEST);
    $retryOf = basename($export);
    expect($ready)->toMatchArray(['status' => 'ready', 'retryOf' => $retryOf]);
    expect($ready['id'])->not->toBe($retryOf);
})->group(GROUP);

// D-057. A new valid session can see the result but cannot stand in for the captured session.
test('the captured session ending before execution fails the export even with another valid session', function (): void {
    $fixture = seed();
    $export = queueExport('stock', 'csv', ['placeId' => uid(A), 'asOf' => NOW], WEST);
    ok(request('DELETE', '/session', actor: WEST, headers: clock()), 200);
    error(request('GET', '/session', actor: WEST, headers: clock()), 401, 'UNAUTHENTICATED');

    $newSession = 160;
    [$session, $csrf] = tokens($newSession);
    $fixture->sql("INSERT INTO auth_session VALUES (?,?,1,?,'2027-01-01Z')",
        [hash('sha256', $session), uid(WEST), hash('sha256', $csrf)]);
    expect(get('/session', actor: $newSession)['accountId'])->toBe(uid(WEST));
    $failed = completeExport($export, $newSession);
    expect($failed)->toMatchArray(['status' => 'failed', 'errorCode' => 'UNAUTHENTICATED',
        'manifest' => null, 'downloadUrl' => null]);
    error(request('GET', $export.'/download', actor: $newSession), 404, 'NOT_FOUND');
})->group(GROUP);

test('publication rechecks a grant revoked after the export was rendered', function (): void {
    $fixture = seed();
    $export = queueExport('stock', 'csv', ['placeId' => uid(A), 'asOf' => NOW], WEST);
    $jobId = (string) $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [basename($export)])[0]['outbox_id'];
    $gate = 9440;
    $barrier = new Barrier($gate);
    $process = $log = null;
    try {
        $barrier->hold(function () use ($barrier, $export, $jobId, $gate, &$process, &$log): void {
            [$process, $log] = startWorker(NOW, ['P3B_WORKER_GATE_BEFORE_PUBLISH' => (string) $gate], $jobId);
            // The worker starts a separate renderer before reaching this gate.
            $barrier->pid(waitSeconds: 10);
            expect(get($export, actor: WEST))->toMatchArray(['status' => 'running', 'manifest' => null]);
            error(request('GET', $export.'/download', actor: WEST), 409, 'FILE_PENDING');
            grants(WEST, [A => ['read']]);
        });
    } finally {
        if (is_resource($process)) {
            finishWorker($process, $log);
        }
    }

    grants(WEST, [A => ['read', 'report']]);
    expect(get($export, actor: WEST))->toMatchArray(['status' => 'failed', 'errorCode' => 'FORBIDDEN',
        'manifest' => null, 'downloadUrl' => null, 'summaryUrl' => null]);
    error(request('GET', $export.'/download', actor: WEST), 404, 'NOT_FOUND');
    error(request('GET', $export.'/summary', actor: WEST), 404, 'NOT_FOUND');
})->group(GROUP);

test('download and CSV summary recheck a cross-scope dependency outside the selected place', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '7'), BASELINE);
    post('/transfers', ['lines' => [
        line(ITEM, '4') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]]);
    grants(WEST, [A => ['read', 'report'], B => ['read', 'report']]);

    $export = queueExport('movements', 'csv', ['placeId' => uid(A), 'kind' => 'transfer', 'asOf' => NOW], WEST);
    $ready = completeExport($export, WEST);
    expect($ready['status'])->toBe('ready');
    expect($ready['manifest']['rowCount'])->toBe('1');
    $bytes = privateBytes($export.'/download', WEST);
    $summary = privateBytes($export.'/summary', WEST);
    error(request('GET', $export.'/download', actor: READER), 404, 'NOT_FOUND');

    grants(WEST, [A => ['read', 'report'], B => ['read']]);
    error(request('GET', $export.'/download', actor: WEST), 404, 'NOT_FOUND');
    error(request('GET', $export.'/summary', actor: WEST), 404, 'NOT_FOUND');

    grants(WEST, [A => ['read', 'report'], B => ['read', 'report']]);
    expect(privateBytes($export.'/download', WEST))->toBe($bytes);
    expect(privateBytes($export.'/summary', WEST))->toBe($summary);
    expect(get($export, actor: WEST)['manifest'])->toEqual($ready['manifest']);
})->group(GROUP);
