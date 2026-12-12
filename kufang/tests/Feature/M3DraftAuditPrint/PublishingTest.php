<?php

namespace Tests\Feature\M3DraftAuditPrint;

use App\Domain\Shared\Wire;
use PDOException;
use stdClass;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M3Blackbox\countInput;
use function Tests\Feature\M3Blackbox\createDraft;
use function Tests\Feature\M3Blackbox\deny;
use function Tests\Feature\M3Blackbox\nativeReplay;
use function Tests\Feature\M3Blackbox\onlyRead;
use function Tests\Feature\M3Blackbox\saveDraft;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/../M3Blackbox/Support.php';

/** @return array{id:string,job:string,path:string,body:array<string,mixed>} */
function eventPrint(Intake $fixture, string $event, int $requestKey = 9260): array
{
    $body = ['kind' => 'event', 'id' => $event, 'expectedVersion' => null, 'reviewDigest' => null];
    $id = ok(request('POST', '/print-jobs', $body, headers: key($requestKey)), 202)['id'];
    $job = (string) $fixture->sql('SELECT outbox_id FROM record_pdf WHERE id = ?', [$id])[0]['outbox_id'];

    return ['id' => $id, 'job' => $job, 'path' => '/print-jobs/'.$id, 'body' => $body];
}

function runPdf(string $job, string $now = Fixture::NOW): void
{
    $process = proc_open(workerCommand($job), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
        env_vars: workerEnvironment(['P3B_WORKER_CLOCK' => $now]));
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $stdout.$stderr);
}

function printDocument(string $page): stdClass
{
    [$status, $body] = sendRaw('GET', $page, actor: Fixture::ADMIN, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(200);
    $payload = json_decode($body, flags: JSON_THROW_ON_ERROR);
    expect($payload->component)->toBe('PrintableRecord');

    return $payload->props->document;
}

test('record PDF inserts enforce the web role and require a matching ready outbox job', function (string $case, ?string $denial): void {
    $f = new Intake;
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM)))['eventId'];
    $id = uid(966);
    $owner = uid(Fixture::ADMIN);
    $digest = hash('sha256', 'synthetic PDF');
    $f->sql('INSERT INTO blob VALUES (?, 13, ?, ?)', [$digest, 'application/pdf', Fixture::NOW]);
    $outbox = $f->sql("INSERT INTO outbox (topic, schema_version, effect_key, actor_id, payload, state, run_after)
        VALUES (?, 1, ?, ?, ?, 'ready', ?) RETURNING id", [
        $case === 'topic' ? 'holdings_csv' : 'record_pdf',
        $case === 'effect key' ? uid(967) : $id,
        $case === 'actor' ? uid(Fixture::OTHER_ADMIN) : $owner,
        Wire::canonical(['printJobId' => $case === 'payload' ? uid(967) : $id]),
        Fixture::NOW,
    ])[0]['id'];
    if ($case === 'done') {
        $f->sql("UPDATE outbox SET state = 'leased', lease_token = ?, lease_until = ? WHERE id = ?", [uid(968), Fixture::LATER, $outbox]);
        $f->sql('INSERT INTO outbox_effect VALUES (?, ?, ?)', [$outbox, Fixture::NOW, Wire::canonical(['printJobId' => $id])]);
        $f->sql("UPDATE outbox SET state = 'done', lease_token = NULL, lease_until = NULL WHERE id = ?", [$outbox]);
    }

    $f->db->beginTransaction();
    try {
        $f->db->exec('SET LOCAL ROLE kufang_app');
        $insert = fn () => $case === 'artifact'
            ? $f->sql("INSERT INTO record_pdf (id, owner_id, event_id, source_revision, source_basis, scope, outbox_id, artifact_digest)
                VALUES (?, ?, ?, ?, '{}', '{}', ?, ?)", [$id, $owner, $event, $digest, $outbox, $digest])
            : $f->sql("INSERT INTO record_pdf (id, owner_id, event_id, source_revision, source_basis, scope, outbox_id)
                VALUES (?, ?, ?, ?, '{}', '{}', ?)", [$id, $owner, $event, $digest, $outbox]);
        if ($denial === null) {
            $insert();
            expect($f->sql('SELECT artifact_digest FROM record_pdf WHERE id = ?', [$id]))->toBe([['artifact_digest' => null]]);
        } else {
            expect($insert)->toThrow(PDOException::class, $denial);
        }
    } finally {
        $f->db->rollBack();
    }
})->with([
    'valid intent' => ['valid', null],
    'artifact assignment' => ['artifact', 'SQLSTATE[42501]'],
    'foreign topic' => ['topic', 'SQLSTATE[23514]'],
    'foreign actor' => ['actor', 'SQLSTATE[23514]'],
    'foreign effect key' => ['effect key', 'SQLSTATE[23514]'],
    'foreign payload' => ['payload', 'SQLSTATE[23514]'],
    'completed job' => ['done', 'SQLSTATE[23514]'],
]);

