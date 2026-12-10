<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LOT_ITEM;
use const Tests\Feature\M4Blackbox\WEIGHT;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\quantities;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M4Blackbox\weightedItem;

require_once __DIR__.'/../M4Blackbox/Support.php';

const STOCK = '/browse/stock';
const OP = ['profile' => 'operator'];

/** @param array<string,mixed> $echo
 * @return array<string,string|int>
 */
function echoQuery(array $echo): array
{
    $result = [];
    foreach (array_filter($echo, static fn ($value) => $value !== null) as $key => $value) {
        $result[$key] = match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => implode(',', $value),
            default => $value,
        };
    }

    return $result;
}

test('M7 marked stock opens the authorized operator page with its default location fields', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    $headers = ['X-Inertia' => 'true'];
    $url = STOCK.'?placeId='.uid(A);

    [$status, $body] = \sendRaw('GET', $url.'&profile=operator&locationDetail=true', actor: Fixture::WEST, headers: $headers);
    $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect($status)->toBe(200)
        ->and($page['component'])->toBe('OperatorBrowse')
        ->and($page['props']['data']['rows'][0]['cells'])->toMatchArray([
            'placeCodePath' => 'P210/P211', 'placeLabel' => 'M2 place 211', 'available' => '5',
        ])
        ->and($page['props']['data']['operator'])->toHaveKey('matchedItemCount');

    [$status, $body] = \sendRaw('GET', $url, actor: Fixture::WEST, headers: $headers);
    $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect($status)->toBe(200)
        ->and($page['component'])->toBe('ReportBrowse')
        ->and($page['props']['data'])->not->toHaveKey('operator');

    [$status, $body] = \sendRaw('GET', STOCK.'?profile=operator&placeId='.uid(B), actor: Fixture::WEST, headers: $headers);
    $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect($status)->toBe(404)
        ->and($page['component'])->toBe('M4ReadError')
        ->and($page['props']['data'])->toBeNull();
});

test('D-084 aggregate stock counts only positive holdings in readable places as of the cutoff', function (): void {
    seed();
    post('/lots', lot(741, '2026-10-15', '2026-10-15'), BASELINE);
    post('/lots', lot(742, '2026-10-16', '2026-10-16'), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '4', [allocation('4', 741)]), BASELINE);
    post('/receipts', receipt(B, LOT_ITEM, '3', [allocation('3', 742)]), BASELINE);
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/transfers', ['lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]]);
    $query = OP + ['columns' => 'locationCount,lotCount,placeCodePath'];

    $lotQuery = $query + ['itemId' => uid(LOT_ITEM)];
    $scoped = get(STOCK, $lotQuery, Fixture::WEST);
    expect($scoped['rows'][0]['cells'])->toBe(['locationCount' => '1', 'lotCount' => '1', 'placeCodePath' => 'P210/P211'])
        ->and(json_encode($scoped, JSON_THROW_ON_ERROR))->not->toContain('P220/P221', uid(B), uid(742));
    expect(get(STOCK, $lotQuery)['rows'][0]['cells'])
        ->toBe(['locationCount' => '2', 'lotCount' => '2', 'placeCodePath' => null]);

    $itemQuery = $query + ['itemId' => uid(ITEM)];
    expect(get(STOCK, $itemQuery + ['asOf' => BASELINE])['rows'][0]['cells'])
        ->toBe(['locationCount' => '1', 'lotCount' => null, 'placeCodePath' => 'P210/P211'])
        ->and(get(STOCK, $itemQuery)['rows'][0]['cells'])
        ->toBe(['locationCount' => '2', 'lotCount' => null, 'placeCodePath' => null]);
    expect(array_column(get(STOCK, $itemQuery)['columns'], 'type'))->toBe(['count', 'count', 'text']);
    error(request('GET', path(STOCK, ['columns' => 'locationCount'])), 422, 'INVALID_FIELD', '/columns');
    error(request('GET', path(STOCK, OP + ['locationDetail' => 'true', 'columns' => 'lotCount'])), 422, 'INVALID_FIELD', '/columns/0');
});

