<?php

namespace Tests\Feature\M4Notifications;

use App\Domain\Exports\ExportWork;
use App\Domain\Reports\ReportBrowse;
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
    expect($commands)->toContain('php artisan kufang:media-maintenance', 'php artisan kufang:expiry-digest');
    expect(in_array('php artisan kufang:worker-once', $commands, true))->toBeFalse();
});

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
