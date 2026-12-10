<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;

use App\Domain\Access\Access;
use App\Domain\Notifications\Notifications;
use App\Domain\Shared\Store;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;
use function Tests\Feature\M4Blackbox\countAt;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\observation;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

uses(ProjectionTestCase::class);

test('M7 inbox kinds preserve the authorized unread count and omit revoked entries from every facet', function (): void {
    $fixture = seed();
    $actor = Fixture::OTHER_ADMIN;
    $local = post('/receipts', receipt(A, qty: '2'), BASELINE)['eventId'];
    $remote = post('/receipts', receipt(B, qty: '2'), BASELINE)['eventId'];
    $correction = reverse($remote)['eventId'];
    foreach ([[1791, 'movement', $local], [1792, 'movement', $remote], [1793, 'correction', $correction]] as [$id, $kind, $event]) {
        $fixture->sql('INSERT INTO inbox_notice (id, account_id, kind, source_key, created_at) VALUES (?, ?, ?, ?, ?)',
            [uid($id), uid($actor), $kind, $event, Fixture::NOW]);
    }

    $path = '/operator/inbox';
    $page = get($path, ['kinds' => 'movement', 'limit' => 1], $actor);
    expect(array_column($page['rows'], 'id'))->toBe([uid(1792)])
        ->and($page['unreadCount'])->toBe(3)
        ->and(array_column($page['kindCounts'], 'count', 'kind'))->toBe([
            'movement' => 2, 'correction' => 1, 'count' => 0, 'export' => 0, 'digest' => 0,
        ]);
    $next = ['cursor' => $page['nextCursor'], 'limit' => 1];
    expect(array_column(get($path, $next + ['kinds' => 'movement'], $actor)['rows'], 'id'))->toBe([uid(1791)]);
    $wrongFilter = path($path, $next + ['kinds' => 'correction']);
    error(request('GET', $wrongFilter, actor: $actor), 422, 'INVALID_FIELD', '/cursor');
    expect(get($path, ['kinds' => 'correction,movement'], $actor)['rows'])->toHaveCount(3);
    foreach (['kinds=missing' => '/kinds/0', 'kinds=movement,movement' => '/kinds/1', 'kinds=movement&kinds=count' => '/kinds'] as $raw => $field) {
        error(request('GET', $path.'?'.$raw, actor: $actor), 422, 'INVALID_FIELD', $field);
    }

    $notice = '/inbox/'.uid(1793);
    expect(ok(request('PUT', $notice.'/read', ['read' => true], $actor), 200)['readAt'])->not->toBeNull();
    $unread = get($path, ['unreadOnly' => 'true', 'kinds' => 'movement'], $actor);
    expect($unread['unreadCount'])->toBe(2)
        ->and(array_column($unread['kindCounts'], 'count', 'kind')['correction'])->toBe(0);
    $fixture->sql("INSERT INTO capability (account_id, name, place_id, mode) VALUES (?, 'read', ?, 'deny')", [uid($actor), uid(B)]);
    $after = get($path, ['kinds' => 'correction'], $actor);
    expect($after['rows'])->toBe([])
        ->and($after['unreadCount'])->toBe(1)
        ->and(array_column($after['kindCounts'], 'count', 'kind')['correction'])->toBe(0)
        ->and(get('/inbox', actor: $actor))->not->toHaveKey('kindCounts');
    error(request('GET', $notice, actor: $actor), 404, 'NOT_FOUND');
    error(request('PUT', $notice.'/read', ['read' => false], $actor), 404, 'NOT_FOUND');
});

test('M7 operator inbox rejects a cursor after grant replacement in the same session', function (): void {
    $fixture = seed();
    $actor = Fixture::OTHER_ADMIN;
    foreach ([A, A, B] as $index => $place) {
        $event = post('/receipts', receipt($place), BASELINE)['eventId'];
        $fixture->sql("INSERT INTO inbox_notice (id, account_id, kind, source_key, created_at) VALUES (?, ?, 'movement', ?, ?)",
            [uid(1800 + $index), uid($actor), $event, Fixture::NOW]);
    }

    $page = get('/operator/inbox', ['limit' => 1], $actor);
    expect(array_column($page['rows'], 'id'))->toBe([uid(1802)])->and($page['nextCursor'])->not->toBeNull();

    grants($actor, [A => ['read']]);

    error(request('GET', path('/operator/inbox', ['cursor' => $page['nextCursor']]), actor: $actor), 422, 'INVALID_FIELD', '/cursor');
    expect(array_column(get('/operator/inbox', actor: $actor)['rows'], 'id'))->toBe([uid(1801), uid(1800)]);
});

test('M4 legacy inbox cursor is preserved across grant replacement in the same session', function (): void {
    $fixture = seed();
    $actor = Fixture::OTHER_ADMIN;
    foreach ([A, B, A] as $index => $place) {
        $event = post('/receipts', receipt($place), BASELINE)['eventId'];
        $fixture->sql("INSERT INTO inbox_notice (id, account_id, kind, source_key, created_at) VALUES (?, ?, 'movement', ?, ?)",
            [uid(1800 + $index), uid($actor), $event, Fixture::NOW]);
    }

    $page = get('/inbox', ['limit' => 1], $actor);
    expect(array_column($page['rows'], 'id'))->toBe([uid(1802)])
        ->and($page['nextCursor'])->not->toBeNull()
        ->and($page)->not->toHaveKey('kindCounts');

    grants($actor, [A => ['read']]);

    $after = get('/inbox', ['cursor' => $page['nextCursor'], 'limit' => 2], $actor);
    expect(array_column($after['rows'], 'id'))->toBe([uid(1800)])
        ->and($after['unreadCount'])->toBe(2)
        ->and($after['nextCursor'])->toBeNull()
        ->and($after)->not->toHaveKey('kindCounts');
});

