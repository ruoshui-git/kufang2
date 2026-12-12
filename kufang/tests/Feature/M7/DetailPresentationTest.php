<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;

use Illuminate\Support\Str;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\countAt;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\observation;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('M7IR-R06 count room links stop at a denied intermediate shelf', function (): void {
    $fixture = seed();
    $room = Fixture::COMMISSIONING;
    $shelf = 1913;
    $leaf = 1914;
    $fixture->sql("INSERT INTO place (id,parent_id,room_id,code,label,kind,storable) VALUES (?,?,?,?,?,'shelf',false)",
        [uid($shelf), uid($room), uid($room), 'P'.$shelf, 'Synthetic intermediate shelf']);
    $fixture->place($leaf, $shelf, 'shelf', $room);
    $fixture->grant(Fixture::ADMIN, ['commission']);
    post('/openings/replace', ['roomId' => uid($room), 'expectedRevision' => 0,
        'targets' => [observation($leaf, '5')]], BASELINE);
    post('/rooms/'.uid($room).'/go-live', ['expectedRevision' => 1], BASELINE, status: 200);
    $posted = countAt(1915, [observation($leaf, '3')], [$leaf], Fixture::NOW);
    $query = ['profile' => 'operator', 'placeId' => uid($leaf)];
    $href = '/admin/places/rooms/'.uid($room).'/go-live';

    $before = get('/browse/counts', $query, Fixture::WEST)['rows'];
    expect(array_column($before, 'id'))->toBe([$posted['eventId']])
        ->and(array_column($before[0]['links'], 'href'))->toContain($href);

    $fixture->sql("INSERT INTO capability (account_id, name, place_id, mode) VALUES (?, 'read', ?, 'deny')",
        [uid(Fixture::WEST), uid($shelf)]);
    $fixture->grant(Fixture::WEST, ['read'], $leaf);
    $after = get('/browse/counts', $query, Fixture::WEST)['rows'];
    expect(array_column($after, 'id'))->toBe([$posted['eventId']])
        ->and(in_array($href, array_column($after[0]['links'], 'href'), true))->toBeFalse();
});

test('detail pages attach readable unit labels only to authorized browser records', function (): void {
    $fixture = seed();
    $fixture->sql("UPDATE unit SET label = '合成件' WHERE code = 'm2ea'");
    $fixture->sql("INSERT INTO unit (code,label,quantity_scale) VALUES ('unused','Synthetic unrelated unit',0)");
    $receipt = post('/receipts', receipt(A, qty: '8'), BASELINE)['eventId'];
    $checkout = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'loanAllocationIds' => [uid(1910)]],
    ]])['eventId'];
    $headers = clock() + ['X-Inertia' => 'true'];
    foreach (['/loans/'.$checkout => '/loans/'.$checkout, '/events/'.$receipt => '/events/'.$receipt.'/record'] as $browser => $api) {
        [$status, $body] = \sendRaw('GET', $browser, actor: Fixture::ADMIN, headers: $headers);
        $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
        expect($status)->toBe(200)
            ->and($props['unitLabels'])->toBe(['m2ea' => '合成件'])
            ->and(get($api))->not->toHaveKey('unitLabels');
        if (str_starts_with($browser, '/loans/')) {
            expect($props['canSettle'])->toBeTrue();
        }
        [$denied, $response] = \sendRaw('GET', $browser, actor: Fixture::EAST, headers: $headers);
        expect($denied)->toBe(404)->and($response)->not->toContain('合成件');
    }
    expect(get('/operator/loans/'.$checkout.'/history')['rows'])->toBe([]);
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name IN ('catalog_read', 'settle')", [uid(Fixture::WEST)]);
    [$status, $body] = \sendRaw('GET', '/loans/'.$checkout, actor: Fixture::WEST, headers: $headers);
    $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
    expect($status)->toBe(200)
        ->and($props['unitLabels'])->toBe([])
        ->and($props['canSettle'])->toBeFalse()
        ->and($props['data']['allocations'][0]['remaining'])->toBe('2');
});

