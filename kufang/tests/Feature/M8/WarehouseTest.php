<?php

namespace Tests\Feature\M8\Warehouse;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\NOW;
use const Tests\Feature\M4Blackbox\WEIGHT;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\pageProps;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\quantities;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M4Blackbox\weightedItem;

require_once __DIR__.'/../M4Blackbox/Support.php';

const HUB = '/operator/warehouse';

const SHELF = Fixture::SHELF;

const TEMPLE = Fixture::WEST_TEMPLE;

const COMMISSIONING = Fixture::COMMISSIONING;

const GRANTEE = Fixture::GRANTEE;

/** @return array<string,mixed> */
function warehouseRow(int $id, int $actor = Fixture::ADMIN): array
{
    $result = get(HUB, ['q' => 'P'.$id], $actor);

    return array_column($result['rows'], null, 'id')[uid($id)];
}

/** @return array{string,array<string,mixed>} */
function countRoute(int $place): array
{
    return ['/counts/new?placeId='.uid($place), ['placeIds' => [uid($place)], 'observedAt' => null, 'observations' => []]];
}

test('M8-04 folds exact own stock and distinct physical subtree stock using the locations lens', function (): void {
    $fixture = seed();
    weightedItem($fixture);
    $fixture->place(281, A, 'shelf', A);
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/receipts', receipt(SHELF, qty: '3'), BASELINE);
    post('/receipts', receipt(281, qty: '2'), BASELINE);
    post('/receipts', ['lines' => [line(WEIGHT, '2.5', entryUnit: 'm4kg') + ['to' => uid(SHELF)]]], BASELINE);
    $fixture->grant(Fixture::ADMIN, ['damage', 'manage_places', 'commission']);
    post('/damage', ['lines' => [line(ITEM, '3') + ['from' => uid(SHELF), 'to' => uid(SHELF)]]]);
    post('/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
        line(ITEM, '2') + ['from' => uid(281), 'loanAllocationIds' => [uid(282)]],
    ]]);

    $report = get(HUB, ['q' => ' P211 ']);
    expect($report['asOf'])->toBe(NOW)->and($report['canCreateRoot'])->toBeTrue();
    $rows = array_column($report['rows'], null, 'id');
    $room = $rows[uid(A)];
    $shelf = $rows[uid(SHELF)];
    $custody = $rows[uid(281)];
    expect($room['roomPhase'])->toBe('live')
        ->and($room['own']['itemCount'])->toBe('1')
        ->and(quantities($room['own']))->toBe(['m2ea' => ['available' => '5', 'loaned' => '0', 'damaged' => '0', 'total' => '5']])
        ->and($room['subtree']['itemCount'])->toBe('2')
        ->and(quantities($room['subtree']))->toBe([
            'm2ea' => ['available' => '5', 'loaned' => '2', 'damaged' => '3', 'total' => '10'],
            'm4kg' => ['available' => '2.5', 'loaned' => '0', 'damaged' => '0', 'total' => '2.5'],
        ])
        ->and(quantities($shelf['own'])['m2ea'])->toBe(['available' => '0', 'loaned' => '0', 'damaged' => '3', 'total' => '3'])
        ->and(quantities($custody['own'])['m2ea'])->toBe(['available' => '0', 'loaned' => '2', 'damaged' => '0', 'total' => '2']);
    $empty = warehouseRow(COMMISSIONING);
    expect($empty['own'])->toBe(['itemCount' => '0', 'byUnit' => []])
        ->and($empty['subtree'])->toBe($empty['own']);
    foreach ($rows as $row) {
        $totals = get($row['actions']['stockHref'])['totals'];
        expect($row['subtree'])->toBe(['itemCount' => $totals['itemCount'], 'byUnit' => $totals['byUnit']]);
    }
});