test('M7 inbox list and detail agree on current tagged custody for allocations and matched counts', function (): void {
    $fixture = seed();
    $actor = Fixture::WEST;
    $unit = 1850;
    $tagged = [allocation('1', unit: $unit)];
    post('/units/tracked', ['id' => uid($unit), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'Synthetic inbox unit'], BASELINE);
    $receipt = post('/receipts', receipt(A, Fixture::SERIAL, '1', $tagged), BASELINE)['eventId'];
    $observed = observation(A, '1', Fixture::SERIAL);
    $observed['key']['unitId'] = uid($unit);
    $count = countAt(1851, [$observed], [A], Fixture::NOW)['eventId'];
    expect($fixture->legs($count))->toBe([]);
    foreach ([[1852, 'movement', $receipt], [1853, 'count', $count]] as [$id, $kind, $event]) {
        $fixture->sql('INSERT INTO inbox_notice (id, account_id, kind, source_key, created_at) VALUES (?, ?, ?, ?, ?)',
            [uid($id), uid($actor), $kind, $event, Fixture::NOW]);
    }

    $visible = get('/operator/inbox', actor: $actor);
    expect($visible['rows'])->toBe([get('/inbox/'.uid(1853), actor: $actor), get('/inbox/'.uid(1852), actor: $actor)])
        ->and($visible['unreadCount'])->toBe(2);

    post('/transfers', ['lines' => [line(Fixture::SERIAL, '1', $tagged) + [
        'from' => uid(A), 'to' => uid(B), 'condition' => 'fit',
    ]]], Fixture::LATER);

    $hidden = get('/operator/inbox', actor: $actor);
    expect($hidden['rows'])->toBe([])->and($hidden['unreadCount'])->toBe(0)
        ->and(array_sum(array_column($hidden['kindCounts'], 'count')))->toBe(0);
    foreach ([1852, 1853] as $id) {
        error(request('GET', '/inbox/'.uid($id), actor: $actor), 404, 'NOT_FOUND');
    }
});

test('M7 operator inbox batches event and digest source reads across a large authorized and hidden history', function (): void {
    $fixture = seed();
    $actor = Fixture::WEST;
    $fixture->sql('INSERT INTO notification_preference (account_id, daily_expiry_digest) VALUES (?, true)', [uid($actor)]);
    for ($index = 0; $index < 120; $index++) {
        $place = $index % 2 === 0 ? A : B;
        $event = post('/receipts', receipt($place), BASELINE)['eventId'];
        $readAt = $index % 4 < 2 ? null : Fixture::NOW;
        $day = sprintf('2026-%02d-%02d', intdiv($index, 20) + 1, $index % 20 + 1);
        $places = $place === A ? '{'.uid(A).'}' : '{'.uid(A).','.uid(B).'}';
        $fixture->sql('INSERT INTO expiry_digest (account_id, site_day, required_places, expired_rows, soon_rows)
            VALUES (?, ?, ?, 3, 4)', [uid($actor), $day, $places]);
        $fixture->sql("INSERT INTO inbox_notice (id, account_id, kind, source_key, created_at, read_at)
            VALUES (?, ?, 'movement', ?, ?, ?), (?, ?, 'digest', ?, ?, ?)",
            [uid(2000 + $index), uid($actor), $event, Fixture::NOW, $readAt,
                uid(3000 + $index), uid($actor), $day, Fixture::NOW, $readAt]);
    }

    $store = new Store;
    $store->db->transaction(function () use ($store, $actor): void {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $notifications = new Notifications($store, Access::principal($store, uid($actor)));
        $filter = ['cursor' => null, 'limit' => 50, 'unreadOnly' => false, 'kinds' => []];
        $store->db->enableQueryLog();
        try {
            $page = $notifications->page($filter);
            $queries = count($store->db->getQueryLog());
        } finally {
            $store->db->disableQueryLog();
            $store->db->flushQueryLog();
        }

        expect(array_column($page['rows'], 'id'))->toBe(array_map(uid(...), range(3118, 3020, -2)))
            ->and($page['unreadCount'])->toBe(60)
            ->and(array_column($page['kindCounts'], 'count', 'kind'))->toBe([
                'movement' => 60, 'correction' => 0, 'count' => 0, 'export' => 0, 'digest' => 60,
            ])
            ->and($page['rows'][0])->toBe($notifications->read(uid(3118)))
            ->and($page['nextCursor'])->not->toBeNull();
        $next = $notifications->page(array_replace($filter, ['cursor' => $page['nextCursor'], 'limit' => 200]));
        expect(array_column($next['rows'], 'id'))->toBe(array_map(uid(...), [...range(3018, 3000, -2), ...range(2118, 2000, -2)]))
            ->and($next['rows'][10])->toBe($notifications->read(uid(2118)))
            ->and($next['nextCursor'])->toBeNull();
        expect($queries)->toBeLessThanOrEqual(7);

        $legacy = $notifications->page(['cursor' => null, 'limit' => 50, 'unreadOnly' => false]);
        expect($legacy['rows'])->toBe($page['rows'])->and($legacy['unreadCount'])->toBe(60);
        $legacyNext = $notifications->page(['cursor' => $legacy['nextCursor'], 'limit' => 200, 'unreadOnly' => false]);
        expect($legacyNext['rows'])->toBe($next['rows'])->and($legacyNext['unreadCount'])->toBe(60);
    });
});
