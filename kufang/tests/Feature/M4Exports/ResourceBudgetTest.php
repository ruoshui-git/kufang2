<?php

use App\Domain\Exports\ExportDeadline;
use App\Domain\Exports\ExportFiles;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Exports\ResourceFixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

uses(ProjectionTestCase::class);

it('rejects an export over the CSV byte ceiling and leaves no staged or published artifact', function () {
    $fixture = ResourceFixture::seed(350);
    [$id, $job] = ResourceFixture::queue($fixture, 'csv');
    $published = dirname(ExportFiles::publishedPath($id, str_repeat('0', 64)));
    $stages = glob(dirname($published).'/staging/*');
    new Process(workerCommand($job), env: workerEnvironment(['P3B_WORKER_CLOCK' => Fixture::LATER]), timeout: 35)->mustRun();

    $status = data(send('GET', '/exports/'.$id, actor: Fixture::WEST, headers: ['X-P3A-Clock' => Fixture::NOW]), 200);
    expect($status)->toMatchArray(['status' => 'failed', 'errorCode' => 'LIMIT', 'progress' => 10,
        'manifest' => null, 'downloadUrl' => null, 'summaryUrl' => null])
        ->and($stages)->toBe(glob(dirname($published).'/staging/*'))
        ->and(is_dir($published))->toBeFalse();
    assertError(send('GET', '/exports/'.$id.'/download', actor: Fixture::WEST, headers: ['X-P3A-Clock' => Fixture::NOW]), 404, 'NOT_FOUND');
});

it('omits unselected large notes from retrieval and keeps exact bounded output', function () {
    $fixture = ResourceFixture::seed(35, longestRequestNote: true);
    [$id, $job] = ResourceFixture::queue($fixture, 'csv', notes: false);
    new Process(workerCommand($job), env: workerEnvironment(['P3B_WORKER_CLOCK' => Fixture::LATER]), timeout: 35)->mustRun();

    $status = data(send('GET', '/exports/'.$id, actor: Fixture::WEST, headers: ['X-P3A-Clock' => Fixture::NOW]), 200);
    expect($status['status'])->toBe('ready')
        ->and($status['manifest']['rowCount'])->toBe('35')
        ->and($status['totals']['byUnit'][0]['quantities']['available'])->toBe('35');
});

it('counts successive PostgreSQL statements against the same deadline and reconnects', function () {
    $store = new Store;
    $deadline = new ExportDeadline(0.5);
    try {
        $store->db->transaction(function () use ($store, $deadline): void {
            $deadline->constrain($store);
            $store->db->select('SELECT pg_sleep(0.30)');
            $store->db->select('SELECT pg_sleep(0.35)');
        });
        Assert::fail('Both statements completed beyond the transaction deadline');
    } catch (PDOException $error) {
        expect($deadline->wasExceeded($error))->toBeTrue();
        $store->db->disconnect();
    }
    expect($store->db->scalar('SELECT 1'))->toBe(1);
});

it('terminates a blocked format subprocess with the remaining attempt time', function () {
    $process = new Process([PHP_BINARY, '-r', 'sleep(30);']);
    $files = new ExportFiles(uid(89_150), new ExportDeadline(0.5));
    $stage = dirname($files->path('lock'));
    try {
        expect(fn () => $files->run($process))->toThrow(ApiError::class, 'LIMIT')
            ->and($process->isRunning())->toBeFalse();
    } finally {
        $files->cleanup();
    }
    expect(is_dir($stage))->toBeFalse();
});

it('applies the format row ceiling before rendering even when admission can retain more sources', function () {
    $fixture = ResourceFixture::seed(251);
    [$id, $job] = ResourceFixture::queue($fixture, 'pdf', notes: false);
    new Process(workerCommand($job), env: workerEnvironment(['P3B_WORKER_CLOCK' => Fixture::LATER]), timeout: 35)->mustRun();

    $status = data(send('GET', '/exports/'.$id, actor: Fixture::WEST, headers: ['X-P3A-Clock' => Fixture::NOW]), 200);
    expect($status)->toMatchArray(['status' => 'failed', 'errorCode' => 'LIMIT', 'progress' => 10, 'manifest' => null]);
});

