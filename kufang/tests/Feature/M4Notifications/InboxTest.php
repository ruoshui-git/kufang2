<?php

namespace Tests\Feature\M4Notifications;

use App\Domain\Exports\ExportWork;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\Wire;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;
use function Tests\Feature\M3Blackbox\clock;
use function Tests\Feature\M3Blackbox\countInput;
use function Tests\Feature\M3Blackbox\transfer;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../M3Blackbox/Support.php';

test('the scheduler enqueues maintenance and digest work for the dedicated worker', function (): void {
    $schedule = new Process([PHP_BINARY, 'artisan', 'schedule:list', '--json'], env: ['CACHE_STORE' => 'array']);
    $schedule->mustRun();
    $commands = array_column(json_decode($schedule->getOutput(), true, 512, JSON_THROW_ON_ERROR), 'command');
    expect($commands)->toContain('php artisan kufang:scheduler-tick');
    expect(in_array('php artisan kufang:worker-once', $commands, true))->toBeFalse();
});

test('the scheduler runs both commands under the worker role with the database cache store', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $settings = ['pushEvents' => false, 'dailyExpiryDigest' => true];
    expect(ok(request('PUT', '/notifications/preferences', $settings, Fixture::WEST), 200))->toEqual($settings);
    $password = (string) getenv('KUFANG_TEST_WORKER_DB_PASSWORD');
    expect($password)->not->toBe('');
    $fixture->sql('UPDATE m4_media_scan SET horizon_seconds = NULL, after_digest = NULL');
    // schedule:run reads its pause signal from public.cache and takes overlap locks in public.cache_locks. The
    // scheduled children inherit this login. Laravel still prints DONE for a child that exits nonzero and only logs
    // the failure, so each command must also leave its committed effect: the recorded retention horizon and the digest.
    $run = new Process([PHP_BINARY, 'artisan', 'schedule:run', '--no-interaction'], env: [
        'DB_USERNAME' => 'kufang_worker_runtime', 'DB_PASSWORD' => $password, 'CACHE_STORE' => 'database',
        'P3B_WORKER_CLOCK' => '2026-10-15T12:00:00.000000Z', 'KUFANG_MEDIA_RETENTION_SECONDS' => '31536000',
    ] + getenv(), timeout: 60);
    try {
        $run->run();
        $output = $run->getErrorOutput().$run->getOutput();
        expect($run->getExitCode())->toBe(0, $output);
        expect($output)->not->toContain('SQLSTATE');
        expect($output)->not->toMatch('/failed with exit code|Skipping/i');
        expect($output)->toMatch('/kufang:scheduler-tick.*DONE/');
        $status = new Process([PHP_BINARY, 'artisan', 'kufang:ops-status', '--json']);
        $status->mustRun();
        $heartbeat = json_decode($status->getOutput(), true, flags: JSON_THROW_ON_ERROR)['scheduler'];
        expect($heartbeat['lastSuccessAt'])->not->toBeNull()
            ->and($heartbeat['ageSeconds'])->toBeLessThan(10);
        expect($fixture->sql('SELECT horizon_seconds FROM m4_media_scan'))->toBe([['horizon_seconds' => 31536000]]);
        expect($fixture->sql('SELECT account_id, site_day FROM expiry_digest'))
            ->toBe([['account_id' => uid(Fixture::WEST), 'site_day' => '2026-10-15']]);
        $lastTick = $fixture->sql('SELECT succeeded_at FROM scheduler_heartbeat');
        $fixture->sql('REVOKE UPDATE (after_digest, horizon_seconds) ON m4_media_scan FROM kufang_worker');
        try {
            $failed = new Process([PHP_BINARY, 'artisan', 'kufang:scheduler-tick'], env: $run->getEnv());
            expect($failed->run())->toBe(1);
            expect($fixture->sql('SELECT succeeded_at FROM scheduler_heartbeat'))->toBe($lastTick);
        } finally {
            $fixture->sql('GRANT UPDATE (after_digest, horizon_seconds) ON m4_media_scan TO kufang_worker');
        }
    } finally {
        $fixture->sql('UPDATE m4_media_scan SET horizon_seconds = NULL, after_digest = NULL');
    }
});

