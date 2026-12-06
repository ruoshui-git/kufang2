<?php

use App\Domain\Media\Media;
use App\Domain\Shared\Wire;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Backend\Fixture as IntakeFixture;

/** @param array<string, mixed> $query
 * @return array<string, mixed>
 */
function m4ExportRequest(string $format = 'csv', string $view = 'stock', array $query = []): array
{
    return [
        'view' => $view, 'query' => (object) ($query + ['placeId' => uid(Fixture::ROOM)]),
        'format' => $format, 'paper' => null, 'archive' => null,
    ];
}

/** @param array<string, mixed>|string|null $body
 * @param  array<string, string>  $headers
 * @return array{int, array<string, mixed>, list<string>}
 */
function m4ExportSend(string $method, string $path, array|string|null $body = null, int $actor = Fixture::WEST, array $headers = []): array
{
    return send($method, $path, $body, $actor, $headers + ['X-P3A-Clock' => Fixture::NOW]);
}

function m4ExportSeed(): Fixture
{
    $fixture = new Fixture;
    $fixture->reset();
    $fixture->sql('UPDATE item SET name = ? WHERE id = ?', [' =合成"物品', uid(Fixture::PLAIN)]);
    data(m4ExportSend('POST', '/receipts', [
        'effectiveAt' => null,
        'lines' => [[
            'itemId' => uid(Fixture::PLAIN), 'entryUnit' => 'm2ea', 'qty' => '8', 'to' => uid(Fixture::ROOM),
            'allocations' => [['qty' => '8', 'lotId' => null, 'unitId' => null]],
        ]],
    ]));

    return $fixture;
}

function m4ExportOutbox(Fixture $fixture, string $id): string
{
    return (string) $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$id])[0]['outbox_id'];
}

/** @param array<string, string> $environment */
function m4ExportWorker(Fixture $fixture, string $id, array $environment = []): void
{
    $process = new Process(workerCommand(m4ExportOutbox($fixture, $id)), env: workerEnvironment($environment + [
        'P3B_WORKER_CLOCK' => Fixture::LATER,
    ]), timeout: 35);
    $process->mustRun();
}

it('uses the same scoped browse for preview and final CSV, and protects queued and ready output', function () {
    $fixture = m4ExportSeed();
    $query = ['columns' => ['itemName', 'baseUnit', 'available'], 'groupBy' => ['baseUnit']];
    $flat = '?placeId='.uid(Fixture::ROOM).'&columns=itemName,baseUnit,available&groupBy=baseUnit';
    $browse = data(m4ExportSend('GET', '/browse/stock'.$flat), 200);
    $preview = data(m4ExportSend('GET', '/exports/preview?view=stock&'.substr($flat, 1)), 200);
    expect($preview['totals'])->toBe($browse['totals'])
        ->and(array_column($preview['columns'], 'label'))->toBe(['物品名称', '单位', '可用'])
        ->and(array_column($preview['restrictions'], 'label'))->toContain('可导出范围');

    $body = m4ExportRequest(query: $query);
    $key = ['Idempotency-Key' => uid(82_001)];
    $id = data(m4ExportSend('POST', '/exports', $body, headers: $key), 202)['id'];
    [$status, $receipt, $headers] = m4ExportSend('POST', '/exports', $body, headers: $key);
    expect($status)->toBe(202)->and($receipt['data']['id'])->toBe($id)
        ->and(array_map('strtolower', $headers))->toContain('idempotency-replayed: true');
    assertError(m4ExportSend('POST', '/exports', array_replace($body, ['format' => 'xlsx']), headers: $key), 409, 'KEY_CONFLICT');
    assertError(m4ExportSend('GET', "/exports/$id/download"), 409, 'FILE_PENDING');
    assertError(m4ExportSend('GET', "/exports/$id", actor: Fixture::ADMIN), 404, 'NOT_FOUND');
    assertError(m4ExportSend('POST', "/exports/$id/retry", '{}'), 409, 'DEPENDENCY');
    expect(data(m4ExportSend('GET', '/exports'), 200)['rows'][0]['id'])->toBe($id);

    m4ExportWorker($fixture, $id);
    $ready = data(m4ExportSend('GET', "/exports/$id"), 200);
    [$code, $csv, $headers] = sendRaw('GET', $ready['downloadUrl'], null, Fixture::WEST);
    [$summaryCode, $summary] = sendRaw('GET', $ready['summaryUrl'], null, Fixture::WEST);
    expect($ready['status'])->toBe('ready')->and($ready['progress'])->toBe(100)->and($ready['attempt'])->toBe(1)
        ->and($ready['totals'])->toEqual($browse['totals'])->and($ready['manifest']['rowCount'])->toBe('1')
        ->and($code)->toBe(200)->and($summaryCode)->toBe(200)
        ->and($ready['manifest']['digest'])->toBe(hash('sha256', $csv))
        ->and($ready['manifest']['summaryDigest'])->toBe(hash('sha256', $summary))
        ->and($csv)->toStartWith("\"物品名称\",\"单位\",\"可用\"\n")
        ->and($csv)->toContain('合成""物品')
        ->and(implode("\n", $headers))->toContain('no-store');

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'report'", [uid(Fixture::WEST)]);
    assertError(m4ExportSend('GET', "/exports/$id/download"), 404, 'NOT_FOUND');
    assertError(m4ExportSend('GET', "/exports/$id/summary"), 404, 'NOT_FOUND');
    assertError(m4ExportSend('POST', '/exports', $body, headers: $key), 404, 'NOT_FOUND');
    expect(data(m4ExportSend('GET', '/exports'), 200)['rows'])->toBe([]);
});