test('record PDF artifact privileges preserve worker, backup and fixture access', function (): void {
    $f = new Intake;
    foreach ([
        ['kufang_app', 'SELECT', true], ['kufang_app', 'INSERT', false], ['kufang_app', 'UPDATE', false],
        ['kufang_worker', 'SELECT', true], ['kufang_worker', 'INSERT', false], ['kufang_worker', 'UPDATE', true],
        ['kufang_backup', 'SELECT', true], ['kufang_backup', 'INSERT', false], ['kufang_backup', 'UPDATE', false],
        ['oracle_reader', 'SELECT', true], ['oracle_reader', 'INSERT', false], ['oracle_reader', 'UPDATE', false],
        ['fixture_owner', 'SELECT', true], ['fixture_owner', 'INSERT', true], ['fixture_owner', 'UPDATE', true],
    ] as [$role, $privilege, $allowed]) {
        expect($f->sql("SELECT has_column_privilege(?, 'kufang.record_pdf', 'artifact_digest', ?) AS allowed",
            [$role, $privilege])[0]['allowed'])->toBe($allowed);
    }
});

test('PDF status and download reject an outbox identity that no longer matches the intent', function (string $column, string $value): void {
    $f = new Intake;
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM)))['eventId'];
    $print = eventPrint($f, $event);
    $f->sql("UPDATE outbox SET $column = ?, state = 'leased', lease_token = ?, lease_until = ? WHERE id = ?",
        [$value, uid(970), Fixture::LATER, $print['job']]);

    deny($f, 'GET', $print['path'], null, 404, 'NOT_FOUND');
    deny($f, 'GET', $print['path'].'/pdf', null, 404, 'NOT_FOUND');
})->with([
    'topic' => ['topic', 'holdings_csv'],
    'actor' => ['actor_id', uid(Fixture::OTHER_ADMIN)],
    'effect key' => ['effect_key', uid(969)],
    'payload' => ['payload', Wire::canonical(['printJobId' => uid(969)])],
]);

