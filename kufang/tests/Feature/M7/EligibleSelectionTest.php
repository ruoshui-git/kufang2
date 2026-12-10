<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LOT_ITEM;
use const Tests\Feature\M4Blackbox\WEIGHT;

use App\Domain\Shared\Wire;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M4Blackbox\weightedItem;

require_once __DIR__.'/../M4Blackbox/Support.php';

const PREFLIGHT = '/operator/eligible-selection';

/** @param array<string,mixed> $browse
 * @param  list<string|array<int,string|null>>|null  $ids
 * @return array<string,scalar>
 */
function selectionQuery(array $browse, string $action, ?array $ids = null): array
{
    $query = ['view' => $browse['view'], 'action' => $action, 'rowIds' => implode(',', array_map(
        static fn ($id) => is_array($id) ? Wire::base64url(Wire::canonical($id)) : $id,
        $ids ?? array_column($browse['rows'], 'id'),
    ))];
    foreach (array_diff_key($browse['query'], ['limit' => true, 'cursor' => true]) as $key => $value) {
        if ($value !== null) {
            $query[$key] = is_array($value) ? implode(',', $value) : (is_bool($value) ? ($value ? 'true' : 'false') : $value);
        }
    }

    return $query;
}

test('R09 reuses echoed live grain and exact stock source eligibility across mixed grants', function (): void {
    $fixture = seed();
    weightedItem($fixture);
    post('/receipts', ['lines' => [line(WEIGHT, '4.123456', entryUnit: 'm4kg') + ['to' => uid(A)]]], BASELINE);
    post('/receipts', ['lines' => [line(WEIGHT, '3', entryUnit: 'm4kg') + ['to' => uid(B)]]], BASELINE);
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'issue', 'transfer', 'lend'], B => ['read']]);
    $browse = get('/browse/stock', ['profile' => 'operator', 'limit' => '1'], $actor);
    $tuple = [null, uid(WEIGHT), null, null];
    expect($browse['rows'][0]['id'])->toBe($tuple)->and($browse['query']['asOf'])->toBeNull();
    $key = ['placeId' => uid(A), 'itemId' => uid(WEIGHT), 'condition' => 'fit', 'lotId' => null, 'unitId' => null];
    foreach (['issue', 'transfer', 'lend'] as $action) {
        $query = selectionQuery($browse, $action);
        $selection = get(PREFLIGHT, $query, $actor);
        expect($selection)->toEqual(['rows' => [[
            'rowId' => $query['rowIds'], 'status' => 'eligible', 'options' => [[
                'itemId' => uid(WEIGHT), 'holdingKey' => $key, 'loanAllocationId' => null, 'damageDeltaId' => null,
                'remaining' => '4.123456', 'baseUnit' => 'm4kg', 'mode' => 'direct',
            ]],
        ]]]);
    }

    $placeRows = get('/browse/stock', ['profile' => 'operator', 'locationDetail' => 'true'], $actor);
    $west = [uid(A), uid(WEIGHT), null, null];
    $east = [uid(B), uid(WEIGHT), null, null];
    $query = selectionQuery($placeRows, 'issue', [$west, $east]);
    error(request('GET', path(PREFLIGHT, $query), actor: $actor, headers: clock()), 403, 'FORBIDDEN');
    grants($actor, [A => ['read', 'issue']]);
    foreach ([[$west, $east], [$east, $west]] as $ids) {
        error(request('GET', path(PREFLIGHT, selectionQuery($placeRows, 'issue', $ids)), actor: $actor, headers: clock()), 404, 'NOT_FOUND');
    }
    error(request('GET', path(PREFLIGHT, selectionQuery($browse, 'issue') + ['placeId' => uid(B)]), actor: $actor, headers: clock()), 404, 'NOT_FOUND');

    $issue = ['purpose' => 'distribution', 'lines' => [
        line(WEIGHT, '4.123456', entryUnit: 'm4kg') + ['from' => uid(A), 'condition' => 'fit'],
    ]];
    post('/issues', $issue);
    expect(get(PREFLIGHT, selectionQuery($browse, 'issue'), $actor)['rows'][0])->toMatchArray([
        'status' => 'unavailable', 'options' => [],
    ]);
    error(request('POST', '/issues', $issue, $actor, clock()), 409, 'INSUFFICIENT_STOCK', '/lines/0');
});