/** @param list<string> $headers */
function enrollmentCookie(array $headers): string
{
    $cookies = array_values(array_filter($headers,
        static fn (string $line): bool => str_starts_with($line, 'Set-Cookie: kufang_push_enrollment=')));
    expect($cookies)->toHaveCount(1);
    expect(strtolower($cookies[0]))->toContain('secure', 'httponly', 'samesite=lax');
    $cookie = explode(';', substr($cookies[0], strlen('Set-Cookie: ')), 2)[0];

    return substr($cookie, strlen('kufang_push_enrollment='));
}

function browserCookies(int $actor, string $proof): string
{
    return 'kufang_session='.Wire::base64url(\tokens($actor)[0]).'; kufang_push_enrollment='.$proof;
}

test('logout requires proof bound to this enrolled device and account', function (string $case, bool $retired): void {
    $fixture = new Fixture;
    $fixture->reset();
    $subscription = (new BrowserSubscription('/push/logout-first'))->input();
    $enrolled = request('POST', '/push/devices', $subscription, Fixture::WEST);
    $first = ok($enrolled);
    $proof = enrollmentCookie($enrolled[2]);
    $second = ok(request('POST', '/push/devices', (new BrowserSubscription('/push/logout-second'))->input(), Fixture::WEST));
    $foreign = ok(request('POST', '/push/devices', (new BrowserSubscription('/push/logout-foreign'))->input(), Fixture::EAST));
    $id = match ($case) {
        'different device' => $second['id'],
        'other account' => $foreign['id'],
        default => $first['id'],
    };
    $actor = $case === 'other account' ? Fixture::EAST : Fixture::WEST;
    $headers = ['X-Kufang-Push-Device' => $id];
    if ($case !== 'missing proof') {
        $headers['Cookie'] = browserCookies($actor, $case === 'invalid proof' ? 'invalid' : $proof);
    }
    if ($case === 'stale proof') {
        $reenrolled = request('POST', '/push/devices', $subscription, Fixture::WEST);
        expect(ok($reenrolled)['id'])->toBe($id);
        expect(enrollmentCookie($reenrolled[2]))->not->toBe($proof);
    }
    if ($case === 'legacy reenrollment') {
        $fixture->sql('UPDATE push_device SET enrollment_digest = NULL WHERE id = ?', [$id]);
        $again = request('POST', '/push/devices', $subscription, Fixture::WEST);
        expect(ok($again)['id'])->toBe($id);
        $headers['Cookie'] = browserCookies($actor, enrollmentCookie($again[2]));
    }
    error(request('DELETE', '/session', actor: $actor, headers: ['X-CSRF-Token' => 'invalid'] + $headers), 403, 'CSRF');
    error(request('DELETE', '/session', actor: $actor, headers: ['Cookie' => 'kufang_push_enrollment='.$proof] + $headers), 401, 'UNAUTHENTICATED');
    $enabled = static fn (string $device): bool => $fixture->sql('SELECT enabled FROM push_device WHERE id = ?', [$device])[0]['enabled'];
    expect($enabled($first['id']))->toBeTrue();
    expect(ok(request('DELETE', '/session', actor: $actor, headers: $headers), 200))->toBe(['signedOut' => true]);
    error(request('GET', '/push/devices', actor: $actor), 401, 'UNAUTHENTICATED');
    expect($enabled($first['id']))->toBe(! $retired)
        ->and($enabled($second['id']))->toBeTrue()
        ->and($enabled($foreign['id']))->toBeTrue();
})->with([
    'matching browser' => ['matching proof', true],
    'different UUID on this account' => ['different device', false],
    'different account' => ['other account', false],
    'missing proof' => ['missing proof', false],
    'invalid proof' => ['invalid proof', false],
    'stale proof' => ['stale proof', false],
    'legacy enrollment' => ['legacy reenrollment', true],
])->skip(noMock(), 'Requires the disposable push mock.');