test('M7IR-S10 native checkout detail and settlement retain the activity snapshot after rescoping', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'settle']]);
    $activity = (string) Str::uuid();
    $type = (string) Str::uuid();
    $label = 'Synthetic checkout activity';
    post('/activities/types', ['id' => $type, 'label' => 'Synthetic type', 'position' => 0, 'active' => true]);
    post('/activities', ['id' => $activity, 'label' => $label, 'typeId' => $type, 'startsOn' => null,
        'endsOn' => null, 'archived' => false, 'placeIds' => [uid(A), uid(B)]]);
    post('/receipts', receipt(A, qty: '3'), BASELINE);
    $allocation = uid(1913);
    $loan = '/loans/'.post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'loanAllocationIds' => [$allocation]],
    ]], BASELINE)['eventId'];
    $native = get($loan, actor: $actor);
    $headers = clock() + ['X-Inertia' => 'true'];
    $pages = [$loan => 'LoanDetail', $loan.'/settle' => 'LoanSettlement'];
    foreach ($pages as $path => $component) {
        [$status, $body] = \sendRaw('GET', $path, actor: $actor, headers: $headers);
        $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        expect($status)->toBe(200)->and($page['component'])->toBe($component)
            ->and($page['props']['loanContext']['activity'])->toBe(['id' => $activity, 'label' => $label])
            ->and($page['props']['data'])->toBe($native);
    }

    $fixture->sql('DELETE FROM activity_place WHERE activity_id = ? AND place_id = ?', [$activity, uid(A)]);
    $fixture->sql('UPDATE activity SET label = ? WHERE id = ?', ['Renamed synthetic activity', $activity]);
    foreach ($pages as $path => $component) {
        [$status, $body] = \sendRaw('GET', $path, actor: $actor, headers: $headers);
        $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        expect($status)->toBe(200)->and($page['component'])->toBe($component)
            ->and($page['props']['loanContext']['activity'])->toBe(['id' => $activity, 'label' => $label])
            ->and($page['props']['data'])->toBe($native);
    }
    expect(get($loan, actor: $actor))->toBe($native)
        ->and(get('/loans/eligible', ['allocationId' => $allocation], $actor)['rows'][0]['eligible'])->toBeTrue();
});

test('item detail table queries preserve the item cut-off and readable place and record scope', function (): void {
    seed();
    $west = post('/receipts', receipt(A, qty: '8'), BASELINE)['eventId'];
    $east = post('/receipts', receipt(B, qty: '5'), BASELINE)['eventId'];
    $checkout = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'loanAllocationIds' => [uid(1911)]],
    ]])['eventId'];
    $item = get('/operator/items/'.uid(ITEM), ['asOfDay' => '2026-10-15'], actor: Fixture::WEST);
    $scope = ['profile' => 'operator', 'itemId' => uid(ITEM), 'limit' => 12];
    $holdings = $scope + ['asOf' => $item['stock']['asOf'], 'sort' => 'place',
        'columns' => 'placeCodePath,available,loaned,damaged,placeLabel,baseUnit'];
    $rows = get('/browse/locations', $holdings, Fixture::WEST)['rows'];
    expect(array_column($rows, 'cells'))->toBe([['placeCodePath' => 'P210/P211', 'available' => '6', 'loaned' => '2',
        'damaged' => '0', 'placeLabel' => 'M2 place 211', 'baseUnit' => 'm2ea']]);
    expect(get('/browse/locations', $holdings + ['placeId' => uid(A)], Fixture::WEST)['rows'])->toBe($rows);
    error(request('GET', path('/browse/locations', $holdings + ['placeId' => uid(B)]), actor: Fixture::WEST), 404, 'NOT_FOUND');

    $movementRows = get('/browse/movements', $scope + ['columns' => 'recordId,effectiveAt,kind,touched'], Fixture::WEST)['rows'];
    expect(array_column($movementRows, 'id'))->toEqualCanonicalizing([$west, $checkout])
        ->and(array_column($movementRows, 'id'))->not->toContain($east)
        ->and(array_column(array_column($movementRows, 'links'), 0))->toEqualCanonicalizing([
            ['label' => '查看单据', 'href' => '/events/'.$west], ['label' => '查看单据', 'href' => '/events/'.$checkout],
        ]);
    $loans = get('/browse/loans', $scope + ['state' => 'all', 'columns' => 'recordId,effectiveAt,member,state,lent,outstanding'], Fixture::WEST);
    expect(array_column($loans['rows'], 'id'))->toBe([$checkout])
        ->and($loans['rows'][0]['cells'])->toMatchArray(['lent' => '2', 'outstanding' => '2'])
        ->and($loans['rows'][0]['links'][0]['href'])->toBe('/loans/'.$checkout);
});