test('M8-04 projects disconnected readable roots without hidden ancestry or phase and binds warehouse cursors', function (): void {
    $fixture = seed();
    post('/receipts', receipt(A, qty: '9'));
    post('/receipts', receipt(SHELF, qty: '4'));
    $fixture->sql('UPDATE place SET retired = true, revision = revision + 1 WHERE id = ?', [uid(A)]);
    grants(GRANTEE, [TEMPLE => ['read', 'manage_places'], SHELF => ['read', 'count']]);
    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')", [uid(GRANTEE), uid(A)]);

    $page = get(HUB, ['limit' => 1], GRANTEE);
    $root = $page['rows'][0];
    expect($root['id'])->toBe(uid(TEMPLE))
        ->and($root['childCount'])->toBe(2)
        ->and($root['own'])->toBe(['itemCount' => '0', 'byUnit' => []])
        ->and(quantities($root['subtree'])['m2ea']['total'])->toBe('4')
        ->and($page['canCreateRoot'])->toBeFalse()
        ->and($page['nextCursor'])->toBeString();
    $cursor = $page['nextCursor'];
    $next = get(HUB, ['cursor' => $cursor], GRANTEE);
    expect($next['nextCursor'])->toBeNull()->and(array_column($next['rows'], 'id'))->toBe([uid(SHELF)]);
    $leaf = $next['rows'][0];
    expect($leaf)->toMatchArray([
        'parentId' => null, 'pathSegments' => [['code' => 'P212', 'label' => 'M2 place 212']], 'active' => true,
        'actions' => ['stockHref' => '/browse/locations?profile=operator&placeId='.uid(SHELF),
            'countHref' => null, 'goLiveHref' => null, 'canCreateChild' => false, 'canEdit' => false, 'canRetire' => false],
    ])->and($leaf)->not->toHaveKey('roomPhase')
        ->and($leaf['own'])->toBe($leaf['subtree'])
        ->and(quantities(get($root['actions']['stockHref'], actor: GRANTEE)['totals']))->toBe(quantities($root['subtree']));
    $structure = pageProps('/warehouse?view=structure', GRANTEE);
    expect(json_encode($structure['placeOptions']))->not->toContain(uid(A), 'P211', 'M2 place 211')
        ->and(array_column($structure['placeOptions'], 'active', 'id')[uid(SHELF)])->toBeTrue();
    expect(get(HUB, ['parentId' => uid(TEMPLE), 'q' => 'P212'], GRANTEE)['rows'])->toBe([])
        ->and(get(HUB, ['q' => 'Ｐ２１２'], GRANTEE)['rows'])->toBe([$leaf])
        ->and(get(HUB, actor: Fixture::OTHER_ADMIN)['rows'])->not->toBeEmpty();
    error(request('GET', path(HUB, ['parentId' => uid(A), 'cursor' => 'bad']), actor: GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', path(HUB, ['q' => 'P212', 'cursor' => $cursor]), actor: GRANTEE), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', path('/operator/places', ['cursor' => $cursor]), actor: GRANTEE), 422, 'INVALID_FIELD', '/cursor');

    grants(GRANTEE, []);
    error(request('GET', path(HUB, ['cursor' => $cursor]), actor: GRANTEE), 422, 'INVALID_FIELD', '/cursor');
    expect(get(HUB, actor: GRANTEE)['rows'])->toBe([]);
});

test('M8-04 guards count starts and moves commissioning discovery into the warehouse', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['commission']);
    $fixture->place(283, COMMISSIONING, 'shelf', COMMISSIONING, live: false);
    [$href, $input] = countRoute(A);
    expect(warehouseRow(A)['actions']['countHref'])->toBe($href)
        ->and(pageProps($href)['initial']['input'])->toBe($input)
        ->and(pageProps(countRoute(SHELF)[0])['initial']['input'])->toBe(countRoute(SHELF)[1])
        ->and(pageProps('/counts/new')['initial']['input']['placeIds'])->toBe([])
        ->and(pageProps('/operations')['data'])->not->toHaveKey('rooms');
    [$status, $body] = sendRaw('GET', countRoute(COMMISSIONING)[0], actor: Fixture::WEST, headers: clock());
    expect($status)->toBe(403)->and(json_decode($body, true)['error']['code'])->toBe('FORBIDDEN');
    [$status, $body] = sendRaw('GET', countRoute(COMMISSIONING)[0], actor: Fixture::ADMIN, headers: clock());
    expect($status)->toBe(409)->and(json_decode($body, true)['error']['code'])->toBe('ROOM_PHASE');
    [$status, $body] = sendRaw('GET', countRoute(Fixture::RETIRED)[0], actor: Fixture::ADMIN, headers: clock());
    expect($status)->toBe(409)->and(json_decode($body, true)['error']['code'])->toBe('PLACE_INELIGIBLE');
    [$status, $body] = sendRaw('GET', countRoute(A)[0], actor: Fixture::EAST, headers: clock());
    expect($status)->toBe(404)->and(json_decode($body, true)['error']['code'])->toBe('NOT_FOUND');
    [$status, $body] = sendRaw('GET', '/counts/new?placeId=invalid', actor: Fixture::ADMIN, headers: clock());
    expect($status)->toBe(422)->and(json_decode($body, true)['error']['field'])->toBe('/placeId');

    $room = warehouseRow(COMMISSIONING);
    $review = '/admin/places/rooms/'.uid(COMMISSIONING).'/go-live';
    expect($room['roomPhase'])->toBe('commissioning')
        ->and($room['actions']['goLiveHref'])->toBe($review)
        ->and($room['actions']['countHref'])->toBeNull()
        ->and(pageProps($review)['data']['hasOpening'])->toBeFalse();
    $opened = post('/openings/replace', ['roomId' => uid(COMMISSIONING), 'expectedRevision' => 0, 'targets' => []]);
    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')", [uid(Fixture::ADMIN), uid(283)]);
    expect(warehouseRow(COMMISSIONING)['actions']['goLiveHref'])->toBeNull()
        ->and(sendRaw('GET', $review, actor: Fixture::ADMIN, headers: clock())[0])->toBe(404);
    error(request('POST', '/rooms/'.uid(COMMISSIONING).'/go-live', ['expectedRevision' => $opened['revision']], headers: clock()), 404, 'NOT_FOUND');
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read' AND place_id = ?", [uid(Fixture::ADMIN), uid(283)]);
    post('/rooms/'.uid(COMMISSIONING).'/go-live', ['expectedRevision' => $opened['revision']], status: 200);
    expect(warehouseRow(COMMISSIONING)['actions'])->toMatchArray([
        'goLiveHref' => null, 'countHref' => countRoute(COMMISSIONING)[0],
    ]);
    grants(GRANTEE, [A => ['read', 'count']]);
    expect(pageProps($href, GRANTEE)['initial']['input'])->toBe($input);
    grants(GRANTEE, [A => ['read']]);
    error(request('POST', '/counts', ['id' => uid(284)] + $input, GRANTEE, clock()), 403, 'FORBIDDEN');
});