test('a same-origin fresh tab can recover a token scoped to logout', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $enrolled = request('POST', '/push/devices', (new BrowserSubscription('/push/recovery-first'))->input(), Fixture::WEST);
    $first = ok($enrolled);
    $enrollment = browserCookies(Fixture::WEST, enrollmentCookie($enrolled[2]));
    $second = ok(request('POST', '/push/devices', (new BrowserSubscription('/push/recovery-second'))->input(), Fixture::WEST));
    $path = '/session/logout-token';
    $origin = ['Origin' => \testOrigin()];
    $fresh = $origin + ['X-CSRF-Token' => ''];
    $recover = static fn (int $actor, array $headers) => \send('POST', $path, [], $actor, $headers);
    $logout = static fn (int $actor, array $headers) => request('DELETE', '/session', actor: $actor, headers: $headers);

    // A direct logout without a token still fails, and recovery is same-origin only.
    error($logout(Fixture::WEST, $fresh), 403, 'CSRF');
    error($recover(Fixture::WEST, ['Origin' => 'https://unrelated.invalid'] + $fresh), 403, 'CSRF');
    error($recover(Fixture::WEST, ['Cookie' => ''] + $fresh), 401, 'UNAUTHENTICATED');
    $recovered = $recover(Fixture::WEST, $fresh);
    $proof = ok($recovered, 200);
    expect($recovered[2])->toContain('Cache-Control: no-store, private');
    expect($proof)->toMatchArray(ok(request('GET', '/session', actor: Fixture::WEST), 200));
    $logoutHeaders = ['X-CSRF-Token' => $proof['csrfToken']] + $origin;
    error($logout(Fixture::WEST, ['Origin' => 'https://unrelated.invalid'] + $logoutHeaders), 403, 'CSRF');
    error($logout(Fixture::EAST, $logoutHeaders), 403, 'CSRF');
    error(request('PUT', '/preferences/display', ['density' => 'compact', 'textSize' => 'normal'], Fixture::WEST, $logoutHeaders), 403, 'CSRF');

    $response = $logout(Fixture::WEST, $logoutHeaders + ['Cookie' => $enrollment]);
    expect(ok($response, 200))->toBe(['signedOut' => true]);
    expect(implode("\n", $response[2]))->toContain('Set-Cookie: kufang_session=;', 'Max-Age=0');
    error(request('GET', '/push/devices', actor: Fixture::WEST), 401, 'UNAUTHENTICATED');
    expect($fixture->sql('SELECT enabled FROM push_device WHERE id = ?', [$first['id']])[0]['enabled'])->toBeFalse()
        ->and($fixture->sql('SELECT enabled FROM push_device WHERE id = ?', [$second['id']])[0]['enabled'])->toBeTrue();

    $proof = ok($recover(Fixture::OTHER_ADMIN, $fresh), 200);
    expect(ok($logout(Fixture::OTHER_ADMIN, ['X-CSRF-Token' => $proof['csrfToken']] + $origin), 200))->toBe(['signedOut' => true]);
    error(request('GET', '/session', actor: Fixture::OTHER_ADMIN), 401, 'UNAUTHENTICATED');
})->skip(noMock(), 'Requires the disposable push mock.');