it('fails the whole export if a cross-scope transfer endpoint loses report capability', function () {
    $fixture = m4ExportSeed();
    $body = m4ExportRequest(view: 'movements', query: ['kind' => 'transfer']);
    $fixture->grant(Fixture::WEST, ['read', 'report'], Fixture::EAST_TEMPLE);
    $posted = data(m4ExportSend('POST', '/transfers', [
        'effectiveAt' => null,
        'lines' => [[
            'itemId' => uid(Fixture::PLAIN), 'entryUnit' => 'm2ea', 'qty' => '2',
            'from' => uid(Fixture::ROOM), 'to' => uid(Fixture::OTHER_ROOM), 'condition' => 'fit',
            'allocations' => [['qty' => '2', 'lotId' => null, 'unitId' => null]],
        ]],
    ], Fixture::ADMIN));
    expect($posted['eventId'])->not->toBeNull();
    $id = data(m4ExportSend('POST', '/exports', $body), 202)['id'];
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND place_id = ? AND name = 'report'", [
        uid(Fixture::WEST), uid(Fixture::EAST_TEMPLE),
    ]);
    m4ExportWorker($fixture, $id);
    expect($fixture->sql('SELECT state, error_code FROM outbox WHERE id = ?', [m4ExportOutbox($fixture, $id)])[0])
        ->toBe(['state' => 'failed', 'error_code' => 'FORBIDDEN']);
    assertError(m4ExportSend('GET', "/exports/$id/download"), 404, 'NOT_FOUND');
});

it('uses the captured session, then allows a new keyed retry with the same frozen scope after sign-in', function () {
    $fixture = m4ExportSeed();
    $id = data(m4ExportSend('POST', '/exports', m4ExportRequest()), 202)['id'];
    $fixture->sql('DELETE FROM auth_session WHERE account_id = ?', [uid(Fixture::WEST)]);
    m4ExportWorker($fixture, $id);
    expect($fixture->sql('SELECT state, error_code FROM outbox WHERE id = ?', [m4ExportOutbox($fixture, $id)])[0])
        ->toBe(['state' => 'failed', 'error_code' => 'UNAUTHENTICATED']);

    $token = str_repeat('z', 32);
    $csrf = str_repeat('w', 32);
    $fixture->sql("INSERT INTO auth_session VALUES (?,?,1,?,'2027-01-01Z')", [
        hash('sha256', $token), uid(Fixture::WEST), hash('sha256', $csrf),
    ]);
    $headers = [
        'Cookie' => 'kufang_session='.Wire::base64url($token),
        'X-CSRF-Token' => Wire::base64url($csrf),
        'Idempotency-Key' => uid(82_003),
    ];
    $retry = data(m4ExportSend('POST', "/exports/$id/retry", '{}', headers: $headers), 202)['id'];
    expect(data(m4ExportSend('POST', "/exports/$id/retry", '{}', headers: $headers), 202)['id'])->toBe($retry);
    m4ExportWorker($fixture, $retry);
    $ready = data(m4ExportSend('GET', "/exports/$retry", headers: $headers), 200);
    expect($ready['status'])->toBe('ready')->and($ready['retryOf'])->toBe($id);
    expect($fixture->sql('SELECT DISTINCT scope::text FROM m4_export_job ORDER BY 1'))->toHaveCount(1);
});

