<?php

namespace Tests\Feature\M4Notifications;

use App\Domain\Shared\Wire;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Support.php';

test('preferences are opt-in, strict, keyed and account-owned', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $route = '/notifications/preferences';
    $defaults = ['pushEvents' => false, 'dailyExpiryDigest' => false];
    $input = ['pushEvents' => true, 'dailyExpiryDigest' => false];
    $actor = Fixture::WEST;
    expect(ok(request('GET', $route, actor: $actor), 200))->toEqual($defaults);
    error(request('PUT', $route, ['pushEvents' => true], $actor), 422, 'INVALID_FIELD', '/dailyExpiryDigest');
    error(request('PUT', $route, ['pushEvents' => 'true', 'dailyExpiryDigest' => false], $actor), 422, 'INVALID_FIELD', '/pushEvents');
    expect(ok(request('PUT', $route, $input, $actor, key(8450)), 200))->toEqual($input);
    $replay = request('PUT', $route, $input, $actor, key(8450));
    expect(ok($replay, 200))->toEqual($input)
        ->and(array_map(strtolower(...), $replay[2]))->toContain('idempotency-replayed: true');
    error(request('PUT', $route, $defaults, $actor, key(8450)), 409, 'KEY_CONFLICT');
    expect(ok(request('GET', $route, actor: Fixture::ADMIN), 200))->toEqual($defaults);
});

test('device enrollment rejects invalid destinations, invalid keys and cross-account reuse', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $route = '/push/devices';
    $receiver = new BrowserSubscription('/push/enrolled');
    $input = $receiver->input();
    foreach ([
        'http://push.kufang.test/push/enrolled', 'https://push.kufang.test:444/push/enrolled',
        'https://push.kufang.test@elsewhere.net/push/enrolled', 'https://127.0.0.1/push/enrolled',
        'https://[::1]/push/enrolled', 'https://push.kufang.test/push/invalid#fragment',
        'https://unlisted.example.net/push/enrolled', 'https://push.kufang.test/push/%xx',
    ] as $endpoint) {
        error(request('POST', $route, array_replace($input, ['endpoint' => $endpoint])), 422, 'INVALID_FIELD', '/endpoint');
    }
    error(request('POST', $route, array_replace_recursive($input, ['keys' => ['auth' => 'a']])), 422, 'INVALID_FIELD', '/keys/auth');
    error(request('POST', $route, array_replace_recursive($input, ['keys' => ['p256dh' => Wire::base64url("\x04".str_repeat("\0", 64))]])),
        422, 'INVALID_FIELD', '/keys/p256dh');
    $public = ok(request('GET', '/push/config'), 200);
    expect($public)->toEqual(['available' => true, 'publicKey' => getenv('KUFANG_PUSH_VAPID_PUBLIC_KEY')]);
    $device = ok(request('POST', $route, $input, headers: key(8470)));
    expect(ok(request('POST', $route, $input, headers: key(8470))))->toEqual($device);
    expect(ok(request('POST', $route, $input)))->toEqual($device);
    expect(ok(request('GET', $route), 200))->toBe(['rows' => [$device]]);
    expect(ok(request('GET', $route, actor: Fixture::WEST), 200))->toBe(['rows' => []]);
    error(request('POST', $route, $input, Fixture::WEST), 404, 'NOT_FOUND');
    $deviceRoute = $route.'/'.$device['id'];
    error(request('POST', $deviceRoute.'/test', [], Fixture::WEST), 404, 'NOT_FOUND');
    error(request('DELETE', $deviceRoute, [], Fixture::WEST), 404, 'NOT_FOUND');
    expect(ok(request('DELETE', $deviceRoute, [], headers: key(8471)), 200))->toBe(['id' => $device['id'], 'removed' => true]);
    expect(ok(request('DELETE', $deviceRoute, [], headers: key(8471)), 200))->toBe(['id' => $device['id'], 'removed' => true]);
    error(request('POST', $deviceRoute.'/test', []), 409, 'DEPENDENCY');
    $replacement = ok(request('POST', $route, $input, Fixture::WEST));
    expect($replacement['id'])->not->toBe($device['id']);
    error(request('POST', $route, $input, headers: key(8470)), 404, 'NOT_FOUND');
})->skip(noMock(), 'The disposable push mock is disabled.');

