<?php

namespace Tests\Feature\M3Movements;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;
use function Tests\Feature\M3Blackbox\clock;
use function Tests\Feature\M3Blackbox\deny;
use function Tests\Feature\M3Blackbox\onlyRead;
use function Tests\Feature\M5Blackbox\room;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/../M3Blackbox/Support.php';

/** @return array<string, mixed> */
function movementPage(string $path, string $component, int $actor = Fixture::ADMIN): array
{
    [$status, $body, $headers] = \sendRaw('GET', $path, actor: $actor, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(200, $body);
    $page = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    expect($page['component'])->toBe($component);
    expect(strtolower(implode("\n", $headers)))->toMatch('/^cache-control: [^\n]*\bprivate\b/m')
        ->toMatch('/^cache-control: [^\n]*\bno-store\b/m');

    return $page['props'];
}

test('damage portions have numeric cursors, preserve an original after an undo and hide future or unrelated source choices', function (): void {
    $fixture = new Intake;
    $fixture->native->grant(Fixture::ADMIN, ['damage', 'repair']);
    $fixture->native->grant(Fixture::WEST, ['repair'], Fixture::ROOM);
    $scope = ['from' => uid(Fixture::ROOM), 'to' => uid(Fixture::ROOM)];
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '12')));
    $damaged = [];
    foreach (['3', '3', '3'] as $qty) {
        $damaged[] = ok(request('POST', '/damage', ['lines' => [line(Fixture::PLAIN, $qty) + $scope]]))['eventId'];
    }
    $arrivals = array_column($fixture->sql('SELECT id::text FROM stock_delta WHERE qty > 0 AND event_id IN (?,?,?) ORDER BY stock_delta.id', $damaged), 'id');
    $repair = line(Fixture::PLAIN, '1') + $scope;
    $repair['allocations'][0]['damageFrom'] = [['deltaId' => $arrivals[0], 'qty' => '1']];
    $repairId = ok(request('POST', '/repairs', ['lines' => [$repair]]))['eventId'];

    $path = '/damage/pending?limit=2';
    $first = onlyRead($path, Fixture::WEST);
    expect(array_column($first['rows'], 'arrivalDeltaId'))->toBe(array_slice($arrivals, 0, 2))
        ->and(array_column($first['rows'], 'remaining'))->toBe(['2', '3']);
    $withCursor = $path.'&cursor='.urlencode($first['nextCursor']);
    expect(array_column(onlyRead($withCursor, Fixture::WEST)['rows'], 'arrivalDeltaId'))->toBe([$arrivals[2]]);
    deny($fixture, 'GET', $withCursor, null, 422, 'INVALID_FIELD', '/cursor');
    deny($fixture, 'GET', $withCursor.'&itemId='.uid(Fixture::PLAIN), null, 422, 'INVALID_FIELD', '/cursor', actor: Fixture::WEST);

    reverse($repairId);
    ok(request('POST', '/damage', ['lines' => [line(Fixture::PLAIN, '1') + $scope]],
        headers: clock('2026-10-15T16:01:00.000000Z')));
    $list = onlyRead('/damage/pending', Fixture::WEST);
    expect(array_column($list['rows'], 'arrivalDeltaId'))->toBe($arrivals)
        ->and(array_column($list['rows'], 'remaining'))->toBe(['3', '3', '3']);
    $page = movementPage('/movements/new/damage?action=repair&arrival='.$arrivals[2].','.$arrivals[0], 'MovementDraft', Fixture::WEST);
    expect($page['initial']['kind'])->toBe('repair')
        ->and(array_map(fn ($row) => $row['allocations'][0]['damageFrom'][0]['deltaId'], $page['initial']['input']['lines']))
        ->toBe([$arrivals[2], $arrivals[0]]);
    [$denied, $body] = \sendRaw('GET', '/movements/new/damage?action=repair&arrival='.$arrivals[0], actor: Fixture::EAST);
    expect($denied)->toBe(404)
        ->and(json_decode($body, true, 512, JSON_THROW_ON_ERROR))->toBe(['error' => ['code' => 'NOT_FOUND', 'field' => null]]);
})->group('m3-s1');