test('native postings create one committed intent and other whole readers see the scoped inbox', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $readers = [Fixture::WEST, Fixture::OTHER_ADMIN];
    $body = receipt(Fixture::ROOM, qty: '4');
    error(request('POST', '/receipts', $body, headers: ['X-P3A-Fault' => 'rollback-before-commit']), 503, 'RETRYABLE');
    expect($fixture->sql("SELECT id FROM outbox WHERE topic = 'notification_fanout'"))->toBe([]);
    $first = ok(request('POST', '/receipts', $body, headers: key(8401)));
    expect(ok(request('POST', '/receipts', $body, headers: key(8401))))->toEqual($first);
    $sent = ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1')));
    $undone = reverse($sent['eventId']);
    $countId = uid(8410);
    $later = clock(Fixture::LATER);
    $review = ok(request('POST', '/counts', ['id' => $countId] + countInput([Fixture::ROOM], [target(Fixture::ROOM, '4', Fixture::PLAIN)]), headers: $later));
    expect($fixture->sql("SELECT id FROM outbox WHERE topic = 'notification_fanout'"))->toHaveCount(3);
    $count = ok(request('POST', '/counts/'.$countId.'/confirm', ['reviewDigest' => $review['reviewDigest']], headers: $later));
    expect($fixture->legs($count['eventId']))->toBe([]);
    expect(inbox(Fixture::WEST))->toBe(['rows' => [], 'unreadCount' => 0, 'nextCursor' => null]);
    foreach ([$first, $sent, $undone, $count] as $event) {
        $id = job($fixture, 'notification_fanout', 'event:'.$event['eventId']);
        $time = $event === $count ? Fixture::LATER : Fixture::NOW;
        worker($id, $time);
        worker($id, $time);
    }
    expect(inbox(Fixture::ADMIN)['rows'])->toBe([])->and(inbox(Fixture::EAST)['rows'])->toBe([]);
    $whole = inbox(Fixture::OTHER_ADMIN);
    $local = inbox(Fixture::WEST);
    expect($whole['unreadCount'])->toBe(4)->and(array_count_values(array_column($whole['rows'], 'kind')))
        ->toEqual(['movement' => 2, 'correction' => 1, 'count' => 1])
        ->and($local['unreadCount'])->toBe(2)
        ->and(array_column($local['rows'], 'href'))->toBe(['/events/'.$count['eventId'], '/events/'.$first['eventId']]);
    $page = inbox(Fixture::WEST, '?limit=1');
    expect($page['rows'])->toHaveCount(1)->and($page['unreadCount'])->toBe(2);
    $query = '?cursor='.rawurlencode($page['nextCursor']);
    expect(inbox(Fixture::WEST, $query)['rows'])->toBe([$local['rows'][1]]);
    error(request('GET', '/inbox'.$query, actor: $readers[1]), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', '/inbox'.$query.'&unreadOnly=true', actor: $readers[0]), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', '/inbox?unreadOnly=1', actor: $readers[0]), 422, 'INVALID_FIELD', '/unreadOnly');

    $notice = '/inbox/'.$local['rows'][0]['id'];
    $receipt = key(8420);
    error(request('GET', $notice, actor: Fixture::OTHER_ADMIN), 404, 'NOT_FOUND');
    $read = ok(request('PUT', $notice.'/read', ['read' => true], Fixture::WEST, $receipt), 200);
    expect($read['readAt'])->not->toBeNull()
        ->and(ok(request('GET', $notice, actor: Fixture::WEST), 200))->toBe($read)
        ->and(inbox(Fixture::WEST, '?unreadOnly=true')['rows'])->toBe([$local['rows'][1]]);
    error(request('PUT', $notice.'/read', ['read' => false], Fixture::WEST, $receipt), 409, 'KEY_CONFLICT');
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read'", [uid(Fixture::WEST)]);
    error(request('GET', $notice, actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('PUT', $notice.'/read', ['read' => true], Fixture::WEST, $receipt), 404, 'NOT_FOUND');
    expect(inbox(Fixture::WEST))->toEqual(['rows' => [], 'unreadCount' => 0, 'nextCursor' => null]);
    $fixture->grant(Fixture::WEST, ['read'], Fixture::WEST_TEMPLE);
    expect(ok(request('PUT', $notice.'/read', ['read' => true], Fixture::WEST, $receipt), 200))->toEqual($read);
    $unread = ok(request('PUT', $notice.'/read', ['read' => false], Fixture::WEST), 200);
    expect($unread['readAt'])->toBeNull()->and(inbox(Fixture::WEST)['unreadCount'])->toBe(2);
});