test('R09 receipt stages authorized stockless catalog items and checks destination scope without choosing a place', function (): void {
    seed();
    $browse = get('/browse/stock', ['profile' => 'operator', 'stockless' => 'true', 'itemId' => uid(ITEM)], Fixture::WEST);
    $query = selectionQuery($browse, 'receipt');
    expect(get(PREFLIGHT, $query, Fixture::WEST))->toBe(['rows' => [[
        'rowId' => $query['rowIds'], 'status' => 'eligible', 'options' => [[
            'itemId' => uid(ITEM), 'holdingKey' => null, 'loanAllocationId' => null, 'damageDeltaId' => null,
            'remaining' => null, 'baseUnit' => 'm2ea', 'mode' => 'direct',
        ]],
    ]]]);
    error(request('GET', path(PREFLIGHT, array_replace($query, ['action' => 'issue'])), actor: Fixture::WEST, headers: clock()), 422, 'INVALID_FIELD', '/action');
    expect(get(PREFLIGHT, $query + ['placeId' => uid(Fixture::COMMISSIONING)], Fixture::WEST)['rows'][0])
        ->toMatchArray(['status' => 'unavailable', 'options' => []]);
    error(request('GET', path(PREFLIGHT, $query + ['placeId' => uid(B)]), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
    error(request('GET', path(PREFLIGHT, $query), actor: Fixture::EAST, headers: clock()), 403, 'FORBIDDEN');
});

test('R09 rejects historical actions after row visibility and native grant checks', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '7'), BASELINE);
    post('/receipts', receipt(B, qty: '3'), BASELINE);
    $browse = get('/browse/stock', ['profile' => 'operator', 'locationDetail' => 'true', 'placeId' => uid(A)]);
    $query = selectionQuery($browse, 'issue');
    foreach ([['asOf' => BASELINE], ['asOfDay' => '2026-10-14'], ['asOfDay' => '2026-10-16']] as $selector) {
        $historical = $query + $selector;
        error(request('GET', path(PREFLIGHT, $historical), headers: clock()), 422, 'INVALID_FIELD', '/action');
        error(request('GET', path(PREFLIGHT, $historical), actor: Fixture::WEST, headers: clock()), 403, 'FORBIDDEN');
        error(request('GET', path(PREFLIGHT, $historical), actor: Fixture::EAST, headers: clock()), 404, 'NOT_FOUND');
    }
    $future = $query + ['asOf' => Fixture::LATER];
    $future['rowIds'] = Wire::base64url(Wire::canonical([uid(A), uid(9780), null, null]));
    error(request('GET', path(PREFLIGHT, $future), headers: clock()), 404, 'NOT_FOUND');
});

test('R09 binds expiry options to the exact matching lot and excludes an unmatched selection', function (): void {
    seed();
    post('/lots', lot(781, '2026-10-14', '2026-10-14'), BASELINE);
    post('/lots', lot(782, '2026-10-16', '2026-10-16'), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '3', [allocation('3', 781)]), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '2', [allocation('2', 782)]), BASELINE);
    $browse = get('/browse/expiry', ['profile' => 'operator', 'expiry' => 'expired']);
    $selected = get(PREFLIGHT, selectionQuery($browse, 'issue'))['rows'][0];
    expect($selected['options'])->toHaveCount(1)
        ->and($selected['options'][0]['holdingKey']['lotId'])->toBe(uid(781))
        ->and($selected['options'][0]['remaining'])->toBe('3');
    $unmatched = selectionQuery($browse, 'issue', [[uid(A), uid(LOT_ITEM), uid(782), null]]);
    error(request('GET', path(PREFLIGHT, $unmatched), headers: clock()), 404, 'NOT_FOUND');
});