test('M7 stock shares cutoff arithmetic and full prefix totals across live pages', function (): void {
    $fixture = seed();
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/receipts', receipt(B, qty: '3'), BASELINE);
    post('/lots', lot(741, '2026-10-15', '2026-10-15'), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '2', [allocation('2', 741)]), BASELINE);
    post('/transfers', ['lines' => [line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]]);

    $scope = OP + ['placeIds' => uid(A).','.uid(Fixture::WEST_TEMPLE).','.uid(B), 'columns' => 'placeCodePath,placeLabel,available,total'];
    $filters = $scope + ['locationDetail' => 'true', 'groupBy' => 'place,baseUnit', 'limit' => 1];
    $first = get(STOCK, $filters);
    expect($first['query'])->toMatchArray(['asOf' => null, 'asOfDay' => null, 'locationDetail' => true, 'lotDetail' => false,
        'serialDetail' => false, 'placeIds' => [uid(Fixture::WEST_TEMPLE), uid(A), uid(B)]])
        ->and($first['asOf'])->toBe(Fixture::NOW)
        ->and($first['rows'][0])->toBe([
            'id' => [uid(A), uid(ITEM), null, null],
            'cells' => ['placeCodePath' => 'P210/P211', 'placeLabel' => 'M2 place 211', 'available' => '3', 'total' => '3'],
            'links' => [], 'groupKey' => [uid(A), 'm2ea'], 'operator' => ['thumbnail' => null, 'links' => []],
        ]);
    $totals = ['rowCount' => '2', 'byUnit' => [['baseUnit' => 'm2ea', 'quantities' => [
        'available' => '5', 'loaned' => '0', 'damaged' => '0', 'total' => '5',
    ]]], 'itemCount' => '2'];
    expect($first['operator'])->toBe([
        'prefixGroups' => [
            ['key' => [uid(A)], 'parentKey' => null, 'label' => 'M2 place 211', 'totals' => $totals, 'childCount' => '1'],
            ['key' => [uid(A), 'm2ea'], 'parentKey' => [uid(A)], 'label' => 'm2ea', 'totals' => $totals, 'childCount' => '2'],
        ], 'matchedItemCount' => '2', 'facets' => [],
    ]);
    $second = get(STOCK, echoQuery($first['query']) + ['limit' => 1, 'cursor' => $first['nextCursor']], time: Fixture::LATER);
    expect($second['query'])->toEqual($first['query'])
        ->and($second['asOf'])->toBe(Fixture::LATER)
        ->and($second['rows'][0]['id'])->toBe([uid(A), uid(LOT_ITEM), null, null])
        ->and($second['operator'])->toEqual($first['operator'])
        ->and($second['totals'])->toMatchArray(['rowCount' => '3', 'itemCount' => '2'])
        ->and(quantities($second['totals'])['m2ea']['total'])->toBe('10');
    $third = get(STOCK, echoQuery($first['query']) + ['limit' => 1, 'cursor' => $second['nextCursor']]);
    expect($third['rows'][0]['id'])->toBe([uid(B), uid(ITEM), null, null])
        ->and($third['nextCursor'])->toBeNull();

    $historic = get(STOCK, OP + ['asOf' => BASELINE, 'locationDetail' => 'true', 'columns' => 'available', 'itemId' => uid(ITEM)]);
    expect($historic['query']['asOf'])->toBe(BASELINE)
        ->and(array_column(array_column($historic['rows'], 'cells'), 'available'))->toBe(['5', '3']);
    $day = get(STOCK, OP + ['asOfDay' => '2026-10-14', 'itemId' => uid(ITEM), 'columns' => 'available']);
    expect($day['query'])->toMatchArray(['asOfDay' => '2026-10-14', 'asOf' => null])
        ->and($day['asOf'])->toBe('2026-10-15T03:59:59.999999Z')
        ->and($day['rows'][0]['cells'])->toBe(['available' => '8']);
    $byLot = get(STOCK, OP + ['lotId' => uid(741), 'columns' => 'lot,total']);
    expect($byLot['query']['lotDetail'])->toBeTrue()->and($byLot['rows'][0]['id'])->toBe([null, uid(LOT_ITEM), uid(741), null]);

    $reconcile = get('/browse/reconciliation', OP + [
        'placeId' => uid(Fixture::WEST_TEMPLE), 'locationDetail' => 'true', 'itemId' => uid(ITEM), 'from' => '2026-10-15',
        'columns' => 'placeCodePath,opening,incoming,outgoing,adjustments,closing',
    ], Fixture::WEST);
    expect($reconcile['rows'][0]['cells'])->toBe([
        'placeCodePath' => 'P210/P211', 'opening' => '5', 'incoming' => '0', 'outgoing' => '2', 'adjustments' => '0', 'closing' => '3',
    ])->and($reconcile['rows'][0]['links'])->toBe([]);
    expect(json_encode($reconcile, JSON_THROW_ON_ERROR))->not->toContain(uid(B), 'M2 place '.B);
    $fixture->grant(Fixture::ADMIN, ['damage']);
    post('/damage', ['lines' => [line(ITEM, '1') + ['from' => uid(B), 'to' => uid(B)]]]);
    $damaged = get('/browse/damage', OP + ['locationDetail' => 'true', 'columns' => 'placeCodePath,damaged']);
    expect($damaged['rows'][0]['cells'])->toBe(['placeCodePath' => 'P220/P221', 'damaged' => '1'])
        ->and(get('/browse/damage', OP, Fixture::WEST)['rows'])->toBe([]);

    $legacy = get(STOCK, ['locationDetail' => 'true', 'groupBy' => 'place,baseUnit', 'limit' => 1]);
    expect($legacy)->not->toHaveKey('operator')->and($legacy['groups'][0]['key'])->toBe([uid(A), 'm2ea']);
    expect(get('/holdings', ['limit' => 1])['rows'][0])->not->toHaveKey('operator');
    error(request('GET', path(STOCK, $filters + ['cursor' => $legacy['nextCursor']])), 422, 'INVALID_FIELD', '/cursor');
});

