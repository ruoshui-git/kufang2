<?php

namespace Tests\Feature\M4Blackbox;

use App\Domain\Media\Media;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M5Blackbox\accept;

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../M5Blackbox/Http.php';

/** @param array<string, mixed> $query */
function authorizationExport(string $view, array $query = [], bool $zip = false): string
{
    $export = post('/exports', [
        'view' => $view, 'query' => (object) ($query + ['asOf' => NOW]), 'format' => 'csv',
        'paper' => null, 'archive' => $zip ? ['includeAttachments' => true] : null,
    ], actor: WEST, status: 202);
    expect($export['status'])->toBe('queued');

    return '/exports/'.$export['id'];
}

function authorizationWorker(Fixture $fixture, string $path, ?int $gate = null): Process
{
    $outbox = $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [basename($path)])[0]['outbox_id'];
    $environment = ['P3B_WORKER_CLOCK' => NOW];
    if ($gate !== null) {
        $environment['P3B_WORKER_GATE_BEFORE_PUBLISH'] = (string) $gate;
    }

    return new Process(workerCommand((string) $outbox), env: workerEnvironment($environment), timeout: 25);
}

/** @return array<string, mixed> */
function authorizationState(Fixture $fixture, string $path): array
{
    return $fixture->sql('SELECT o.state, o.error_code, j.manifest, j.progress,
        j.published_dependencies, e.outbox_id AS effect FROM m4_export_job j
        JOIN outbox o ON o.id = j.outbox_id LEFT JOIN outbox_effect e ON e.outbox_id = o.id
        WHERE j.id = ?', [basename($path)])[0];
}

function authorizationFailure(Fixture $fixture, string $path, string $code): void
{
    expect(authorizationState($fixture, $path))->toMatchArray([
        'state' => 'failed', 'error_code' => $code, 'manifest' => null, 'published_dependencies' => null, 'effect' => null,
    ]);
}

function authorizationFilesHidden(string $path): void
{
    foreach (['/download', '/summary'] as $suffix) {
        [$status, $body] = sendRaw('GET', '/api/v1'.$path.$suffix, actor: WEST, headers: clock());
        expect($status)->toBe(404);
        expect(json_decode($body, true, flags: JSON_THROW_ON_ERROR))->toBe(['error' => ['code' => 'NOT_FOUND', 'field' => null]]);
    }
}

function authorizationHidden(string $path): void
{
    authorizationFilesHidden($path);
    error(request('GET', $path, actor: WEST, headers: clock()), 404, 'NOT_FOUND');
    expect(array_column(get('/exports', actor: WEST)['rows'], 'id'))->not->toContain(basename($path));
}

function loseExportAccess(Fixture $fixture, string $path, string $stage, callable $revoke): void
{
    if ($stage === 'execution') {
        $revoke();
        authorizationWorker($fixture, $path)->mustRun();
    } else {
        $gate = 9550;
        $barrier = new Barrier($gate);
        $worker = authorizationWorker($fixture, $path, $gate);
        try {
            $barrier->hold(function () use ($fixture, $path, $revoke, $barrier, $worker): void {
                $worker->start();
                $barrier->pid();
                expect(authorizationState($fixture, $path))->toMatchArray(['progress' => 90, 'manifest' => null]);
                $revoke();
            });
        } finally {
            if ($worker->isStarted()) {
                $worker->wait();
            }
        }
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
    }
    authorizationFailure($fixture, $path, 'FORBIDDEN');
    authorizationHidden($path);
}

test('M4R-01 rechecks M2 authority for an unscoped activity at :dataset', function (string $stage): void {
    $fixture = seed();
    $fixture->grant(WEST, ['report', 'manage_people']);
    $fixture->sql("INSERT INTO activity_type (id, label, position, active) VALUES (?, 'Synthetic type', 1, true)
        ON CONFLICT (id) DO NOTHING", [uid(930)]);
    $fixture->sql("INSERT INTO activity (id, type_id, label, archived) VALUES (?, ?, 'Synthetic unscoped activity', false)
        ON CONFLICT (id) DO NOTHING", [uid(931), uid(930)]);
    $search = ['q' => 'Synthetic unscoped activity'];
    try {
        $path = authorizationExport('activities', $search);
        expect(get('/browse/activities', $search, WEST)['totals']['rowCount'])->toBe('1');

        $revoke = static function () use ($search): void {
            grants(WEST, [0 => ['report'], Fixture::WEST_TEMPLE => ['read']]);
            expect(get('/browse/activities', $search, WEST)['totals']['rowCount'])->toBe('0');
        };
        if ($stage !== 'download') {
            loseExportAccess($fixture, $path, $stage, $revoke);

            return;
        }
        authorizationWorker($fixture, $path)->mustRun();
        $before = privateBytes($path.'/download', WEST);
        expect($before)->toContain('Synthetic unscoped activity');
        $revoke();
        authorizationHidden($path);
        $fixture->grant(WEST, ['manage_people']);
        expect(privateBytes($path.'/download', WEST))->toBe($before);
    } finally {
        $fixture->sql('DELETE FROM activity WHERE id = ?', [uid(931)]);
        $fixture->sql('DELETE FROM activity_type WHERE id = ?', [uid(930)]);
    }
})->with(['execution', 'publication', 'download'])->group(GROUP);

test('M4R-02 requires custody read on every line of a document at :dataset', function (string $stage): void {
    $fixture = seed();
    $unit = 932;
    $trace = [allocation('1', unit: $unit)];
    $query = ['placeId' => uid(A), 'itemId' => uid(ITEM), 'kind' => 'receipt'];
    post('/units/tracked', ['id' => uid($unit), 'itemId' => uid(Fixture::SERIAL),
        'assetTag' => 'G1-SYNTHETIC-SERIAL', 'manufacturerSerial' => null], BASELINE);
    post('/receipts', receipt(A), BASELINE);
    // Publication and download also require documents first seen by the worker.
    $path = $stage === 'execution' ? null : authorizationExport('movements', $query);
    $posted = post('/receipts', ['lines' => [
        line(ITEM, '2') + ['to' => uid(A)],
        line(Fixture::SERIAL, '1', $trace) + ['to' => uid(A)],
    ]], BASELINE);
    $path ??= authorizationExport('movements', $query);
    expect(get('/browse/movements', $query, WEST)['totals']['recordCount'])->toBe('2');
    $transfer = ['lines' => [
        line(Fixture::SERIAL, '1', $trace) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]];
    $hidesReceipt = static function () use ($posted, $query): void {
        error(request('GET', '/events/'.$posted['eventId'].'/record', actor: WEST, headers: clock()), 404, 'NOT_FOUND');
        expect(get('/browse/movements', $query, WEST)['totals']['recordCount'])->toBe('1');
    };
    $revoke = static function () use ($transfer, $hidesReceipt): void {
        post('/transfers', $transfer);
        $hidesReceipt();
    };
    if ($stage === 'execution') {
        loseExportAccess($fixture, $path, $stage, $revoke);

        return;
    }
    if ($stage === 'publication') {
        $worker = authorizationWorker($fixture, $path, 9551);
        publishAfterWriter($fixture, $worker, Http::native('POST', '/transfers', $transfer, ADMIN, clock()), 201);
        $hidesReceipt();
        authorizationFailure($fixture, $path, 'FORBIDDEN');
        authorizationFilesHidden($path);
        expect(get($path, actor: WEST))->toMatchArray(['status' => 'failed', 'errorCode' => 'FORBIDDEN', 'manifest' => null]);

        return;
    }
    authorizationWorker($fixture, $path)->mustRun();
    expect(get($path, actor: WEST)['manifest']['rowCount'])->toBe('2');
    $before = privateBytes($path.'/download', WEST);
    $revoke();
    authorizationHidden($path);
    post('/transfers', ['lines' => [
        line(Fixture::SERIAL, '1', $trace) + ['from' => uid(B), 'to' => uid(A), 'condition' => 'fit'],
    ]]);
    expect(privateBytes($path.'/download', WEST))->toBe($before);
})->with(['execution', 'publication', 'download'])->group(GROUP);

function waitingOn(Fixture $fixture, int $blocker, ?int $waiter = null): bool
{
    $deadline = hrtime(true) + 2_000_000_000;
    do {
        $blocked = $fixture->sql('SELECT pid FROM pg_stat_activity
            WHERE ? = ANY(pg_blocking_pids(pid)) AND (?::integer IS NULL OR pid = ?)',
            [$blocker, $waiter, $waiter]);
        if ($blocked !== []) {
            return true;
        }
        usleep(10_000);
    } while (hrtime(true) < $deadline);

    return false;
}

/**
 * @param  array{string, string, ?string, array<string, string>}  $write
 * @return array<string, mixed>
 */
function publishAfterWriter(Fixture $fixture, Process $worker, array $write, int $status): array
{
    $publishGate = new Barrier(9551);
    $writerGate = new Barrier(9552);
    $socket = null;
    try {
        $writerGate->hold(function () use ($fixture, $publishGate, $writerGate, $write, $worker, &$socket): void {
            [$publishPid, $writerPid] = $publishGate->hold(function () use ($publishGate, $writerGate, $write, $worker, &$socket): array {
                $worker->start();
                $publishPid = $publishGate->pid();
                $socket = Http::dispatch($write, ['X-P3A-Gate-Before-Commit' => '9552']);

                return [$publishPid, $writerGate->pid()];
            });
            expect(waitingOn($fixture, $writerPid, $publishPid))->toBeTrue('Publication must wait for the writer.');
        });
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());

        return accept(Http::read($socket), $status);
    } finally {
        if (is_resource($socket)) {
            fclose($socket);
        }
        if ($worker->isRunning()) {
            $worker->wait();
        }
    }
}

test('M4R-04 orders cover supersession and ZIP publication with :dataset first', function (string $first): void {
    $fixture = seed();
    $fixture->grant(ADMIN, ['attach']);
    post('/receipts', receipt(A), BASELINE);
    $cover = uid(933);
    $original = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGPwrdsIAAKYAX0NqDTzAAAAAElFTkSuQmCC', true);
    $digest = hash('sha256', $original);
    Media::durable($original, $digest);
    $fixture->sql("INSERT INTO blob VALUES (?, ?, 'image/png', ?)", [$digest, strlen($original), NOW]);
    $fixture->sql("INSERT INTO attachment (id, digest, item_id, place_id, role, required, filename)
        VALUES (?, ?, ?, ?, 'cover', false, 'synthetic.png')", [$cover, $digest, uid(ITEM), uid(A)]);
    $layout = Http::native('PUT', '/items/'.uid(ITEM).'/media/layout', [
        'placeId' => uid(A), 'expectedVersion' => 1, 'coverAttachmentId' => null, 'galleryAttachmentIds' => [],
    ], ADMIN, clock());
    $path = authorizationExport('stock', ['placeId' => uid(A)], zip: true);
    $worker = authorizationWorker($fixture, $path, 9551);
    $socket = null;
    try {
        if ($first === 'cover writer') {
            $result = publishAfterWriter($fixture, $worker, $layout, 200);
        } else {
            // Pause the worker at the outbox fence, after its publication guards and checks.
            $publishGate = new Barrier(9551);
            $observer = new Fixture;
            $fixture->db->beginTransaction();
            try {
                $publishPid = $publishGate->hold(function () use ($fixture, $path, $publishGate, $worker): int {
                    $worker->start();
                    $pid = $publishGate->pid();
                    $fixture->sql('SELECT o.id FROM outbox o JOIN m4_export_job j ON j.outbox_id = o.id
                        WHERE j.id = ? FOR UPDATE OF o', [basename($path)]);

                    return $pid;
                });
                $fixturePid = $fixture->sql('SELECT pg_backend_pid() AS pid')[0]['pid'];
                expect(waitingOn($observer, (int) $fixturePid, $publishPid))->toBeTrue('Publication must reach the held fence.');
                $socket = Http::dispatch($layout);
                expect(waitingOn($observer, $publishPid))->toBeTrue('The cover writer must wait for publication.');
            } finally {
                $fixture->db->commit();
            }
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            $result = accept(Http::read($socket), 200);
        }
        expect($result)->toMatchArray(['version' => 2, 'cover' => null]);
    } finally {
        if (is_resource($socket)) {
            fclose($socket);
        }
        if ($worker->isRunning()) {
            $worker->wait();
        }
    }
    if ($first === 'cover writer') {
        authorizationFailure($fixture, $path, 'STALE_VERSION');
        expect($fixture->sql('SELECT digest FROM m4_media_archive_pin WHERE export_id = ?', [basename($path)]))->toBe([]);
    } else {
        $state = authorizationState($fixture, $path);
        expect($state)->toMatchArray(['state' => 'done', 'error_code' => null, 'progress' => 100]);
        expect($state['effect'])->not->toBeNull();
        expect($fixture->sql('SELECT digest FROM m4_media_archive_pin WHERE export_id = ?', [basename($path)]))->toBe([['digest' => $digest]]);
    }
    authorizationHidden($path);
    expect(privateBytes('/attachments/'.$cover.'/retained/original', WEST))->toBe($original);
})->with(['cover writer', 'publication'])->group(GROUP);