test('expiry scheduler uses the site day, shared expiry rows and the retained place scope', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $west = Fixture::WEST;
    $settings = ['pushEvents' => false, 'dailyExpiryDigest' => true];
    foreach ([$west, Fixture::GRANTEE] as $actor) {
        expect(ok(request('PUT', '/notifications/preferences', $settings, $actor), 200))->toEqual($settings);
    }
    foreach ([[8431, '2026-10-14'], [8432, '2026-11-01']] as [$id, $date]) {
        ok(request('POST', '/lots', lot($id, $date, $date)));
        ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '2', [allocation('2', $id)])));
    }
    $command = [PHP_BINARY, 'artisan', 'kufang:expiry-digest'];
    run($command, '2026-10-15T11:59:59.000000Z');
    expect($fixture->sql('SELECT * FROM expiry_digest'))->toBe([]);
    run($command);
    run($command);
    $daily = $fixture->sql('SELECT * FROM expiry_digest ORDER BY account_id');
    expect($daily)->toHaveCount(2)
        ->and($daily[0]['required_places'])->toBe('{'.uid(Fixture::ROOM).'}')
        ->and($daily[0]['expired_rows'])->toBe(1)
        ->and($daily[0]['soon_rows'])->toBe(1)
        ->and($daily[1]['required_places'])->toBe('{}');
    expect($fixture->sql("SELECT id FROM outbox WHERE topic = 'notification_digest'"))->toHaveCount(1);
    $mock = ! noMock();
    if ($mock) {
        mock('DELETE', '/deliveries');
        $receiver = new BrowserSubscription('/push/digest');
        $enrolled = ok(request('POST', '/push/devices', $receiver->input(), $west));
    }
    worker(job($fixture, 'notification_digest', uid($west).':2026-10-15'));
    $entry = inbox($west)['rows'][0];
    expect($entry['kind'])->toBe('digest')->and($entry['href'])->toBe('/browse/expiry?asOfDay=2026-10-15&placeId='.uid(Fixture::ROOM))
        ->and($entry['body'])->toContain('2026-10-15', '已过期 1 条', '到期 1 条')
        ->and(inbox(Fixture::GRANTEE)['rows'])->toBe([])
        ->and(inbox(Fixture::OTHER_ADMIN)['rows'])->toBe([]);
    if ($mock) {
        worker(job($fixture, 'notification_push', $entry['id'].':'.$enrolled['id']));
        expect(deliveries())->toHaveCount(1);
        expect($receiver->decrypt(deliveries()[0]))->toHaveKeys(['id', 'message']);
    }
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read'", [uid($west)]);
    expect(inbox($west)['unreadCount'])->toBe(0);
    error(request('GET', '/inbox/'.$entry['id'], actor: $west), 404, 'NOT_FOUND');
    $fixture->grant($west, ['read'], Fixture::WEST_TEMPLE);
    expect(inbox($west)['unreadCount'])->toBe(1);
    ok(request('PUT', '/notifications/preferences', ['pushEvents' => false, 'dailyExpiryDigest' => false], $west), 200);
    expect(inbox($west)['unreadCount'])->toBe(0);
})->skip(! class_exists(ReportBrowse::class), 'Requires the S1 report projection.');