test('M7 syntax precedes reference visibility, which precedes cursor, action and time', function (): void {
    seed();
    post('/receipts', receipt(A));
    post('/receipts', receipt(B));
    $root = STOCK.'?profile=operator&';
    $bad = uid(B).',broken';
    foreach ([
        ['placeIds='.uid(B).'&place%49ds='.uid(A), '/placeIds'],
        ['categoryIds='.$bad, '/categoryIds/1'],
        ['columns=itemName,itemName', '/columns/1'],
        ['groupBy=itemCode,baseUnit,category', '/groupBy/2'],
        ['groupBy=itemCode,bad', '/groupBy/1'],
        ['searchFields=item,member&q=x', '/searchFields/1'],
        ['searchFields=item&q=%E3%80%80', '/searchFields'],
        ['q='.str_repeat('%E5%BA%AB', 121), '/q'],
        ['q=%00', '/q'],
        ['sort=available', '/sort'],
        ['groupKey=a', '/groupKey'],
        ['lotId='.uid(799).'&lotDetail=false', '/lotDetail'],
        ['placeId='.uid(A).'&placeIds='.uid(B), '/placeIds'],
        ['stockless=true&serialDetail=false', '/stockless'],
        ['categoryIds[]='.uid(799), '/categoryIds[]'],
    ] as [$query, $field]) {
        error(request('GET', $root.$query, actor: Fixture::WEST), 422, 'INVALID_FIELD', $field);
    }
    error(request('GET', $root.'placeIds=x&placeIds=y', headers: ['Cookie' => '']), 401, 'UNAUTHENTICATED');
    error(request('GET', STOCK.'?profile=other'), 422, 'INVALID_FIELD', '/profile');
    error(request('GET', STOCK.'?placeIds='.uid(A)), 422, 'INVALID_FIELD', '/placeIds');
    error(request('GET', $root.'lotId='.uid(799).'&cursor=broken'), 404, 'NOT_FOUND');
    error(request('GET', $root.'placeId='.uid(B).'&cursor=broken', actor: Fixture::WEST), 404, 'NOT_FOUND');
    $future = 'asOfDay=2026-10-16';
    error(request('GET', $root.'placeId='.uid(A).'&cursor=broken&'.$future), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', $root.$future), 422, 'INVALID_TIME', '/asOfDay');

    $page = get(STOCK, OP + ['limit' => 1, 'locationDetail' => 'true']);
    $next = echoQuery($page['query']) + ['cursor' => $page['nextCursor']];
    error(request('GET', path(STOCK, $next), actor: Fixture::OTHER_ADMIN), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', path(STOCK, array_replace($next, ['direction' => 'desc']))), 422, 'INVALID_FIELD', '/cursor');
    grants(Fixture::ADMIN, [0 => ['read', 'catalog_read', 'manage_grants']]);
    error(request('GET', path(STOCK, $next)), 422, 'INVALID_FIELD', '/cursor');
});

test('M7IR-10 rejects an unknown base unit before checking a cursor', function (array $paging): void {
    seed();
    post('/receipts', receipt(A, qty: '5'));

    error(request('GET', path(STOCK, OP + ['baseUnits' => 'm2ea,unknown-unit'] + $paging),
        actor: Fixture::WEST), 404, 'NOT_FOUND');
})->with([
    'first page' => [[]],
    'forged cursor' => [['cursor' => 'broken']],
]);

test('M7 base-unit filters preserve scoped quantities without catalog read', function (): void {
    $fixture = seed();
    weightedItem($fixture);
    post('/receipts', receipt(A, qty: '5'));
    post('/receipts', receipt(B, qty: '9'));
    post('/receipts', ['lines' => [line(WEIGHT, '2.5', entryUnit: 'm4kg') + ['to' => uid(B)]]]);
    $fixture->grant(Fixture::GRANTEE, ['read'], A);

    $query = OP + ['baseUnits' => 'm2ea'];
    $local = get(STOCK, $query, Fixture::GRANTEE);
    expect(array_column($local['rows'], 'id'))->toBe([[null, uid(ITEM), null, null]])
        ->and(quantities($local['totals']))->toBe(['m2ea' => [
            'available' => '5', 'loaned' => '0', 'damaged' => '0', 'total' => '5',
        ]]);
    error(request('GET', path(STOCK, $query + ['cursor' => 'broken']), actor: Fixture::GRANTEE),
        422, 'INVALID_FIELD', '/cursor');
    expect(get(STOCK, OP + ['baseUnits' => 'm4kg'], Fixture::WEST)['rows'])->toBe([]);
    expect(quantities(get(STOCK, OP + ['baseUnits' => 'm4kg'])['totals'])['m4kg']['total'])->toBe('2.5');
});

test('M7 place tree stops at denied edges while the physical read includes an independently readable shelf', function (): void {
    $fixture = seed();
    post('/receipts', receipt(Fixture::SHELF, qty: '4'));
    $fixture->place(742, Fixture::SHELF, 'shelf', A);
    $fixture->sql('UPDATE place SET label = ?, revision = revision + 1 WHERE id = ?', ['Synthetic Ｓｈｅｌｆ　Long', uid(Fixture::SHELF)]);
    $fixture->sql('UPDATE place SET retired = true, revision = revision + 1 WHERE id = ?', [uid(A)]);
    grants(Fixture::GRANTEE, [Fixture::WEST_TEMPLE => ['read'], Fixture::SHELF => ['read']]);
    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')", [uid(Fixture::GRANTEE), uid(A)]);

    $tree = '/operator/places';
    $read = Fixture::GRANTEE;
    $roots = get($tree, actor: $read);
    expect(array_column($roots['rows'], 'id'))->toBe([uid(Fixture::WEST_TEMPLE), uid(Fixture::SHELF)])
        ->and($roots['rows'][0]['childCount'])->toBe(2)
        ->and($roots['rows'][1])->toBe([
            'id' => uid(Fixture::SHELF), 'parentId' => null, 'code' => 'P212', 'label' => 'Synthetic Ｓｈｅｌｆ　Long',
            'pathSegments' => [['code' => 'P212', 'label' => 'Synthetic Ｓｈｅｌｆ　Long']],
            'type' => 'shelf', 'active' => true, 'storable' => true, 'childCount' => 1,
        ]);
    expect(get($tree, ['parentId' => uid(Fixture::WEST_TEMPLE), 'q' => 'shelf long'], $read)['rows'])->toBe([])
        ->and(array_column(get($tree, ['q' => 'Ｐ２１２　shelf'], $read)['rows'], 'id'))->toBe([uid(Fixture::SHELF)])
        ->and(array_column(get($tree, ['q' => 'P212'], $read)['rows'], 'id'))->toBe([uid(Fixture::SHELF), uid(742)]);
    error(request('GET', $tree.'?parentId='.uid(A).'&cursor=invalid', actor: $read), 404, 'NOT_FOUND');
    expect(get($tree, ['q' => ' Ｐ２１０　/ p211 / P212 '])['rows'][0]['roomPhase'])->toBe('live');

    $local = get('/browse/locations', OP + ['placeId' => uid(Fixture::WEST_TEMPLE), 'columns' => 'placeCodePath,placeLabel,total'], $read);
    expect($local['rows'][0]['cells'])->toBe(['placeCodePath' => 'P212', 'placeLabel' => 'Synthetic Ｓｈｅｌｆ　Long', 'total' => '4']);
    expect(get('/browse/locations', OP + ['q' => 'P210/P211/P212'], $read)['rows'])->toBe([]);
    expect(get('/places', ['q' => 'Long'], $read)['rows'])->toBe([]);
});

test('M7 stock applies authorized category and literal matching before aggregation and isolates stockless scope', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO category (id,parent_id,label) VALUES (?,null,'Synthetic root'),(?,?,'Synthetic child') ON CONFLICT (id) DO NOTHING",
        [uid(743), uid(744), uid(743)]);
    $fixture->sql('UPDATE item SET category_id = ?, name = ?, description = ? WHERE id = ?', [uid(744), 'Straße 100%_Box', 'Private note token', uid(ITEM)]);
    $fixture->sql("INSERT INTO item_code (code,item_id,canonical) VALUES ('M7-ALIAS',?,false)", [uid(ITEM)]);
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '5'), BASELINE);
    post('/lots', lot(745, null, null, 'unknown'), BASELINE);
    post('/receipts', receipt(B, LOT_ITEM, '2', [allocation('2', 745)]), BASELINE);

    foreach (['STRASSE 100%_', 'm7-alias'] as $needle) {
        $found = get(STOCK, OP + ['q' => $needle, 'categoryIds' => uid(743), 'baseUnits' => 'm2ea', 'tracking' => 'none']);
        expect($found['rows'][0]['cells']['category'])->toBe('Synthetic child')
            ->and(quantities($found['totals'])['m2ea']['total'])->toBe('13');
    }
    $matched = get(STOCK, OP + ['q' => 'p210 / p211', 'searchFields' => 'place,item', 'columns' => 'total']);
    expect($matched['rows'][0]['cells'])->toBe(['total' => '8']);
    $or = get(STOCK, OP + ['categoryIds' => uid(743), 'uncategorized' => 'true', 'baseUnits' => 'm2ea', 'sort' => 'available']);
    expect($or['operator']['matchedItemCount'])->toBe('2');
    expect(get(STOCK, OP + ['q' => 'Private note token'])['rows'])->toBe([]);
    expect(get(STOCK, OP + ['q' => 'm2-lot-745', 'searchFields' => 'lot'])['rows'][0]['id'][1])->toBe(uid(LOT_ITEM));
    expect(get(STOCK, OP + ['q' => 'm2-lot-745', 'searchFields' => 'lot'], Fixture::WEST)['rows'])->toBe([]);

    $fixture->grant(Fixture::GRANTEE, ['read'], A);
    $filters = OP + ['groupBy' => 'baseUnit,category', 'columns' => 'category,total'];
    $scoped = get(STOCK, $filters, Fixture::GRANTEE);
    expect($scoped['rows'][0]['cells'])->toBe(['category' => null, 'total' => '8'])
        ->and($scoped['rows'][0]['groupKey'])->toBe(['m2ea'])
        ->and($scoped['operator']['prefixGroups'])->toHaveCount(1)
        ->and($scoped['operator']['prefixGroups'][0]['childCount'])->toBe('0')
        ->and($scoped['groups'])->toBe([]);
    error(request('GET', path(STOCK, OP + ['categoryIds' => uid(743)]), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', path(STOCK, OP + ['stockless' => 'true', 'asOfDay' => '2026-10-16']), actor: Fixture::GRANTEE), 403, 'FORBIDDEN');

    $scope = OP + ['stockless' => 'true', 'placeId' => uid(A), 'columns' => 'available,loaned,damaged,total', 'limit' => 1];
    $stockless = get(STOCK, $scope, Fixture::WEST);
    $zero = ['available' => '0', 'loaned' => '0', 'damaged' => '0', 'total' => '0'];
    expect($stockless['rows'][0]['id'][1])->toBe(uid(LOT_ITEM))
        ->and($stockless['rows'][0]['cells'])->toBe($zero)
        ->and($stockless['operator']['matchedItemCount'])->toBe('2')
        ->and($stockless['query'])->not->toHaveKeys(['stockStatus', 'locationDetail', 'lotDetail', 'serialDetail']);
    $next = get(STOCK, echoQuery($stockless['query']) + ['cursor' => $stockless['nextCursor']], Fixture::WEST);
    expect($next['rows'][0]['id'][1])->toBe(uid(Fixture::SERIAL))->and($next['rows'][0]['cells'])->toBe($zero);
    expect(get(STOCK, ['stockStatus' => 'all', 'placeId' => uid(A)], Fixture::WEST)['totals']['rowCount'])->toBe('1');
});