test('both print formats show one entered quantity and the base quantity for each lot of a split receipt', function (string $kind): void {
    $f = new Intake;
    $f->sql("INSERT INTO unit (code, label, quantity_scale) VALUES ('m2pair', 'M2 Pair', 0)");
    $f->sql("INSERT INTO conversion (item_id, entry_unit, factor) VALUES (?, 'm2pair', 2)", [uid(Fixture::LOT)]);
    foreach ([964, 965] as $lot) {
        ok(request('POST', '/lots', lot($lot, null, null, 'unknown')));
    }
    $input = ['lines' => [line(Fixture::LOT, '1', [allocation('1', 964), allocation('1', 965)], 'm2pair') + ['to' => uid(Fixture::ROOM)]]];
    $isDraft = $kind === 'draft';
    $source = $isDraft ? createDraft(963, 'receipt', $input)['id'] : ok(request('POST', '/receipts', $input))['eventId'];
    $page = ($isDraft ? '/drafts/' : '/events/').$source.'/print';
    $document = printDocument($page);
    $name = 'M2 item '.Fixture::LOT;
    expect(array_column($document->rows, 0))->toBe([$name, $name])
        ->and(array_column($document->rows, 3))->toBe(['1 m2pair × 2', ''])
        ->and(array_column($document->rows, 4))->toBe(['1 m2ea', '1 m2ea'])
        ->and($document->rows[0][5])->toContain($isDraft ? uid(964) : 'M2-LOT-964')
        ->and($document->rows[1][5])->toContain($isDraft ? uid(965) : 'M2-LOT-965');

    $job = ok(request('POST', '/print-jobs', [
        'kind' => $kind, 'id' => $source, 'expectedVersion' => $isDraft ? 1 : null, 'reviewDigest' => null,
    ]), 202);
    $row = $f->sql('SELECT outbox_id, source_revision FROM record_pdf WHERE id = ?', [$job['id']])[0];
    // The worker checks this digest against the full document it passes to the renderer.
    expect($row['source_revision'])->toBe(Wire::digest($document));
    runPdf((string) $row['outbox_id']);
    [$status, $pdf] = sendRaw('GET', '/api/v1/print-jobs/'.$job['id'].'/pdf', actor: Fixture::ADMIN);
    expect($status)->toBe(200)->and($pdf)->toStartWith('%PDF-');
})->with(['event', 'draft']);

test('the Letter PDF labels allocations when a split line continues onto another page', function (): void {
    $f = new Intake;
    $name = 'Split lot item';
    $item = uid(Fixture::LOT);
    $f->sql('UPDATE item SET name = ? WHERE id = ?', [$name, $item]);
    $allocations = [];
    foreach (range(501, 548) as $lot) {
        $f->sql('INSERT INTO lot (id, item_id, code) VALUES (?, ?, ?)', [uid($lot), $item, 'LOT-'.$lot]);
        $f->sql("INSERT INTO lot_revision (lot_id, revision, precision) VALUES (?, 1, 'unknown')", [uid($lot)]);
        $allocations[] = allocation('1', $lot);
    }
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, (string) count($allocations), $allocations)))['eventId'];
    $document = printDocument('/events/'.$event.'/print');

    $process = new Process(['/usr/bin/python3', __DIR__.'/trace_pdf_pages.py', __DIR__.'/../../../app/Domain/Print/render.py']);
    $process->setInput(Wire::canonical($document));
    $pages = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect(count($pages))->toBeGreaterThan(1)
        ->and(array_sum(array_map(count(...), $pages)))->toBe(count($allocations));
    foreach (array_slice($pages, 1) as $rows) {
        expect(array_column($rows, 0))->each->toBe($name)
            ->and(array_column($rows, 1))->each->toBe('');
    }
});

test('M8-07 browser worker captions resolve every print kind and old queued labels', function (): void {
    $names = [
        'receipt' => '入库单', 'issue' => '出库单', 'distribution' => '出库单', 'transfer' => '调拨单',
        'checkout' => '借出单', 'settle' => '归还结算单', 'settlement' => '归还结算单', 'count' => '盘点单',
        'damage' => '损坏登记单', 'repair' => '修复单', 'dispose' => '处置单', 'loss' => '盘亏单',
        'stock_loss' => '盘亏单', 'reverse' => '撤销单', 'correction' => '更正单', 'provenance' => '补充说明单',
        'custody_recovery' => '收回单', 'opening' => '期初单', 'opening_declaration' => '期初单',
    ];
    $renderer = __DIR__.'/trace_pdf_captions.py';
    $script = __DIR__.'/../../../app/Domain/Print/render.py';
    foreach ($names as $kind => $name) {
        $document = ['id' => '123', 'kind' => 'event', 'type' => $kind, 'title' => '旧打印标题', 'stateLabel' => '已入账',
            'version' => null, 'reviewDigest' => null, 'effectiveAt' => null, 'details' => new stdClass, 'headings' => [], 'rows' => []];
        $process = new Process(['/usr/bin/python3', $renderer, $script]);
        $process->setInput(Wire::canonical($document));
        $captions = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($captions)->toContain($name.' 123', $name.' · 已入账');
    }

    $legacy = ['id' => '123', 'kind' => 'event', 'type' => 'correction', 'title' => '业务凭证', 'stateLabel' => '已更正',
        'version' => null, 'reviewDigest' => null, 'effectiveAt' => null,
        'details' => ['原始凭证' => '42', '备注' => '用户原文凭证'], 'headings' => [], 'rows' => []];
    $process = new Process(['/usr/bin/python3', $renderer, $script]);
    $process->setInput(Wire::canonical($legacy));
    $captions = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($captions)->toContain('更正单 123', '原始单据　42', '备注　用户原文凭证');
})->group('m8-wording');