it('bases long-text limits on authorized matching documents', function () {
    $fixture = ResourceFixture::seed(1);
    $hidden = $fixture->sql("INSERT INTO event (kind,effective_at,recorded_at,actor_id,note)
        VALUES ('receipt',?,?,?,repeat('A',1048576)) RETURNING id", [Fixture::EARLIER, Fixture::EARLIER, uid(Fixture::EAST)])[0]['id'];
    $fixture->sql("INSERT INTO event_place (event_id,place_id,path_at_post) VALUES (?,?,'[]')", [$hidden, uid(Fixture::OTHER_ROOM)]);
    [$id, $job] = ResourceFixture::queue($fixture, 'csv', view: 'movements');
    new Process(workerCommand($job), env: workerEnvironment(['P3B_WORKER_CLOCK' => Fixture::LATER]), timeout: 35)->mustRun();

    $status = data(send('GET', '/exports/'.$id, actor: Fixture::WEST, headers: ['X-P3A-Clock' => Fixture::NOW]), 200);
    expect($status['status'])->toBe('ready')->and($status['manifest']['rowCount'])->toBe('1');
});

it('cleans a child whose private spill reaches its operating system file limit', function () {
    $files = new ExportFiles(uid(89_151));
    $stage = dirname($files->path('lock'));
    $process = new Process(['/usr/bin/prlimit', '--fsize=1024', '--', PHP_BINARY, '-r',
        'file_put_contents($argv[1], str_repeat("A", 4096));', $files->path('spill')]);
    $process->disableOutput();
    try {
        expect(fn () => $files->run($process))->toThrow(ApiError::class, 'LIMIT');
    } finally {
        $files->cleanup();
    }
    expect(is_dir($stage))->toBeFalse();
});

it('ends an export blocked during private storage work and fences off late effects', function (string $phase) {
    $fixture = ResourceFixture::seed(2, shortNotes: true);
    [$id, $job] = ResourceFixture::queue($fixture, 'csv');
    $gate = 91073;
    $fixture->sql('SELECT pg_advisory_lock(1345536257, ?)', [$gate]);
    $process = new Process(workerCommand($job), env: workerEnvironment([
        'P3B_WORKER_CLOCK' => Fixture::LATER, 'P3B_EXPORT_DEADLINE_SECONDS' => '3',
        'P3B_EXPORT_GATE_'.$phase => (string) $gate,
    ]), timeout: 8);
    $started = hrtime(true);
    try {
        $process->start();
        do {
            $waiting = $fixture->sql("SELECT count(*) AS count FROM pg_locks WHERE locktype = 'advisory' AND objid = ? AND NOT granted", [$gate])[0]['count'];
            if ($waiting === 0) {
                usleep(10000);
            }
        } while ($waiting === 0 && $process->isRunning());
        expect($waiting)->toBe(1);
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(6);
        $state = $fixture->sql('SELECT o.state, o.error_code, j.manifest, j.storage_generation FROM outbox o
            JOIN m4_export_job j ON j.outbox_id = o.id WHERE o.id = ?', [$job])[0];
        expect($state)->toBe(['state' => 'failed', 'error_code' => 'LIMIT', 'manifest' => null, 'storage_generation' => null]);
    } finally {
        $fixture->sql('SELECT pg_advisory_unlock(1345536257, ?)', [$gate]);
        $process->stop();
    }

    assertError(send('GET', '/exports/'.$id.'/download', actor: Fixture::WEST), 404, 'NOT_FOUND');
    $retry = data(send('POST', '/exports/'.$id.'/retry', [], actor: Fixture::WEST), 202);
    $retryJob = (string) $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$retry['id']])[0]['outbox_id'];
    new Process(workerCommand($retryJob), env: workerEnvironment(['P3B_WORKER_CLOCK' => Fixture::LATER]), timeout: 20)->mustRun();
    expect(data(send('GET', '/exports/'.$retry['id'], actor: Fixture::WEST), 200)['status'])->toBe('ready')
        ->and($fixture->sql('SELECT count(*) AS count FROM m4_export_job WHERE manifest IS NOT NULL')[0]['count'])->toBe(1)
        ->and($fixture->sql('SELECT count(*) AS count FROM outbox_effect WHERE outbox_id IN (?, ?)', [$job, $retryJob])[0]['count'])->toBe(1);
    [$status, $bytes] = sendRaw('GET', '/api/v1/exports/'.$retry['id'].'/download', actor: Fixture::WEST);
    expect($status)->toBe(200)->and($bytes)->toContain('EXPORT-RESOURCE-100001', 'EXPORT-RESOURCE-100002');
})->with(['WRITE', 'REHASH', 'FSYNC']);

it('waits for the publishing transaction before discarding an uncertain generation', function (bool $commit): void {
    $fixture = ResourceFixture::seed(1);
    [$id] = ResourceFixture::queue($fixture, 'csv');
    $generation = uid(89152);
    $digest = hash('sha256', 'x');
    $artifact = ExportFiles::publishedPath($id, $digest, $generation);
    mkdir(dirname($artifact), 0700, true);
    file_put_contents($artifact, 'x');

    $publisher = fixtureDb();
    $reader = fixtureDb();
    $pid = $publisher->query('SELECT pg_backend_pid()')->fetchColumn();
    $waiting = $reader->prepare('SELECT EXISTS (SELECT FROM pg_stat_activity WHERE ?::integer = ANY(pg_blocking_pids(pid)))');
    $process = new Process([
        PHP_BINARY, app_path('Domain/Exports/export_task.php'), (string) new ExportDeadline(8)->expires(),
        'cleanup', $id, $generation, '0',
    ], env: workerEnvironment(), timeout: 9);
    try {
        $publisher->beginTransaction();
        $publisher->prepare(<<<'SQL'
            UPDATE kufang.m4_export_job SET progress = 100, progress_attempt = 1, snapshot = 'fixture',
                published_dependencies = '{}', manifest = jsonb_build_object('digest', ?::text),
                totals = '{}', primary_size = 1, storage_generation = ?
            WHERE id = ?
            SQL)->execute([$digest, $generation, $id]);
        $process->start();
        $until = hrtime(true) + 3_000_000_000;
        do {
            $waiting->execute([$pid]);
            $blocked = $waiting->fetchColumn();
            if (! $blocked) {
                usleep(10000);
            }
        } while (! $blocked && $process->isRunning() && hrtime(true) < $until);
        expect($blocked)->toBeTrue()->and(is_file($artifact))->toBeTrue();

        $commit ? $publisher->commit() : $publisher->rollBack();
        $process->wait();
        clearstatcache();
        expect($process->getOutput())->toBe('{"result":null}')
            ->and(is_file($artifact))->toBe($commit);
    } finally {
        if ($publisher->inTransaction()) {
            $publisher->rollBack();
        }
        $process->stop();
        @unlink($artifact);
        @rmdir(dirname($artifact));
        @rmdir(dirname($artifact, 2));
    }
})->with(['publish commits' => [true], 'publish rolls back' => [false]]);