test('M7 serial and barcode matching follows exact visible scan targets at historical cutoffs', function (): void {
    $fixture = seed();
    $at = ['asOf' => BASELINE, 'columns' => 'total'];
    foreach ([761 => 'Synthetic-Hidden-Tag', 762 => 'Synthetic-Visible-Tag'] as $id => $tag) {
        post('/units/tracked', ['id' => uid($id), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => $tag,
            'manufacturerSerial' => 'M7-Manufacturer-'.$id], BASELINE);
    }
    post('/receipts', receipt(A, Fixture::SERIAL, '2', [allocation('1', unit: 761), allocation('1', unit: 762)]), BASELINE);
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES
        ('M7-SECRET-BARCODE','unit',?,'barcode',true),('M7-PUBLIC-BARCODE','unit',?,'barcode',true)", [uid(761), uid(762)]);
    post('/transfers', ['lines' => [line(Fixture::SERIAL, '1', [allocation('1', unit: 761)]) + [
        'from' => uid(A), 'to' => uid(B), 'condition' => 'fit',
    ]]]);
    $scope = OP + $at + ['placeId' => uid(A)];
    foreach (['Synthetic-Hidden-Tag' => 'serial', 'M7-SECRET-BARCODE' => 'barcode',
        'synthetic-visible-tag' => 'serial', 'M7-PUBLIC' => 'barcode'] as $needle => $field) {
        expect(get(STOCK, $scope + ['q' => $needle, 'searchFields' => $field], Fixture::WEST)['rows'])->toBe([]);
    }
    foreach (['Synthetic-Visible-Tag' => 'serial', 'M7-PUBLIC-BARCODE' => 'barcode'] as $needle => $field) {
        $result = get(STOCK, $scope + ['q' => $needle, 'searchFields' => $field], Fixture::WEST);
        expect($result['rows'][0]['id'])->toBe([null, uid(Fixture::SERIAL), null, null])
            ->and($result['rows'][0]['cells'])->toBe(['total' => '1']);
    }
    $visible = get(STOCK, OP + ['unitId' => uid(762), 'columns' => 'serial,total'], Fixture::WEST);
    expect($visible['query']['serialDetail'])->toBeTrue()
        ->and($visible['rows'][0]['cells'])->toBe(['serial' => 'Synthetic-Visible-Tag', 'total' => '1']);
    error(request('GET', path(STOCK, $scope + ['unitId' => uid(761)]), actor: Fixture::WEST), 404, 'NOT_FOUND');
});