test('R09 resolves tracked units at their current authorized custody', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::WEST, ['lend'], A);
    foreach ([783, 784] as $id) {
        post('/units/tracked', ['id' => uid($id), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'Synthetic R09 '.$id], BASELINE);
    }
    post('/receipts', receipt(A, Fixture::SERIAL, '2', [allocation('1', unit: 783), allocation('1', unit: 784)]), BASELINE);
    $flat = ['profile' => 'operator', 'itemId' => uid(Fixture::SERIAL)];
    $aggregate = selectionQuery(get('/browse/stock', $flat, Fixture::WEST), 'lend');
    $exact = selectionQuery(get('/browse/stock', $flat + ['unitId' => uid(783)], Fixture::WEST), 'lend');
    expect(get(PREFLIGHT, $exact, Fixture::WEST)['rows'][0]['options'][0]['holdingKey']['unitId'])->toBe(uid(783));

    post('/transfers', ['lines' => [line(Fixture::SERIAL, '1', [allocation('1', unit: 783)]) + [
        'from' => uid(A), 'to' => uid(B), 'condition' => 'fit',
    ]]]);
    error(request('GET', path(PREFLIGHT, $exact), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
    $options = get(PREFLIGHT, $aggregate, Fixture::WEST)['rows'][0]['options'];
    expect(array_column(array_column($options, 'holdingKey'), 'unitId'))->toBe([uid(784)]);
});

test('R09 stages each visible damage arrival with its remaining quantity and disposal approval mode', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['damage', 'repair']);
    $fixture->grant(Fixture::WEST, ['repair', 'transfer'], A);
    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'dispose',?,'approval')", [uid(Fixture::WEST), uid(A)]);
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    $at = ['from' => uid(A), 'to' => uid(A)];
    $damage = post('/damage', ['lines' => [line(ITEM, '3') + $at, line(ITEM, '2') + $at]], BASELINE);
    $ids = array_map('strval', array_column($fixture->sql(
        'SELECT id FROM stock_delta WHERE event_id = ? AND qty > 0 ORDER BY id', [$damage['eventId']],
    ), 'id'));
    post('/repairs', ['lines' => [
        line(ITEM, '1', [allocation('1') + ['damageFrom' => [['deltaId' => $ids[0], 'qty' => '1']]]]) + $at,
    ]]);

    $browse = get('/browse/damage', ['profile' => 'operator'], Fixture::WEST);
    foreach (['repair' => 'direct', 'dispose' => 'approval'] as $action => $mode) {
        $result = get(PREFLIGHT, selectionQuery($browse, $action), Fixture::WEST)['rows'][0];
        $byId = array_column($result['options'], null, 'damageDeltaId');
        expect($result['status'])->toBe('eligible')->and($byId)->toHaveCount(2);
        foreach ($ids as $id) {
            expect($byId[$id])->toMatchArray(['remaining' => '2', 'mode' => $mode, 'loanAllocationId' => null])
                ->and($byId[$id]['holdingKey'])->toMatchArray(['condition' => 'damaged', 'placeId' => uid(A)]);
        }
    }
    $stock = get('/browse/stock', ['profile' => 'operator'], Fixture::WEST);
    expect(array_column(get(PREFLIGHT, selectionQuery($stock, 'transfer'), Fixture::WEST)['rows'][0]['options'], 'remaining'))
        ->toBe(['4', '4']);
    $url = path('/movements/new/damage', ['action' => 'dispose', 'arrival' => implode(',', $ids)]);
    [$status, $body] = \sendRaw('GET', $url, actor: Fixture::WEST, headers: clock() + ['X-Inertia' => 'true']);
    expect($status)->toBe(200)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props']['initial']['input']['purpose'])->toBe('dispose');
});