test('M8-04 exposes scoped structure options and retains native place write guards', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['manage_places']);
    $new = 285;
    $data = ['id' => uid($new), 'parentId' => uid(A), 'code' => 'WAREHOUSE-SHELF', 'label' => 'Synthetic new shelf',
        'kind' => 'shelf', 'storable' => true];
    expect(sendRaw('GET', '/warehouse?view=structure', actor: Fixture::WEST, headers: clock())[0])->toBe(403);
    expect(sendRaw('GET', '/admin/places', actor: Fixture::ADMIN, headers: clock())[0])->toBe(302);
    [$status, , $headers] = sendRaw('GET', '/admin/places?q=P211&includeRetired=true&parentId='.uid(TEMPLE).'&view=bogus', actor: Fixture::ADMIN, headers: clock());
    expect($status)->toBe(302)->and($headers)->toContain('Location: /warehouse?view=structure&q=P211&parentId='.uid(TEMPLE).'&includeRetired=true');

    grants(GRANTEE, [A => ['read', 'manage_places', 'retire_place'], Fixture::OTHER_ROOM => ['read', 'manage_places']]);
    expect(warehouseRow(A, GRANTEE)['actions'])->toMatchArray(['canCreateChild' => true, 'canEdit' => true, 'canRetire' => true]);
    $created = post('/places', $data, actor: GRANTEE);
    expect($created)->toMatchArray(['id' => uid($new), 'parentId' => uid(A), 'storable' => true]);
    $scope = pageProps('/warehouse?view=structure&q=WAREHOUSE-SHELF', GRANTEE);
    expect($scope['createTemple'])->toBeFalse()->and($scope['data']['rows'][0]['moveTargets'])->toBe([uid(SHELF)]);
    $values = ['code' => $data['code'], 'label' => 'Synthetic renamed shelf', 'storable' => true];
    $renamed = ok(request('PUT', '/places/'.uid($new), $values + ['expectedRevision' => $created['revision']], GRANTEE, clock()), 200);
    expect($renamed['label'])->toBe($values['label']);
    error(request('PUT', '/places/'.uid($new), $values + ['expectedRevision' => 0], GRANTEE, clock()), 409, 'STALE_VERSION');
    error(request('PUT', '/places/'.uid($new), $values + ['expectedRevision' => $renamed['revision'],
        'parentId' => uid(Fixture::OTHER_ROOM)], GRANTEE, clock()), 403, 'FORBIDDEN');
    error(request('PUT', '/places/'.uid($new), $values + ['expectedRevision' => 0, 'parentId' => uid(Fixture::RETIRED)], GRANTEE, clock()), 404, 'NOT_FOUND');
    error(request('PUT', '/places/'.uid($new), $values + ['expectedRevision' => $renamed['revision'], 'parentId' => uid(Fixture::RETIRED)], Fixture::ADMIN, clock()), 409, 'PLACE_INELIGIBLE');
    error(request('PUT', '/places/'.uid($new), $values + ['expectedRevision' => $renamed['revision'], 'parentId' => uid($new)], GRANTEE, clock()), 422, 'INVALID_FIELD', '/parentId');
    $moved = ok(request('PUT', '/places/'.uid($new), $values + ['expectedRevision' => $renamed['revision'], 'parentId' => uid(SHELF)], GRANTEE, clock()), 200);
    expect($moved['parentId'])->toBe(uid(SHELF));
    post('/receipts', receipt($new, qty: '1'));
    post('/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
        line(ITEM, '1') + ['from' => uid($new), 'loanAllocationIds' => [uid(286)]],
    ]]);
    $shelfRevision = get('/places/'.uid(SHELF))['revision'];
    error(request('POST', '/places/'.uid(SHELF).'/retire', ['expectedRevision' => $shelfRevision], GRANTEE, clock()), 409, 'REFERENCE_IN_USE');
    $empty = post('/places', array_replace($data, ['id' => uid(287), 'code' => 'EMPTY-SHELF']), actor: GRANTEE);
    expect(post('/places/'.uid(287).'/retire', ['expectedRevision' => $empty['revision']], actor: GRANTEE, status: 200)['retired'])->toBeTrue();
    expect(warehouseRow(Fixture::RETIRED)['active'])->toBeFalse();
});