test('M7 expiry projects exact and interval days across the fall DST boundary', function (): void {
    seed();
    foreach ([
        [746, '2026-11-01', '2026-11-01', 'day'],
        [747, '2026-10-31', '2026-11-02', 'range'],
        [748, null, null, 'unknown'],
    ] as [$id, $first, $last, $precision]) {
        post('/lots', lot($id, $first, $last, $precision), BASELINE);
        post('/receipts', receipt(A, LOT_ITEM, '2', [allocation('2', $id)]), BASELINE);
    }
    $expiry = get('/browse/expiry', OP + ['asOfDay' => '2026-11-01', 'columns' => 'lot,first,last,remainingDays,expiryMonth,expiry',
        'groupBy' => 'expiryMonth,expiry', 'serialDetail' => 'true'], time: '2026-11-02T16:00:00.000000Z');
    expect($expiry['asOf'])->toBe('2026-11-02T04:59:59.999999Z');
    $rows = array_column(array_column($expiry['rows'], 'cells'), null, 'lot');
    expect($rows['M2-LOT-746'])->toMatchArray(['remainingDays' => 0, 'expiryMonth' => '2026-11', 'expiry' => '有效'])
        ->and($rows['M2-LOT-747'])->toMatchArray(['remainingDays' => ['first' => -1, 'last' => 1], 'expiryMonth' => null, 'expiry' => '效期不确定'])
        ->and($rows['M2-LOT-748'])->toMatchArray(['remainingDays' => null, 'expiryMonth' => null, 'expiry' => '未知'])
        ->and($expiry['operator']['prefixGroups'][0])->toMatchArray(['key' => [null], 'label' => '跨月或未知', 'childCount' => '2']);
});