test('approval review preserves four zero-net totals and scopes the pending list before paging', function (): void {
    $fixture = new Intake;
    $fixture->native->grant(Fixture::WEST, ['approve'], Fixture::WEST_TEMPLE);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    ok(request('POST', '/receipts', receipt(Fixture::SHELF, qty: '2')));
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, qty: '1')));
    ok(request('POST', '/approvals', ['id' => uid(500), 'command' => 'stock_loss', 'input' => [
        'purpose' => 'loss',
        'lines' => [line(Fixture::PLAIN, '1') + ['from' => uid(Fixture::OTHER_ROOM), 'condition' => 'fit']],
    ]]));
    $count = ok(request('POST', '/counts', [
        'id' => uid(501), 'placeIds' => [uid(Fixture::ROOM), uid(Fixture::SHELF)],
        'observations' => [target(Fixture::ROOM, '2') + ['reason' => 'Synthetic decrease'], target(Fixture::SHELF, '3') + ['reason' => 'Synthetic increase']],
    ]));
    $proposal = ok(request('POST', '/approvals', ['id' => uid(502), 'command' => 'count_confirm',
        'input' => ['countId' => $count['id'], 'reviewDigest' => $count['reviewDigest']],
    ]));
    $list = onlyRead('/approvals?limit=1', Fixture::WEST);
    expect($list['rows'])->toHaveCount(1)
        ->and($list['rows'][0]['id'])->toBe(uid(502))
        ->and($list['rows'][0]['status'])->toBe('pending')->and($list['nextCursor'])->toBeNull();
    expect(onlyRead('/approvals', Fixture::EAST)['rows'])->toBe([]);
    $path = '/approvals/'.uid(502);
    $props = movementPage($path, 'ApprovalReview', Fixture::WEST);
    expect($props['data']['basisDigest'])->toBe($proposal['basisDigest'])
        ->and($props['review']['canApprove'])->toBeTrue()
        ->and($props['review']['totals'])->toEqual([['baseUnit' => 'm2ea', 'increase' => '1', 'decrease' => '1', 'net' => '0', 'touched' => '2']])
        ->and(array_column($props['review']['rows'], 'delta'))->toBe(['-1', '1'])
        ->and(array_column($props['review']['rows'], 'reason'))->toBe(['Synthetic decrease', 'Synthetic increase']);
    expect(movementPage($path, 'ApprovalReview')['review']['canApprove'])->toBeFalse();
    deny($fixture, 'POST', "$path/approve", ['basisDigest' => $proposal['basisDigest']], 403, 'FORBIDDEN');
    ok(request('POST', "$path/approve", ['basisDigest' => $proposal['basisDigest']], Fixture::WEST));
    expect(onlyRead('/approvals', Fixture::WEST)['rows'])->toBe([]);
})->group('m3-s1');

test('go-live page and readiness use the same covered scope and distinguish an empty opening from none', function (): void {
    $fixture = new Intake;
    $room = uid(Intake::ROOM);
    $page = "/admin/places/rooms/$room/go-live";
    $status = "/rooms/$room/go-live-status";
    $before = movementPage($page, 'RoomGoLive')['data'];
    expect($before)->toEqual(onlyRead($status))
        ->and($before['hasOpening'])->toBeFalse()->and($before['canGoLive'])->toBeTrue();
    $fixture->nativeOpening(room(Intake::ROOM));
    $after = movementPage($page, 'RoomGoLive')['data'];
    expect($after['hasOpening'])->toBeTrue()->and($after['room']['revision'])->toBe(1);
    expect(movementPage($page, 'RoomGoLive', Fixture::WEST)['data']['canGoLive'])->toBeFalse();
    $fixture->sql("INSERT INTO capability VALUES (?, 'read', ?, 'deny')", [uid(Fixture::ADMIN), uid(Intake::SHELF)]);
    deny($fixture, 'GET', $status, null, 404, 'NOT_FOUND');
    [$denied] = \sendRaw('GET', $page, actor: Fixture::ADMIN, headers: ['X-Inertia' => 'true']);
    expect($denied)->toBe(404);
})->group('m3-s1');