test('R09 settlement follows matched checkout grain and never discloses a hidden checkout or unrelated allocations', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '8'), BASELINE);
    $member = uid(Fixture::MEMBER);
    $ids = [uid(1900), uid(1901)];
    $checkout = post('/loans', ['memberId' => $member, 'lines' => [
        line(ITEM, '3') + ['from' => uid(A), 'loanAllocationIds' => [$ids[0]]],
        line(ITEM, '2') + ['from' => uid(B), 'loanAllocationIds' => [$ids[1]]],
    ]], BASELINE)['eventId'];
    $settle = ['loanAllocationId' => $ids[0], 'memberId' => $member, 'lotId' => null, 'unitId' => null,
        'qty' => '1', 'outcome' => 'returned', 'to' => uid(A)];
    post('/settlements', ['lines' => [$settle]]);
    $browse = get('/browse/loans', ['profile' => 'operator', 'placeId' => uid(A), 'state' => 'all']);
    $query = selectionQuery($browse, 'settle');
    expect(get(PREFLIGHT, $query)['rows'])->toBe([[
        'rowId' => $checkout, 'status' => 'eligible', 'options' => [[
            'itemId' => uid(ITEM), 'holdingKey' => null, 'loanAllocationId' => $ids[0], 'damageDeltaId' => null,
            'remaining' => '2', 'baseUnit' => 'm2ea', 'mode' => 'direct',
        ]],
    ]]);

    $lines = get('/browse/loans', ['profile' => 'operator', 'layout' => 'lines']);
    $selected = get(PREFLIGHT, selectionQuery($lines, 'settle', [$checkout.':2:1']))['rows'][0];
    expect(array_column($selected['options'], 'loanAllocationId'))->toBe([$ids[1]]);
    error(request('GET', path(PREFLIGHT, selectionQuery($lines, 'settle', [$checkout])), headers: clock()), 404, 'NOT_FOUND');

    grants(Fixture::GRANTEE, [A => ['read', 'settle']]);
    error(request('GET', path(PREFLIGHT, $query), actor: Fixture::GRANTEE, headers: clock()), 404, 'NOT_FOUND');
    expect(get('/loans/eligible', ['allocationId' => $ids[0]], Fixture::GRANTEE)['rows'][0])
        ->toMatchArray(['checkoutId' => null, 'eligible' => true, 'id' => $ids[0]]);
    post('/settlements', ['lines' => [array_replace($settle, ['qty' => '2'])]]);
    expect(get(PREFLIGHT, $query)['rows'][0])->toMatchArray(['status' => 'unavailable', 'options' => []]);
});

test('R09 applies authentication and strict syntax before lookups and enforces both request limits', function (): void {
    seed();
    post('/receipts', receipt(A), BASELINE);
    $browse = get('/browse/stock', ['profile' => 'operator']);
    $query = selectionQuery($browse, 'issue');
    $url = path(PREFLIGHT, $query);
    error(request('GET', $url.'&action=transfer', actor: 250, headers: clock()), 401, 'UNAUTHENTICATED');
    error(request('GET', $url.'&action=transfer', headers: clock()), 422, 'INVALID_FIELD', '/action');
    error(request('GET', $url.'&placeId='.uid(B).'&place%49d='.uid(B), actor: Fixture::WEST, headers: clock()), 422, 'INVALID_FIELD', '/placeId');
    error(request('GET', $url.'&placeIds[]=x', headers: clock()), 422, 'INVALID_FIELD', '/placeIds[]');
    error(request('GET', $url.'&cursor=bogus', headers: clock()), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', $url.'&limit=2', headers: clock()), 422, 'INVALID_FIELD', '/limit');
    error(request('GET', $url.'&q='.str_repeat('x', 6144), headers: clock()), 413, 'LIMIT');
    $id = $query['rowIds'];
    foreach ([$id.','.$id, $id.',', $id.',bad', $id.','.$id.'='] as $invalid) {
        error(request('GET', path(PREFLIGHT, array_replace($query, ['rowIds' => $invalid])), headers: clock()), 422, 'INVALID_FIELD', '/rowIds/1');
    }
    $tooMany = array_map(static fn ($id) => [null, uid($id), null, null], range(1, 51));
    error(request('GET', path(PREFLIGHT, selectionQuery($browse, 'issue', $tooMany)), headers: clock()), 413, 'LIMIT');
});

test('R09 enforces the distinct option cap on a single matched row without a partial result', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['damage', 'repair']);
    post('/receipts', receipt(A, qty: '201'), BASELINE);
    $line = line(ITEM, '1') + ['from' => uid(A), 'to' => uid(A)];
    post('/damage', ['lines' => array_fill(0, 200, $line)], BASELINE);
    $browse = get('/browse/damage', ['profile' => 'operator']);
    $query = selectionQuery($browse, 'repair');
    expect(get(PREFLIGHT, $query)['rows'][0]['options'])->toHaveCount(200);
    post('/damage', ['lines' => [$line]], BASELINE);
    error(request('GET', path(PREFLIGHT, $query), headers: clock()), 413, 'LIMIT');
});