it('rejects hidden selectors, missing report capability and unsupported presentation input', function () {
    m4ExportSeed();
    assertError(m4ExportSend('GET', '/exports/preview?view=stock&placeId='.uid(Fixture::OTHER_ROOM)), 404, 'NOT_FOUND');
    assertError(m4ExportSend('GET', '/exports/preview?view=stock&placeId='.uid(Fixture::OTHER_ROOM), actor: Fixture::EAST), 403, 'FORBIDDEN');
    assertError(m4ExportSend('GET', '/exports/preview?view=stock&limit=100'), 422, 'INVALID_FIELD', '/limit');
    assertError(m4ExportSend('POST', '/exports', m4ExportRequest(query: ['cursor' => null])), 422, 'INVALID_FIELD', '/query/cursor');
    assertError(m4ExportSend('POST', '/exports', array_replace(m4ExportRequest(), ['paper' => ['size' => 'letter', 'orientation' => 'portrait']])),
        422, 'INVALID_FIELD', '/paper');
});

it('rejects workbook media, renamed macro-looking packages and oversize evidence at current intake', function () {
    $fixture = new IntakeFixture;
    $path = tempnam(sys_get_temp_dir(), 'synthetic-m4');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<Types><Override ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/></Types>');
    $zip->addFromString('xl/vbaProject.bin', 'inert synthetic fixture');
    $zip->close();
    $bytes = file_get_contents($path);
    unlink($path);
    foreach (['application/vnd.ms-excel.sheet.macroenabled.12', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'image/png'] as $type) {
        assertError($fixture->send('/evidence', $bytes, ['Content-Type' => $type, 'X-Content-Sha256' => hash('sha256', $bytes)]), 415, 'UNSUPPORTED_MEDIA');
    }
    $large = str_repeat('x', 16 * 1024 * 1024 + 1);
    assertError($fixture->send('/evidence', $large, ['Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $large)]), 413, 'LIMIT');
});

it('archives one original for two authorized associations and excludes the hidden attachment', function () {
    $fixture = m4ExportSeed();
    $original = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGPwrdsIAAKYAX0NqDTzAAAAAElFTkSuQmCC', true);
    $digest = hash('sha256', $original);
    Media::durable($original, $digest);
    $fixture->sql("INSERT INTO blob VALUES (?, ?, 'image/png', ?)", [$digest, strlen($original), Fixture::NOW]);
    foreach ([[82_010, Fixture::ROOM, 'cover'], [82_011, Fixture::ROOM, 'gallery'], [82_012, Fixture::OTHER_ROOM, 'gallery']] as [$attachment, $place, $role]) {
        $fixture->sql('INSERT INTO attachment (id, digest, item_id, place_id, role, required, filename)
            VALUES (?, ?, ?, ?, ?, false, ?)', [
            uid($attachment), $digest, uid(Fixture::PLAIN), uid($place), $role, '合成附件 '.$attachment.'.png',
        ]);
    }
    $body = array_replace(m4ExportRequest(), ['archive' => ['includeAttachments' => true]]);
    $id = data(m4ExportSend('POST', '/exports', $body), 202)['id'];
    m4ExportWorker($fixture, $id);
    $job = data(m4ExportSend('GET', "/exports/$id"), 200);
    expect($job['status'])->toBe('ready');
    [$code, $bytes] = sendRaw('GET', $job['downloadUrl'], null, Fixture::WEST);
    expect($code)->toBe(200)->and(hash('sha256', $bytes))->toBe($job['manifest']['digest']);
    $path = tempnam(sys_get_temp_dir(), 'm4-export-archive');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    try {
        expect($zip->open($path))->toBeTrue()->and($zip->numFiles)->toBe(5);
        $index = json_decode($zip->getFromName('attachments.json'), true, flags: JSON_THROW_ON_ERROR);
        expect(array_column($index['attachments'], 'id'))->toBe([uid(82_010), uid(82_011)])
            ->and(array_unique(array_column($index['attachments'], 'entry')))->toBe(['originals/'.$digest.'.png'])
            ->and($zip->getFromName('originals/'.$digest.'.png'))->toBe($original);
        $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($manifest['entries']['originals/'.$digest.'.png'])->toBe($digest)
            ->and($manifest['digest'])->toBe(hash('sha256', $zip->getFromName('report.csv')));
    } finally {
        $zip->close();
        unlink($path);
    }
    $fixture->sql('UPDATE attachment SET detached = true WHERE id = ?', [uid(82_011)]);
    assertError(m4ExportSend('GET', "/exports/$id/download"), 404, 'NOT_FOUND');
    assertError(m4ExportSend('GET', "/exports/$id/summary"), 404, 'NOT_FOUND');
});

it('fails a ZIP containing a missing authorized original and releases its pending pin', function () {
    $fixture = m4ExportSeed();
    $digest = hash('sha256', 'synthetic original absent from private storage');
    $fixture->sql("INSERT INTO blob VALUES (?, 45, 'application/pdf', ?)", [$digest, Fixture::NOW]);
    $fixture->sql("INSERT INTO attachment (id, digest, item_id, place_id, role, required, filename)
        VALUES (?, ?, ?, ?, 'manual', false, '合成说明.pdf')", [uid(82_013), $digest, uid(Fixture::PLAIN), uid(Fixture::ROOM)]);
    $body = array_replace(m4ExportRequest(), ['archive' => ['includeAttachments' => true]]);
    $id = data(m4ExportSend('POST', '/exports', $body), 202)['id'];
    expect($fixture->sql('SELECT digest FROM m4_media_archive_pin WHERE export_id = ?', [$id]))->toBe([['digest' => $digest]]);
    m4ExportWorker($fixture, $id);
    $job = data(m4ExportSend('GET', "/exports/$id"), 200);
    expect($job)->toMatchArray(['status' => 'failed', 'errorCode' => 'FILE_REQUIRED', 'manifest' => null, 'downloadUrl' => null]);
    expect($fixture->sql('SELECT digest FROM m4_media_archive_pin WHERE export_id = ?', [$id]))->toBe([]);
    assertError(m4ExportSend('GET', "/exports/$id/download"), 404, 'NOT_FOUND');
});

it('cannot publish with a superseded lease and publishes one effect with the successor', function () {
    $fixture = m4ExportSeed();
    $id = data(m4ExportSend('POST', '/exports', m4ExportRequest()), 202)['id'];
    $outbox = m4ExportOutbox($fixture, $id);
    $gate = 82_014;
    $fixture->sql('SELECT pg_advisory_lock(1345536257, ?)', [$gate]);
    $process = new Process(workerCommand($outbox), env: workerEnvironment([
        'P3B_WORKER_CLOCK' => Fixture::LATER, 'P3B_WORKER_GATE_BEFORE_PUBLISH' => (string) $gate,
    ]), timeout: 35);
    $process->start();
    try {
        $deadline = microtime(true) + 15;
        do {
            $waiting = (int) $fixture->sql("SELECT count(*) AS total FROM pg_locks
                WHERE locktype = 'advisory' AND classid = 1345536257 AND objid = ? AND NOT granted", [$gate])[0]['total'];
            if ($waiting > 0 || ! $process->isRunning()) {
                break;
            }
            usleep(25_000);
        } while (microtime(true) < $deadline);
        expect($waiting)->toBe(1);
        $export = data(m4ExportSend('GET', "/exports/$id"), 200);
        expect($export)->toMatchArray(['status' => 'running', 'progress' => 90, 'attempt' => 1, 'manifest' => null]);
        $fixture->sql("UPDATE outbox SET lease_token = ?, lease_until = '2026-10-15T16:00:59Z' WHERE id = ?", [uid(82_015), $outbox]);
    } finally {
        $fixture->sql('SELECT pg_advisory_unlock(1345536257, ?)', [$gate]);
        $process->wait();
    }
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($fixture->sql('SELECT outcome FROM outbox_effect WHERE outbox_id = ?', [$outbox]))->toBe([]);
    m4ExportWorker($fixture, $id, ['P3B_WORKER_CLOCK' => '2026-10-15T16:01:02.000000Z']);
    expect(data(m4ExportSend('GET', "/exports/$id"), 200))->toMatchArray(['status' => 'ready', 'progress' => 100, 'attempt' => 2]);
    expect($fixture->sql('SELECT outcome FROM outbox_effect WHERE outbox_id = ?', [$outbox]))->toHaveCount(1);
});

it('backs off a transient publish failure and completes the same export on the next eligible claim', function () {
    $fixture = m4ExportSeed();
    $id = data(m4ExportSend('POST', '/exports', m4ExportRequest()), 202)['id'];
    $outbox = m4ExportOutbox($fixture, $id);
    m4ExportWorker($fixture, $id, ['P3B_WORKER_FAULT' => 'transient-before-publish']);
    expect(data(m4ExportSend('GET', "/exports/$id"), 200))->toMatchArray([
        'id' => $id, 'status' => 'queued', 'attempt' => 1, 'progress' => 90, 'manifest' => null,
    ]);
    $row = $fixture->sql('SELECT run_after FROM outbox WHERE id = ?', [$outbox])[0];
    expect(Wire::instant($row['run_after']))->toBe('2026-10-15T16:01:01.000000Z');
    m4ExportWorker($fixture, $id);
    expect($fixture->sql('SELECT tries FROM outbox WHERE id = ?', [$outbox])[0]['tries'])->toBe(1);
    m4ExportWorker($fixture, $id, ['P3B_WORKER_CLOCK' => '2026-10-15T16:01:01.000000Z']);
    expect(data(m4ExportSend('GET', "/exports/$id"), 200))->toMatchArray([
        'id' => $id, 'status' => 'ready', 'attempt' => 2, 'progress' => 100,
    ]);
});