test('a device test encrypts only a generic stable payload and requires its captured session', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    mock('DELETE', '/deliveries');
    $receiver = new BrowserSubscription('/push/test');
    $device = ok(request('POST', '/push/devices', $receiver->input()))['id'];
    $path = '/push/devices/'.$device.'/test';
    $test = ok(request('POST', $path, [], headers: key(8473)), 202);
    expect(ok(request('POST', $path, [], headers: key(8473)), 202))->toEqual($test);
    $job = job($fixture, 'notification_push', 'test:'.$test['id']);
    mock('PUT', '/status', ['path' => '/push/test', 'status' => 429]);
    worker($job);
    expect($fixture->sql('SELECT state, tries FROM outbox WHERE id = ?', [$job])[0])->toBe(['state' => 'ready', 'tries' => 1]);
    worker($job);
    expect(deliveries())->toHaveCount(1);
    mock('PUT', '/status', ['path' => '/push/test', 'status' => 201]);
    worker($job, Fixture::LATER);
    $received = deliveries();
    expect($received)->toHaveCount(2)->and($received[0]['status'])->toBe(429)->and($received[1]['status'])->toBe(201);
    foreach ($received as $capture) {
        expect($capture['contentEncoding'])->toBe('aes128gcm')
            ->and($capture['authorization'])->toStartWith('vapid t=')
            ->and($receiver->decrypt($capture))->toEqual(['id' => $test['id'], 'message' => '您有一条新通知。']);
    }
    $outcome = $fixture->sql('SELECT outcome FROM outbox_effect WHERE outbox_id = ?', [$job])[0]['outcome'];
    expect(json_decode($outcome, true))->toBe(['providerAccepted' => true]);

    $lost = ok(request('POST', $path, []), 202);
    $fixture->sql('DELETE FROM auth_session WHERE account_id = ?', [uid(Fixture::ADMIN)]);
    $lostJob = job($fixture, 'notification_push', 'test:'.$lost['id']);
    worker($lostJob);
    expect($fixture->sql('SELECT state, error_code FROM outbox WHERE id = ?', [$lostJob])[0])
        ->toBe(['state' => 'failed', 'error_code' => 'UNAUTHENTICATED'])
        ->and(deliveries())->toHaveCount(2);
})->skip(noMock(), 'The disposable push mock is disabled.');