test('two simultaneous digest schedulers commit one daily digest and one intent', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $actor = uid(Fixture::WEST);
    ok(request('PUT', '/notifications/preferences', ['pushEvents' => false, 'dailyExpiryDigest' => true], Fixture::WEST), 200);
    ok(request('POST', '/lots', lot(8441, '2026-10-14', '2026-10-14')));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '2', [allocation('2', 8441)])));

    $fixture->db->beginTransaction();
    $fixture->sql('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['notification-account:'.$actor]);
    $pid = $fixture->sql('SELECT pg_backend_pid() AS pid')[0]['pid'];
    $command = [PHP_BINARY, 'artisan', 'kufang:expiry-digest'];
    $environment = workerEnvironment(['P3B_WORKER_CLOCK' => Fixture::NOW]);
    $schedulers = [new Process($command, env: $environment, timeout: 20), new Process($command, env: $environment, timeout: 20)];
    try {
        foreach ($schedulers as $scheduler) {
            $scheduler->start();
        }
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $waiting = $fixture->sql(<<<'SQL'
                SELECT count(*) AS total FROM pg_locks waiter JOIN pg_locks holder
                    USING (locktype, database, classid, objid, objsubid)
                WHERE holder.pid = ? AND holder.granted AND NOT waiter.granted AND holder.locktype = 'advisory'
                SQL, [$pid])[0]['total'];
            if ($waiting === 2) {
                break;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);
        expect($waiting)->toBe(2);
    } finally {
        $fixture->db->commit();
        foreach ($schedulers as $scheduler) {
            if ($scheduler->isStarted()) {
                expect($scheduler->wait())->toBe(0, $scheduler->getErrorOutput().$scheduler->getOutput());
            }
        }
    }

    expect($fixture->sql('SELECT account_id, site_day, expired_rows, soon_rows FROM expiry_digest'))
        ->toBe([['account_id' => $actor, 'site_day' => '2026-10-15', 'expired_rows' => 1, 'soon_rows' => 0]]);
    expect($fixture->sql("SELECT effect_key FROM outbox WHERE topic = 'notification_digest'"))
        ->toBe([['effect_key' => $actor.':2026-10-15']]);
});

test('terminal export notices reach the authorized owner independently of event push preference', function (): void {
    $fixture = new Fixture;
    $fixture->reset();
    $actor = Fixture::WEST;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM)));
    $mock = ! noMock();
    if ($mock) {
        mock('DELETE', '/deliveries');
        $receiver = new BrowserSubscription('/push/export');
        $device = ok(request('POST', '/push/devices', $receiver->input(), $actor));
    }
    $export = ok(request('POST', '/exports', [
        'view' => 'stock', 'query' => (object) ['placeId' => uid(Fixture::ROOM)], 'format' => 'csv',
    ], $actor), 202);
    worker(job($fixture, 'm4_export', $export['id']));
    expect(inbox($actor)['unreadCount'])->toBe(0);
    worker(job($fixture, 'notification_fanout', 'export:'.$export['id']));
    $entry = inbox($actor)['rows'][0];
    expect($entry['kind'])->toBe('export')->and($entry['title'])->toBe('导出已完成')
        ->and($entry['href'])->toBe('/exports/'.$export['id'])
        ->and(inbox(Fixture::OTHER_ADMIN)['rows'])->toBe([]);
    if ($mock) {
        worker(job($fixture, 'notification_push', $entry['id'].':'.$device['id']));
        expect(deliveries())->toHaveCount(1);
        expect($receiver->decrypt(deliveries()[0]))->toHaveKeys(['id', 'message']);
    }
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'report'", [uid($actor)]);
    error(request('GET', '/inbox/'.$entry['id'], actor: $actor), 404, 'NOT_FOUND');
})->skip(! class_exists(ExportWork::class) || ! class_exists(ReportBrowse::class), 'Requires the S1 projection and S2 export worker.');

test('operator key generation refuses overwrite and keeps keys out of standard output', function (): void {
    $path = sys_get_temp_dir().'/kufang-vapid-'.bin2hex(random_bytes(10));
    $arguments = [PHP_BINARY, 'artisan', 'kufang:push-keys-generate', '--output', $path];
    try {
        $first = new Process($arguments);
        $first->mustRun();
        $bytes = file_get_contents($path);
        expect($bytes)->not->toBeFalse()->and(fileperms($path) & 0777)->toBe(0600);
        $keys = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        expect($keys)->toHaveKeys(['privateKey', 'publicKey'])
            ->and($first->getOutput())->not->toContain($keys['privateKey'], $keys['publicKey'])
            ->and($first->getErrorOutput())->not->toContain($keys['privateKey']);
        $again = new Process($arguments);
        expect($again->run())->toBe(1)->and(file_get_contents($path))->toBe($bytes);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});