test('publishes a private Letter PDF once and withdraws it after a reversal', function (): void {
    $f = new Intake;
    $f->sql('UPDATE item SET name = ? WHERE id = ?', ['纸质凭证测试 & <img src="http://invalid.test">', uid(Fixture::PLAIN)]);
    $posted = ok(request('POST', '/receipts', receipt(Fixture::ROOM) + ['source' => '合成来源', 'receiptPurpose' => '测试入库']));
    $event = $posted['eventId'];
    $record = onlyRead('/events/'.$event.'/record');
    expect($record['source'])->toBe('合成来源')->and($record['receiptPurpose'])->toBe('测试入库')
        ->and($record['lines'][0]['allocations'][0]['legs'][0]['placeId'])->toBe(uid(Fixture::ROOM));
    $print = eventPrint($f, $event);
    nativeReplay(request('POST', '/print-jobs', $print['body'], headers: key(9260)), ['id' => $print['id'], 'status' => 'queued'], 202);
    deny($f, 'GET', $print['path'].'/pdf', null, 409, 'FILE_PENDING');
    deny($f, 'GET', $print['path'], null, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    runPdf($print['job']);
    runPdf($print['job']);
    expect(onlyRead($print['path']))->toEqual(['id' => $print['id'], 'status' => 'ready', 'errorCode' => null]);
    [$status, $pdf, $headers] = sendRaw('GET', '/api/v1'.$print['path'].'/pdf', actor: Fixture::ADMIN);
    expect($status)->toBe(200)->and(str_starts_with($pdf, '%PDF-'))->toBeTrue()
        ->and(preg_match('/\/MediaBox\s*\[\s*0\s+0\s+612\s+792\s*\]/', $pdf))->toBe(1)
        ->and(preg_match('/Noto-?Sans-?CJK-?SC/i', $pdf))->toBe(1)
        ->and(strtolower(implode("\n", $headers)))->toContain('application/pdf')
        ->toContain('private')->toContain('no-store')->toContain('attachment;');
    expect($f->count('outbox_effect'))->toBe(1);
    $reverse = ok(request('POST', '/events/'.$event.'/corrections', ['mode' => 'reverse', 'reason' => 'Synthetic inverse']));
    $cancelled = onlyRead('/events/'.$event.'/record');
    expect($cancelled['state'])->toBe('cancelled')->and($cancelled['links'][0]['id'])->toBe($reverse['eventId']);
    expect(onlyRead($print['path'])['errorCode'])->toBe('STALE_VERSION');
    deny($f, 'GET', $print['path'].'/pdf', null, 404, 'NOT_FOUND');
});

test('an edited print source wins over a revoked initiating session and produces no artifact', function (): void {
    $f = new Intake;
    $draft = createDraft(971, 'receipt', receipt(Fixture::ROOM));
    $id = ok(request('POST', '/print-jobs', [
        'kind' => 'draft', 'id' => $draft['id'], 'expectedVersion' => 1, 'reviewDigest' => null,
    ]), 202)['id'];
    $job = (string) $f->sql('SELECT outbox_id FROM record_pdf WHERE id = ?', [$id])[0]['outbox_id'];
    saveDraft('/drafts/'.$draft['id'], receipt(Fixture::ROOM, qty: '2'), 1, 9261);
    $f->sql('DELETE FROM auth_session WHERE account_id = ?', [uid(Fixture::ADMIN)]);
    runPdf($job);
    expect($f->sql('SELECT state,error_code FROM outbox WHERE id = ?', [$job])[0])
        ->toBe(['state' => 'failed', 'error_code' => 'STALE_VERSION']);
    expect($f->sql('SELECT artifact_digest FROM record_pdf WHERE id = ?', [$id])[0]['artifact_digest'])->toBeNull()
        ->and($f->count('outbox_effect'))->toBe(0);
});

test('print execution independently rejects lost scope and a captured session that has been revoked', function (bool $revokeSession): void {
    $f = new Intake;
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM)))['eventId'];
    $print = eventPrint($f, $event);
    if ($revokeSession) {
        $f->sql('DELETE FROM auth_session WHERE account_id = ?', [uid(Fixture::ADMIN)]);
    } else {
        $f->sql("INSERT INTO capability VALUES (?, 'read', ?, 'deny')", [uid(Fixture::ADMIN), uid(Fixture::ROOM)]);
    }
    runPdf($print['job']);
    expect($f->sql('SELECT state,error_code FROM outbox WHERE id = ?', [$print['job']])[0])
        ->toBe(['state' => 'failed', 'error_code' => $revokeSession ? 'UNAUTHENTICATED' : 'FORBIDDEN']);
    expect($f->count('outbox_effect'))->toBe(0);
})->with([false, true]);

