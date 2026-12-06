<?php

namespace Tests\Feature\M4Blackbox;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Support.php';

const PREFS = '/notifications/preferences';

function preferences(int $actor, bool $events, bool $digest = false): void
{
    $settings = ['pushEvents' => $events, 'dailyExpiryDigest' => $digest];
    expect(ok(request('PUT', PREFS, $settings, $actor, clock()), 200))->toEqual($settings);
}

/** @return array<string, mixed> */
function deliverInbox(int $actor, int $count, string $time = NOW): array
{
    return workUntil(
        fn () => get('/inbox', actor: $actor, time: $time),
        fn (array $inbox) => $inbox['unreadCount'] >= $count,
        $time,
    );
}

function pollJobs(string $time = NOW, int $count = 8): void
{
    for ($i = 0; $i < $count; $i++) {
        worker($time);
    }
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function enroll(int $actor, string $label, string $endpoint): string
{
    // .invalid endpoints are accepted only by the disposable mock transport.
    $parts = parse_url($endpoint);
    expect($parts['scheme'] ?? null)->toBe('https');
    expect($parts['host'] ?? '')->toEndWith('.invalid');
    expect(get('/push/config', actor: $actor)['available'])->toBeTrue();

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $ec = openssl_pkey_get_details($key)['ec'];
    $publicKey = "\x04".str_pad($ec['x'], 32, "\x00", STR_PAD_LEFT).str_pad($ec['y'], 32, "\x00", STR_PAD_LEFT);
    $device = post('/push/devices', ['label' => $label, 'endpoint' => $endpoint, 'keys' => [
        'p256dh' => base64url($publicKey), 'auth' => base64url(random_bytes(16)),
    ]], actor: $actor);
    expect($device)->toMatchArray(['label' => $label, 'enabled' => true]);

    return $device['id'];
}

/** @return list<string> */
function providerEndpoints(string $time = NOW): array
{
    return array_column(fixtureControl('push-deliveries', $time), 'endpoint');
}

function awaitPush(string $endpoint, string $time = NOW): void
{
    for ($claim = 0; $claim <= 16; $claim++) {
        $dispatches = providerEndpoints($time);
        if ($dispatches !== []) {
            expect($dispatches)->toBe([$endpoint]);

            return;
        }
        worker($time);
    }
    expect(providerEndpoints($time))->toBe([$endpoint]);
}

// D-069 §F/I. Fan-out excludes the posting principal for all three event classes.
test('own movement, correction and count are excluded while other readers receive inbox notices', function (): void {
    seed();
    $defaults = ['pushEvents' => false, 'dailyExpiryDigest' => false];
    expect(get(PREFS, actor: ADMIN))->toEqual($defaults);
    expect(get(PREFS, actor: WEST))->toEqual($defaults);
    $first = post('/receipts', receipt(A, qty: '2'));
    $one = deliverInbox(WEST, 1);
    expect($one['rows'])->toHaveCount(1);

    post('/events/'.$first['eventId'].'/corrections', ['mode' => 'reverse', 'reason' => 'Synthetic correction']);
    $two = deliverInbox(WEST, 2);
    expect($two['rows'])->toHaveCount(2);

    post('/receipts', receipt(A, qty: '5'));
    expect(deliverInbox(WEST, 3)['rows'])->toHaveCount(3);
    countAt(451, [observation(A, '5')], [A], NOW);
    $final = deliverInbox(WEST, 4);
    expect($final['rows'])->toHaveCount(4);
    expect(array_unique(array_column($final['rows'], 'id')))->toHaveCount(4);
    expect(get('/inbox')['rows'])->toBe([]);
    expect(get('/inbox', actor: EAST))->toMatchArray(['rows' => [], 'unreadCount' => 0]);

    $notice = '/inbox/'.$final['rows'][0]['id'];
    expect(get($notice, actor: WEST)['id'])->toBe($final['rows'][0]['id']);
    error(request('GET', $notice, actor: EAST), 404, 'NOT_FOUND');
    expect(get('/balances', ['placeId' => uid(A), 'itemId' => uid(ITEM)])['fit'])->toBe('5');
})->group(GROUP);

test('the default pushEvents preference leaves enrolled movement notices in the inbox only', function (): void {
    seed();
    expect(get(PREFS, actor: WEST))->toEqual(['pushEvents' => false, 'dailyExpiryDigest' => false]);
    $endpoint = fixtureControl('push-reset', NOW, 'reader')['reader'];
    enroll(WEST, 'Synthetic reader device', $endpoint);
    post('/receipts', receipt(A));
    expect(deliverInbox(WEST, 1)['rows'])->toHaveCount(1);
    pollJobs();
    expect(providerEndpoints())->toBe([]);
})->group(GROUP);

test('queued event push rechecks source read and the current opt-in at dispatch', function (string $change): void {
    seed();
    expect(get(PREFS, actor: WEST))->toEqual(['pushEvents' => false, 'dailyExpiryDigest' => false]);
    $endpoint = fixtureControl('push-reset', NOW, 'reader')['reader'];
    enroll(WEST, 'Synthetic reader device', $endpoint);
    preferences(WEST, events: true);

    post('/receipts', receipt(A));
    $fanout = deliverInbox(WEST, 1);
    $notice = '/inbox/'.$fanout['rows'][0]['id'];
    expect(providerEndpoints())->toBe([]);

    if ($change === 'revoke read') {
        grants(WEST, []);
        expect(get('/inbox', actor: WEST))->toMatchArray(['rows' => [], 'unreadCount' => 0]);
        error(request('GET', $notice, actor: WEST), 404, 'NOT_FOUND');
        error(request('PUT', $notice.'/read', ['read' => true], WEST), 404, 'NOT_FOUND');
    } else {
        preferences(WEST, events: false);
        expect(get($notice, actor: WEST)['id'])->toBe($fanout['rows'][0]['id']);
    }
    pollJobs();
    expect(providerEndpoints())->toBe([]);

    grants(WEST, [A => ['read', 'report']]);
    preferences(WEST, events: true);
    post('/receipts', receipt(A));
    awaitPush($endpoint);
    pollJobs();
    expect(providerEndpoints())->toBe([$endpoint]);
    expect(get('/balances', ['placeId' => uid(A), 'itemId' => uid(ITEM)])['fit'])->toBe('2');
})->with(['revoke read', 'turn off pushEvents'])->group(GROUP);

test('device tests and own export results can push with pushEvents disabled', function (string $kind): void {
    seed();
    expect(get(PREFS, actor: WEST))->toEqual(['pushEvents' => false, 'dailyExpiryDigest' => false]);
    $endpoint = fixtureControl('push-reset', NOW, 'reader')['reader'];
    $device = enroll(WEST, 'Synthetic reader device', $endpoint);
    $testPath = '/push/devices/'.$device.'/test';
    error(request('POST', $testPath, [], EAST), 404, 'NOT_FOUND');

    if ($kind === 'device test') {
        expect(post($testPath, [], actor: WEST, status: 202)['status'])->toBe('queued');
    } else {
        $export = post('/exports', ['view' => 'stock', 'query' => ['placeId' => uid(A)],
            'format' => 'csv', 'paper' => null, 'archive' => null], actor: WEST, status: 202);
        expect($export['status'])->toBe('queued');
        $inbox = deliverInbox(WEST, 1);
        expect($inbox['rows'])->toHaveCount(1);
        expect(get('/exports/'.$export['id'], actor: WEST)['status'])->toBe('ready');
    }

    awaitPush($endpoint);
    pollJobs();
    expect(providerEndpoints())->toBe([$endpoint]);
    expect(get(PREFS, actor: WEST)['pushEvents'])->toBeFalse();
})->with(['device test', 'export result'])->group(GROUP);

test('expiry digest defaults off, then pushes once per site day with only its own opt-in', function (): void {
    seed();
    expect(get(PREFS, actor: WEST))->toEqual(['pushEvents' => false, 'dailyExpiryDigest' => false]);
    $endpoint = fixtureControl('push-reset', NOW, 'reader')['reader'];
    enroll(WEST, 'Synthetic reader device', $endpoint);
    post('/lots', lot(452, '2026-10-14', '2026-10-14'), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '1', [allocation('1', 452)]), BASELINE);
    expect(deliverInbox(WEST, 1)['rows'])->toHaveCount(1);

    fixtureControl('digest', NOW);
    pollJobs();
    expect(providerEndpoints())->toBe([]);
    expect(get('/inbox', actor: WEST)['unreadCount'])->toBe(1);

    preferences(WEST, events: false, digest: true);
    $nextDay = '2026-10-16T13:00:00.000000Z';
    fixtureControl('digest', $nextDay);
    expect(deliverInbox(WEST, 2, $nextDay)['rows'])->toHaveCount(2);
    awaitPush($endpoint, $nextDay);
    fixtureControl('digest', $nextDay);
    pollJobs($nextDay);
    expect(providerEndpoints($nextDay))->toBe([$endpoint]);
    expect(get('/inbox', actor: WEST, time: $nextDay)['unreadCount'])->toBe(2);
})->group(GROUP);
