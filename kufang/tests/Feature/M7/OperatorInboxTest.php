<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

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
    $wrongFilter = \Tests\Feature\M4Blackbox\path($path, $next + ['kinds' => 'correction']);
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