test('a lease replaced after rendering cannot publish and its successor stores a single artifact', function (): void {
    $f = new Intake;
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM)))['eventId'];
    $print = eventPrint($f, $event);
    $gate = 9263;
    $f->sql('SELECT pg_advisory_lock(1345536257, ?)', [$gate]);
    $process = proc_open(workerCommand($print['job']), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
        env_vars: workerEnvironment(['P3B_WORKER_CLOCK' => Fixture::NOW, 'P3B_WORKER_GATE_BEFORE_PUBLISH' => (string) $gate]));
    $deadline = microtime(true) + 8;
    try {
        do {
            $workers = $f->sql("SELECT count(*) AS total FROM pg_locks
                WHERE locktype = 'advisory' AND classid = 1345536257 AND objid = ? AND NOT granted", [$gate])[0]['total'];
            if ($workers !== 0) {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        expect($workers)->toBe(1);
        $f->sql("UPDATE outbox SET lease_token = ?, lease_until = '2026-10-15T15:59:59Z' WHERE id = ?", [uid(972), $print['job']]);
    } finally {
        $f->sql('SELECT pg_advisory_unlock(1345536257, ?)', [$gate]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $output);
    }
    expect($f->count('outbox_effect'))->toBe(0)
        ->and($f->sql('SELECT artifact_digest FROM record_pdf WHERE id = ?', [$print['id']])[0]['artifact_digest'])->toBeNull();
    runPdf($print['job'], '2026-10-15T16:00:02.000000Z');
    expect($f->count('outbox_effect'))->toBe(1)
        ->and(onlyRead($print['path'])['status'])->toBe('ready');
});

test('display preferences default independently and replay a successful keyed write', function (): void {
    $f = new Intake;
    $path = '/preferences/display';
    $defaults = ['density' => 'comfortable', 'textSize' => 'normal'];
    expect(onlyRead($path))->toEqual($defaults);
    deny($f, 'PUT', $path, ['density' => 'tiny', 'textSize' => 'large'], 422, 'INVALID_FIELD', '/density');
    $change = ['density' => 'compact', 'textSize' => 'large'];
    expect(ok(request('PUT', $path, $change, headers: key(9262)), 200))->toEqual($change);
    nativeReplay(request('PUT', $path, $change, headers: key(9262)), $change, 200);
    expect(onlyRead($path))->toEqual($change)
        ->and(onlyRead($path, Fixture::OTHER_ADMIN))->toEqual($defaults);
});

test('print requests bind a count digest and use discriminated version fields', function (): void {
    $f = new Intake;
    $draft = createDraft(974, 'count', countInput([Fixture::ROOM], [target(Fixture::ROOM, '0')]));
    $count = ok(request('POST', '/drafts/'.$draft['id'].'/review', ['expectedVersion' => 1]));
    $body = ['kind' => 'count', 'id' => $count['countId'], 'expectedVersion' => null, 'reviewDigest' => $count['reviewDigest']];
    deny($f, 'POST', '/print-jobs', array_replace($body, ['expectedVersion' => 1]), 422, 'INVALID_FIELD', '/expectedVersion');
    deny($f, 'POST', '/print-jobs', array_replace($body, ['reviewDigest' => str_repeat('0', 64)]), 409, 'REVIEW_REQUIRED', '/reviewDigest');
    deny($f, 'POST', '/print-jobs', $body, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    $printed = ok(request('POST', '/print-jobs', $body), 202);
    expect(onlyRead('/print-jobs/'.$printed['id'])['status'])->toBe('queued');
});

test('a correction draft posts provenance through the native path and retains the posted version', function (): void {
    $f = new Intake;
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM)))['eventId'];
    $body = ['originalId' => $event, 'correction' => ['mode' => 'provenance', 'reason' => 'Synthetic source label']];
    $draft = createDraft(975, 'correction', $body);
    $path = '/drafts/'.$draft['id'];
    deny($f, 'POST', "$path/review", ['expectedVersion' => 1, 'approvalId' => uid(976)], 422, 'INVALID_FIELD', '/approvalId');
    $posted = ok(request('POST', "$path/confirm", ['expectedVersion' => 1]));
    expect($posted['kind'])->toBe('provenance')->and($posted['originalId'])->toBe($event);
    expect(onlyRead($path)['eventId'])->toBe($posted['eventId']);
    expect(onlyRead('/events/'.$event.'/record')['state'])->toBe('posted');
    deny($f, 'PUT', $path, ['expectedVersion' => 1, 'input' => $body], 409, 'STALE_VERSION');
    deny($f, 'DELETE', $path, ['expectedVersion' => 1], 409, 'STALE_VERSION');
});