test('event push opt-in is independent of the inbox and is rechecked after transient delivery failure', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    mock('DELETE', '/deliveries');
    $west = Fixture::WEST;
    $phone = new BrowserSubscription('/push/west-phone');
    $tablet = new BrowserSubscription('/push/west-tablet');
    $first = ok(request('POST', '/push/devices', $phone->input(), $west))['id'];
    $second = ok(request('POST', '/push/devices', $tablet->input(), $west))['id'];
    $post = function () use ($fixture): void {
        $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM)));
        worker(job($fixture, 'notification_fanout', 'event:'.$event['eventId']));
    };
    $post();
    expect(inbox($west)['unreadCount'])->toBe(1)
        ->and($fixture->sql("SELECT id FROM outbox WHERE topic = 'notification_push'"))->toBe([])
        ->and(deliveries())->toBe([]);
    ok(request('PUT', '/notifications/preferences', ['dailyExpiryDigest' => false, 'pushEvents' => true], $west), 200);
    $post();
    $sources = inbox($west)['rows'];
    expect($sources)->toHaveCount(2);
    $work = $fixture->sql("SELECT id, payload->>'deviceId' AS device FROM outbox WHERE topic = 'notification_push' AND actor_id = ?", [uid($west)]);
    expect($work)->toHaveCount(2);
    $jobs = array_column($work, 'id', 'device');
    mock('PUT', '/status', ['path' => '/push/west-phone', 'status' => 503]);
    worker((string) $jobs[$first]);
    expect(deliveries())->toHaveCount(1);
    ok(request('PUT', '/notifications/preferences', ['dailyExpiryDigest' => false, 'pushEvents' => false], $west), 200);
    worker((string) $jobs[$first], Fixture::LATER);
    worker((string) $jobs[$second], Fixture::LATER);
    expect(deliveries())->toHaveCount(1)->and(inbox($west)['unreadCount'])->toBe(2);
    expect($fixture->sql('SELECT DISTINCT state, error_code FROM outbox WHERE id IN (?, ?)', [$jobs[$first], $jobs[$second]]))
        ->toBe([['state' => 'failed', 'error_code' => 'FORBIDDEN']]);

    ok(request('PUT', '/notifications/preferences', ['dailyExpiryDigest' => false, 'pushEvents' => true], $west), 200);
    $post();
    $ready = $fixture->sql("SELECT id, payload->>'deviceId' AS device FROM outbox WHERE topic = 'notification_push' AND state = 'ready'");
    $jobs = array_column($ready, 'id', 'device');
    mock('PUT', '/status', ['path' => '/push/west-phone', 'status' => 410]);
    worker((string) $jobs[$first]);
    expect(deliveries())->toHaveCount(2);
    $devices = ok(request('GET', '/push/devices', actor: $west), 200)['rows'];
    expect(array_column($devices, 'enabled', 'id'))->toEqual([$first => false, $second => true]);
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read'", [uid($west)]);
    worker((string) $jobs[$second]);
    expect(deliveries())->toHaveCount(2)->and(inbox($west)['unreadCount'])->toBe(0);
    expect($fixture->sql('SELECT state, error_code FROM outbox WHERE id = ?', [$jobs[$second]])[0])
        ->toBe(['state' => 'failed', 'error_code' => 'FORBIDDEN']);
    expect($fixture->sql('SELECT trim_scale(qty)::text AS qty FROM holding'))->toBe([['qty' => '3']]);
})->skip(noMock(), 'The disposable push mock is disabled.');

test('account disablement that wins before fenced dispatch prevents network delivery', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    mock('DELETE', '/deliveries');
    $actor = Fixture::WEST;
    $receiver = new BrowserSubscription('/push/disabled');
    $device = ok(request('POST', '/push/devices', $receiver->input(), $actor))['id'];
    $test = ok(request('POST', '/push/devices/'.$device.'/test', [], $actor), 202);
    $id = job($fixture, 'notification_push', 'test:'.$test['id']);

    $gate = 8482;
    $fixture->sql('SELECT pg_advisory_lock(1345536257, ?)', [$gate]);
    $pending = new Process(workerCommand($id), null, workerEnvironment([
        'P3B_WORKER_CLOCK' => Fixture::NOW, 'P3B_WORKER_GATE_BEFORE_PUBLISH' => (string) $gate,
    ]));
    try {
        $pending->start();
        $deadline = microtime(true) + 8;
        do {
            $workers = $fixture->sql("SELECT count(*) AS total FROM pg_locks
                WHERE locktype = 'advisory' AND classid = 1345536257 AND objid = ? AND NOT granted", [$gate])[0]['total'];
            if ($workers !== 0 || ! $pending->isRunning()) {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        expect($workers)->toBe(1);
        $fixture->sql('UPDATE account SET enabled = false, auth_rev = auth_rev + 1 WHERE id = ?', [uid($actor)]);
    } finally {
        $fixture->sql('SELECT pg_advisory_unlock(1345536257, ?)', [$gate]);
        expect($pending->wait())->toBe(0, $pending->getErrorOutput());
    }
    expect(deliveries())->toBe([])
        ->and($fixture->sql('SELECT state, error_code FROM outbox WHERE id = ?', [$id])[0])
        ->toBe(['state' => 'failed', 'error_code' => 'UNAUTHENTICATED']);
})->skip(noMock(), 'The disposable push mock is disabled.');
