<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LOT_ITEM;
use const Tests\Feature\M4Blackbox\NOW;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

const PICKER = '/operator/picker';

test('R13 stockless receipt uses native entry units and fences picker cursors', function (): void {
    seed();
    $read = ['mode' => 'receipt', 'itemId' => uid(ITEM)];
    $page = get(PICKER, $read, Fixture::WEST);
    expect($page['rows'])->toHaveCount(1)
        ->and($page['rows'][0])->toMatchArray([
            'key' => uid(ITEM), 'place' => null, 'remaining' => null,
            'entryUnits' => ['m2ea'], 'eligibility' => 'direct',
        ]);
    expect(get(PICKER, $read + ['placeId' => uid(Fixture::COMMISSIONING)], Fixture::WEST)['rows'])->toBe([]);
    error(request('GET', path(PICKER, $read + ['placeId' => uid(B)]), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');

    $actor = Fixture::GRANTEE;
    grants($actor, [0 => ['catalog_read'], A => ['read', 'receipt']]);
    $query = ['mode' => 'receipt', 'limit' => '1'];
    $first = get(PICKER, $query, $actor);
    expect($first['nextCursor'])->toBeString();
    $second = get(PICKER, $query + ['cursor' => $first['nextCursor']], $actor);
    expect($second['rows'][0]['key'])->not->toBe($first['rows'][0]['key']);
    grants($actor, [0 => ['catalog_read'], A => ['read']]);
    error(request('GET', path(PICKER, $query + ['cursor' => $first['nextCursor']]), actor: $actor, headers: clock()), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', path(PICKER, $read + ['placeId' => uid(A)]), actor: $actor, headers: clock()), 403, 'FORBIDDEN');
});

test('R13 exact outward sources distinguish hidden, denied and depleted holdings', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['damage']);
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '1'), BASELINE);
    post('/damage', ['lines' => [line(ITEM, '3') + ['from' => uid(A), 'to' => uid(A)]]], BASELINE);
    $actor = Fixture::GRANTEE;
    $origin = ['placeId' => uid(A), 'itemId' => uid(ITEM)];
    grants($actor, [A => ['read', 'transfer', 'lend'], B => ['read']]);
    foreach (['issue', 'damage'] as $mode) {
        error(request('GET', path(PICKER, $origin + ['mode' => $mode]), actor: $actor, headers: clock()), 403, 'FORBIDDEN');
    }
    $rows = get(PICKER, $origin + ['mode' => 'transfer'], $actor)['rows'];
    expect(array_column($rows, 'remaining'))->toBe(['3', '5']);
    expect($rows[1]['key'])->toMatchArray($origin + ['lotId' => null, 'unitId' => null, 'condition' => 'fit']);
    expect(get(PICKER, $origin + ['mode' => 'lend'], $actor)['rows'][0]['remaining'])->toBe('5');
    grants($actor, [A => ['read', 'lend']]);
    error(request('GET', path(PICKER, array_replace($origin, ['mode' => 'lend', 'placeId' => uid(B), 'cursor' => 'fake'])), actor: $actor, headers: clock()), 404, 'NOT_FOUND');
    post('/issues', ['purpose' => 'distribution', 'lines' => [line(ITEM, '5') + ['from' => uid(A), 'condition' => 'fit']]]);
    expect(get(PICKER, $origin + ['mode' => 'lend'], $actor)['rows'])->toBe([]);
});

test('R13 reads native approval damage and allocation-only settlement without revealing checkout', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['damage']);
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '8'), BASELINE);
    $event = post('/damage', ['lines' => [line(ITEM, '2') + ['from' => uid(A), 'to' => uid(A)]]], BASELINE)['eventId'];
    $id = (string) $fixture->sql('SELECT id FROM stock_delta WHERE event_id = ? AND qty > 0', [$event])[0]['id'];
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'settle']]);
    $damage = ['mode' => 'dispose', 'damageDeltaId' => $id];
    error(request('GET', path(PICKER, $damage), actor: $actor, headers: clock()), 403, 'FORBIDDEN');
    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'dispose',?,'approval')", [uid($actor), uid(A)]);
    expect(get(PICKER, $damage, $actor)['rows'][0])->toMatchArray(['key' => $id, 'remaining' => '2', 'eligibility' => 'approval']);

    $allocation = uid(1900);
    $member = uid(Fixture::MEMBER);
    post('/loans', ['memberId' => $member, 'lines' => [
        line(ITEM, '3') + ['from' => uid(A), 'loanAllocationIds' => [$allocation]],
        line(ITEM, '2') + ['from' => uid(B), 'loanAllocationIds' => [uid(1901)]],
    ]], BASELINE);
    $loan = ['mode' => 'settle', 'allocationId' => $allocation];
    expect(get(PICKER, $loan, $actor)['rows'][0])->toMatchArray(['key' => $allocation, 'checkoutId' => null, 'remaining' => '3']);
    error(request('GET', path(PICKER, ['mode' => 'settle', 'allocationId' => uid(1901)]), actor: $actor, headers: clock()), 404, 'NOT_FOUND');
    post('/settlements', ['lines' => [[
        'loanAllocationId' => $allocation, 'memberId' => $member, 'lotId' => null, 'unitId' => null,
        'qty' => '3', 'outcome' => 'returned', 'to' => uid(A),
    ]]]);
    expect(get(PICKER, $loan, $actor)['rows'])->toBe([]);
});

test('R13 pins count baseline and full scope while display selectors only narrow rows', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '3'), BASELINE);
    $scope = ['mode' => 'count', 'placeIds' => uid(A).','.uid(B), 'limit' => '1'];
    $first = get(PICKER, $scope);
    expect($first['nextCursor'])->toBeString()->and($first['observedAt'])->toBe(NOW);
    post('/receipts', receipt(B, qty: '6'), '2026-10-15T17:00:00.000000Z');
    $second = get(PICKER, $scope + ['cursor' => $first['nextCursor']], time: '2026-10-15T18:00:00.000000Z');
    expect($second['observedAt'])->toBe($first['observedAt'])
        ->and($second['rows'][0]['key']['placeId'])->toBe(uid(B))
        ->and($second['rows'][0]['remaining'])->toBe('3');
    expect(get(PICKER, $scope + ['placeId' => uid(A), 'itemId' => uid(LOT_ITEM)])['rows'])->toBe([]);
    error(request('GET', path(PICKER, $scope + ['placeId' => uid(Fixture::COMMISSIONING)]), headers: clock()), 422, 'INVALID_FIELD', '/placeId');
    error(request('GET', path(PICKER, array_replace($scope, ['placeIds' => uid(A).','.uid(A)])), headers: clock()), 422, 'INVALID_FIELD', '/placeIds/1');
    error(request('GET', path(PICKER, $scope + ['observedAt' => 'not-a-time']), headers: clock()), 422, 'INVALID_FIELD', '/observedAt');
    error(request('GET', path(PICKER, $scope + ['cursor' => 'fake']), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
    error(request('GET', PICKER.'?mode=count&limit=1&limit=2&placeIds='.uid(A), headers: clock()), 422, 'INVALID_FIELD', '/limit');
});