test('M3R3-03 a Letter page break inside one allocation repeats the label and quantities', function (): void {
    $f = new Intake;
    $name = 'Split row item';
    $lotCode = str_repeat("synthetic row trace\n", 150);
    $item = uid(Fixture::LOT);
    $f->sql('UPDATE item SET name = ? WHERE id = ?', [$name, $item]);
    $f->sql('INSERT INTO lot (id, item_id, code) VALUES (?, ?, ?)', [uid(969), $item, $lotCode]);
    $f->sql("INSERT INTO lot_revision (lot_id, revision, precision) VALUES (?, 1, 'unknown')", [uid(969)]);
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '7', [allocation('7', 969)])))['eventId'];

    $document = printDocument('/events/'.$event.'/print');
    expect($document->rows)->toHaveCount(1);
    $process = new Process(['/usr/bin/python3', __DIR__.'/trace_pdf_continuation.py', __DIR__.'/../../../app/Domain/Print/render.py']);
    $process->setInput(Wire::canonical($document));
    $pages = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect(count($pages))->toBeGreaterThan(1);
    foreach ($pages as $lines) {
        expect($lines)->toContain($name, '7 m2ea', '7 m2ea × 1');
    }

    $job = eventPrint($f, $event);
    runPdf($job['job']);
    [$status, $pdf] = sendRaw('GET', '/api/v1'.$job['path'].'/pdf', actor: Fixture::ADMIN);
    expect($status)->toBe(200)->and($pdf)->toStartWith('%PDF-');
});