test('place detail offers management and room status only with the applicable authority', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['manage_places']);
    $fixture->sql("INSERT INTO capability (account_id, name, place_id, mode) VALUES (?, 'read', ?, 'deny')",
        [uid(Fixture::WEST), uid(Fixture::SHELF)]);
    $url = '/places/'.uid(A);
    $headers = clock() + ['X-Inertia' => 'true'];
    [$allowed, $body] = \sendRaw('GET', $url, actor: Fixture::ADMIN, headers: $headers);
    $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
    expect($allowed)->toBe(200)
        ->and($props['roomStatusHref'])->toBe('/admin/places/rooms/'.uid(A).'/go-live')
        ->and($props['canManagePlace'])->toBeTrue();
    [$restricted, $body] = \sendRaw('GET', $url, actor: Fixture::WEST, headers: $headers);
    $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
    expect($restricted)->toBe(200)
        ->and($props['roomStatusHref'])->toBeNull()
        ->and($props['canManagePlace'])->toBeFalse();
    error(request('GET', '/rooms/'.uid(A).'/go-live-status', actor: Fixture::WEST), 404, 'NOT_FOUND');
});

test('M7IR-04 place detail detaches room links across a denied intermediate place', function (): void {
    $fixture = seed();
    $shelf = 1911;
    $leaf = 1912;
    $fixture->sql("INSERT INTO place (id,parent_id,room_id,code,label,kind,storable) VALUES (?,?,?,?,?,'shelf',false)",
        [uid($shelf), uid(A), uid(A), 'P'.$shelf, 'Synthetic intermediate shelf']);
    $fixture->place($leaf, $shelf, 'shelf', A);
    $fixture->sql("INSERT INTO capability (account_id, name, place_id, mode) VALUES (?, 'read', ?, 'deny')",
        [uid(Fixture::WEST), uid($shelf)]);
    $fixture->grant(Fixture::WEST, ['read'], $leaf);

    $url = '/places/'.uid($leaf);
    $headers = clock() + ['X-Inertia' => 'true'];
    [$status, $body] = \sendRaw('GET', $url, actor: Fixture::WEST, headers: $headers);
    $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
    expect($status)->toBe(200)
        ->and($props['data'])->toMatchArray(['id' => uid($leaf), 'parentId' => null, 'roomId' => null])
        ->and($props['roomStatusHref'])->toBeNull();

    $tree = get('/operator/places', ['q' => 'P'.$leaf], Fixture::WEST);
    expect($tree['rows'][0])->toMatchArray(['id' => uid($leaf), 'parentId' => null]);
    expect(array_key_exists('roomPhase', $tree['rows'][0]))->toBeFalse();
    expect(get($url, actor: Fixture::WEST)['roomId'])->toBe(uid(A));

    [$status, $body] = \sendRaw('GET', $url, actor: Fixture::ADMIN, headers: $headers);
    $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
    expect($status)->toBe(200)
        ->and($props['data']['roomId'])->toBe(uid(A))
        ->and($props['roomStatusHref'])->toBe('/admin/places/rooms/'.uid(A).'/go-live');
});
