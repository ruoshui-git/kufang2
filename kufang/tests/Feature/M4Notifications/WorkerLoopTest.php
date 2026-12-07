<?php

namespace Tests\Feature\M4Notifications;

use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Support.php';

test('the native poll loop commits eligible jobs and stops after the current poll', function (bool $gated): void {
    $fixture = new Fixture;
    $fixture->reset();
    $enqueue = static function () use ($fixture): string {
        $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '1')));

        return job($fixture, 'notification_fanout', 'event:'.$event['eventId']);
    };
    $unsupported = $fixture->sql("INSERT INTO outbox
        (topic, schema_version, effect_key, actor_id, payload, state, run_after)
        VALUES ('notification_fanout', 2, 'm6-fixture-unsupported', ?, '{}', 'ready', ?) RETURNING id",
        [uid(Fixture::ADMIN), Fixture::NOW])[0]['id'];
    $first = $enqueue();
    $second = $enqueue();
    $gate = 8469;
    $jobs = static fn (): array => $fixture->sql('SELECT id, state, tries,
        EXISTS (SELECT 1 FROM outbox_effect WHERE outbox_id = outbox.id) AS durable
        FROM outbox WHERE id IN (?, ?, ?) ORDER BY id', [$unsupported, $first, $second]);
    $environment = ['P3B_WORKER_CLOCK' => Fixture::NOW];
    if ($gated) {
        $environment['P3B_WORKER_GATE_DURING_PREPARE'] = (string) $gate;
        $fixture->sql('SELECT pg_advisory_lock(1345536257, ?)', [$gate]);
    }
    $process = new Process([PHP_BINARY, 'artisan', 'kufang:worker-once', '--loop'], env: workerEnvironment($environment));
    try {
        $process->start();
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $reached = $gated
                ? $fixture->sql("SELECT count(*) AS total FROM pg_locks
                    WHERE locktype = 'advisory' AND classid = 1345536257 AND objid = ? AND NOT granted", [$gate])[0]['total'] === 1
                : $jobs()[2]['state'] === 'done';
            if ($reached || ! $process->isRunning()) {
                break;
            }
            usleep(50_000);
        } while (hrtime(true) < $deadline);
        expect($reached)->toBeTrue($process->getErrorOutput());
        if ($gated) {
            expect($jobs()[1])->toMatchArray(['state' => 'leased', 'tries' => 1, 'durable' => false]);
        }
        $process->signal(SIGTERM);
        if ($gated) {
            $fixture->sql('SELECT pg_advisory_unlock(1345536257, ?)', [$gate]);
        }
        expect($process->wait())->toBe(0, $process->getErrorOutput());
    } finally {
        if ($gated) {
            // Also release the gate if an assertion fails before signalling the worker.
            $fixture->sql('SELECT pg_advisory_unlock_all()');
        }
        $process->stop(2);
    }
    $rows = $jobs();
    expect($rows[0])->toMatchArray(['state' => 'ready', 'tries' => 0, 'durable' => false])
        ->and($rows[1])->toMatchArray(['state' => 'done', 'tries' => 1, 'durable' => true])
        ->and($rows[2])->toMatchArray($gated ? ['state' => 'ready', 'tries' => 0, 'durable' => false]
            : ['state' => 'done', 'tries' => 1, 'durable' => true]);
})->with(['repeated polling' => [false], 'signal during explicit prepare gate' => [true]]);
