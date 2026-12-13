<?php

namespace Tests\Feature\M4Reports;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;
use function Tests\Feature\M3Blackbox\checkout;
use function Tests\Feature\M3Blackbox\clock;
use function Tests\Feature\M3Blackbox\countInput;
use function Tests\Feature\M3Blackbox\issue;
use function Tests\Feature\M3Blackbox\nativeReplay;
use function Tests\Feature\M3Blackbox\onlyRead;
use function Tests\Feature\M3Blackbox\transfer;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/../M3Blackbox/Support.php';

/** @param array<string,mixed> $query
 * @return array<string,mixed>
 */
function browse(string $view, array $query = [], int $actor = Fixture::ADMIN): array
{
    return onlyRead('/browse/'.$view.'?'.http_build_query($query), $actor);
}

test('movement rollups deduplicate lines, seek by order and keep hidden endpoints out of local reports', function (): void {
    new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '10') + ['effectiveAt' => Fixture::EARLIER]));
    $mixed = transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '4');
    $mixed['lines'][] = transfer(Fixture::ROOM, Fixture::SHELF, '1')['lines'][0];
    $id = ok(request('POST', '/transfers', $mixed))['eventId'];
    $report = browse('movements', ['kind' => 'transfer']);
    expect($report['rows'][0]['id'])->toBe($id)
        ->and($report['totals']['lineCount'])->toBe('2')
        ->and($report['totals']['recordCount'])->toBe('1')
        ->and($report['totals']['byUnit'])->toBe([['baseUnit' => 'm2ea', 'quantities' => ['touched' => '5', 'netAvailable' => '0']]]);
    $filter = ['kind' => 'transfer', 'layout' => 'lines', 'limit' => 1, 'groupBy' => 'itemCode'];
    $first = browse('movements', $filter);
    expect($first['rows'][0]['id'])->toBe($id.':1:1')
        ->and($first['groups'][0]['totals']['rowCount'])->toBe('2')
        ->and($first['nextCursor'])->not->toBeNull();
    $second = browse('movements', ['limit' => 2, 'cursor' => $first['nextCursor']] + $filter);
    expect($second['rows'][0]['id'])->toBe($id.':2:1')->and($second['totals'])->toBe($first['totals']);
    error(request('GET', '/browse/movements?'.http_build_query(['cursor' => $first['nextCursor']] + $filter), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', '/browse/movements?'.http_build_query(['cursor' => $first['nextCursor'].'a'] + $filter)), 422, 'INVALID_FIELD', '/cursor');
    expect(browse('movements', $filter, Fixture::WEST)['rows'])->toBe([]);
    error(request('GET', '/browse/movements?recordId='.$id, actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('GET', '/browse/stock?placeId='.uid(Fixture::OTHER_ROOM), actor: Fixture::WEST), 404, 'NOT_FOUND');
    $recon = browse('reconciliation', ['from' => '2026-10-15'], Fixture::WEST);
    expect($recon['totals']['byUnit'][0]['quantities'])->toBe([
        'opening' => '10', 'incoming' => '1', 'outgoing' => '5', 'adjustments' => '0', 'closing' => '6',
    ])->and(json_encode($recon))->not->toContain(uid(Fixture::OTHER_ROOM));
})->group('m4-s1');

test('reconciliation preserves opening, count-to-zero, matching observations and per-unit exact totals', function (): void {
    $fixture = new Intake;
    $fixture->sql("INSERT INTO unit (code, label, quantity_scale) VALUES ('kg','千克',6)");
    $fixture->sql("INSERT INTO item (id,name,base_unit,tracking) VALUES (?,'合成重量物品','kg','none')", [uid(601)]);
    $fixture->sql("INSERT INTO item_code (code,item_id,canonical) VALUES ('SYN-WEIGHT',?,true)", [uid(601)]);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '10') + ['effectiveAt' => Fixture::EARLIER]));
    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '4')));
    $count = ok(request('POST', '/counts', countInput([Fixture::ROOM, Fixture::OTHER_ROOM], [
        target(Fixture::ROOM, '0', Fixture::PLAIN), target(Fixture::OTHER_ROOM, '4', Fixture::PLAIN),
    ]) + ['id' => uid(602)]));
    $posted = ok(request('POST', '/counts/'.$count['id'].'/confirm', ['reviewDigest' => $count['reviewDigest']]))['eventId'];
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, qty: '2'), headers: clock(Fixture::LATER)));
    ok(request('POST', '/receipts', ['lines' => [[
        'itemId' => uid(601), 'to' => uid(Fixture::OTHER_ROOM), 'entryUnit' => 'kg',
        'qty' => '1.000001', 'allocations' => [allocation('1.000001')],
    ]]], headers: clock(Fixture::LATER)));
    $result = ok(request('GET', '/browse/reconciliation?from=2026-10-15&locationDetail=true', headers: clock(Fixture::LATER)), 200);
    expect($result['totals']['byUnit'])->toBe([
        ['baseUnit' => 'kg', 'quantities' => ['opening' => '0', 'incoming' => '1.000001', 'outgoing' => '0', 'adjustments' => '0', 'closing' => '1.000001']],
        ['baseUnit' => 'm2ea', 'quantities' => ['opening' => '10', 'incoming' => '6', 'outgoing' => '4', 'adjustments' => '-6', 'closing' => '6']],
    ])->and($result['rows'][0]['cells']['closing'])->toBe('0');
    $counts = browse('counts', ['recordId' => $posted]);
    expect($counts['rows'][0]['cells']['lineCount'])->toBe('2')->and($counts['rows'][0]['cells']['difference'])->toBe('-6');
    $matched = browse('counts', ['placeId' => uid(Fixture::OTHER_ROOM)]);
    expect($matched['rows'][0]['cells']['lineCount'])->toBe('1')->and($matched['rows'][0]['cells']['difference'])->toBe('0');
    error(request('GET', '/browse/reconciliation?kind=issue'), 422, 'INVALID_FIELD', '/kind');
    error(request('GET', '/browse/reconciliation?from=2026-10-16'), 422, 'INVALID_TIME', '/from');
    error(request('GET', '/browse/reconciliation?from=2026-10-15&through=2026-10-12'), 422, 'INVALID_FIELD', '/through');
})->group('m4-s1');

test('dated checkout, loan-only loss, inverse and physical damage participate in cutoff math', function (): void {
    $fixture = new Intake;
    $fixture->native->grant(Fixture::ADMIN, ['damage']);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '10') + ['effectiveAt' => Fixture::EARLIER]));
    $loan = ok(request('POST', '/loans', checkout(Fixture::ROOM, '4', 611, '2026-10-14')))['eventId'];
    $settlement = ok(request('POST', '/settlements', ['lines' => [[
        'loanAllocationId' => uid(611), 'memberId' => uid(Fixture::MEMBER), 'qty' => '1', 'lotId' => null, 'unitId' => null,
        'outcome' => 'lost', 'to' => null,
    ]]], headers: clock(Fixture::LATER)))['eventId'];
    $before = browse('stock', ['asOf' => '2026-10-15T15:59:59.999999Z']);
    expect($before['rows'][0]['cells'])->toMatchArray(['available' => '10', 'loaned' => '0', 'total' => '10']);
    $on = browse('stock', ['asOf' => Fixture::NOW, 'stockStatus' => 'loaned']);
    expect($on['rows'][0]['cells'])->toMatchArray(['available' => '6', 'loaned' => '4', 'total' => '10']);
    $historical = browse('loans', ['asOf' => Fixture::NOW, 'due' => 'overdue']);
    expect($historical['rows'][0]['links'][0]['href'])->toContain('/browse/loans?recordId='.$loan)
        ->and($historical['rows'][0]['cells']['outstanding'])->toBe('4');
    $loss = ok(request('GET', '/browse/movements?recordId='.$settlement, headers: clock(Fixture::LATER)), 200);
    expect($loss['rows'][0]['cells'])->toMatchArray(['touched' => '1', 'netAvailable' => '0']);
    $secondCheckout = ok(request('POST', '/loans', checkout(Fixture::ROOM, '1', 612)))['eventId'];
    reverse($secondCheckout);
    expect(browse('loans', ['recordId' => $secondCheckout, 'state' => 'all'])['rows'])->toBe([]);
    $damage = ok(request('POST', '/damage', ['lines' => [
        line(Fixture::PLAIN, '2') + ['from' => uid(Fixture::ROOM), 'to' => uid(Fixture::ROOM)],
    ]]))['eventId'];
    expect(browse('damage')['rows'][0]['cells']['damaged'])->toBe('2')
        ->and(browse('movements', ['recordId' => $damage])['rows'][0]['cells'])->toMatchArray(['touched' => '2', 'netAvailable' => '-2']);
})->group('m4-s1');

test('expiry uses site dates and the latest revision, and dashboard links use one comparable cutoff', function (): void {
    new Intake;
    foreach ([621 => ['day', '2026-10-13', '2026-10-13'], 622 => ['range', '2026-10-11', '2026-10-15'], 623 => ['unknown', null, null]] as $id => [$precision, $first, $last]) {
        ok(request('POST', '/lots', [
            'id' => uid($id), 'itemId' => uid(Fixture::LOT), 'code' => 'SYN-LOT-'.$id, 'manufacturedOn' => null,
            'precision' => $precision, 'first' => $first, 'last' => $last, 'sourceNote' => null,
        ]));
        ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '2', [allocation('2', $id)]) + ['effectiveAt' => Fixture::EARLIER]));
    }
    ok(request('POST', '/receipts', receipt(Fixture::ROOM)));
    ok(request('POST', '/issues', issue(Fixture::ROOM, '1') + ['note' => '合成发放']));
    expect(browse('expiry', ['asOfDay' => '2026-10-13', 'expiry' => 'valid'])['rows'][0]['cells']['lot'])->toBe('SYN-LOT-621');
    expect(browse('expiry', ['asOf' => '2026-10-14T00:00:00-04:00', 'expiry' => 'expired'])['rows'][0]['cells']['lot'])->toBe('SYN-LOT-621');
    expect(browse('expiry', ['expiry' => 'unknown'])['rows'][0]['cells']['lot'])->toBe('SYN-LOT-623');
    expect(browse('expiry', ['expiry' => 'soon'])['rows'][0]['cells']['expiry'])->toBe('效期不确定');
    ok(request('PUT', '/lots/'.uid(621), [
        'expectedVersion' => 1, 'manufacturedOn' => null, 'precision' => 'day',
        'first' => '2026-11-01', 'last' => '2026-11-01', 'sourceNote' => null,
    ]), 200);
    expect(browse('expiry', ['asOfDay' => '2026-10-14', 'lotId' => uid(621)])['rows'][0]['cells'])
        ->toMatchArray(['expiry' => '有效', 'last' => '2026-11-01']);
    $dashboard = onlyRead('/dashboard?placeId='.uid(Fixture::ROOM));
    expect($dashboard['cards'])->toHaveCount(9)->and($dashboard['actions'])->toHaveCount(5);
    foreach ($dashboard['cards'] as $card) {
        expect($card['filters'])->not->toHaveKey('asOf')
            ->and($card['filters'])->not->toHaveKey('asOfDay')
            ->and(browse(basename($card['destination']), $card['filters'])['totals'])->toBe($card['totals']);
    }
    error(request('GET', '/browse/stock?asOfDay=2026-10-16'), 422, 'INVALID_TIME', '/asOfDay');
    error(request('GET', '/browse/stock?asOf=2026-10-15T16:00:00.000001Z'), 422, 'INVALID_TIME', '/asOf');
    error(request('GET', '/browse/stock?asOf='.urlencode(Fixture::NOW).'&asOfDay=2026-10-15'), 422, 'INVALID_FIELD', '/asOfDay');
    error(request('GET', '/browse/stock?groupBy=place'), 422, 'INVALID_FIELD', '/groupBy');
    error(request('GET', '/browse/locations?locationDetail=false'), 422, 'INVALID_FIELD', '/locationDetail');
})->group('m4-s1');

test('saved views resolve relative civil dates, preserve versions and enforce ownership and retained scope', function (): void {
    $fixture = new Intake;
    $definition = ['name' => '合成已保存查询', 'view' => 'reconciliation',
        'query' => ['placeId' => uid(Fixture::ROOM)], 'relativePeriod' => ['days' => 2]];
    $created = ok(request('POST', '/saved-views', $definition, Fixture::WEST, key(630)));
    $url = '/saved-views/'.$created['id'];
    expect($created['version'])->toBe(1)->and($created['query']['from'])->toBeNull();
    expect(onlyRead($url, Fixture::WEST))->toEqual($created);
    expect(onlyRead('/saved-views?limit=1', Fixture::WEST)['rows'])->toEqual([$created]);
    error(request('GET', $url, actor: Fixture::ADMIN), 404, 'NOT_FOUND');
    $run = ok(request('GET', $url.'/run', actor: Fixture::WEST, headers: clock('2026-11-02T05:00:00.000000Z')), 200);
    expect($run['query'])->toMatchArray(['from' => '2026-11-01', 'through' => '2026-11-02', 'asOf' => '2026-11-02T05:00:00.000000Z']);
    $edit = array_replace($definition, ['name' => '合成已编辑查询', 'expectedVersion' => 1]);
    $updated = ok(request('PUT', $url, $edit, Fixture::WEST, key(631)), 200);
    expect($updated['version'])->toBe(2);
    nativeReplay(request('PUT', $url, $edit, Fixture::WEST, key(631)), $updated, 200);
    error(request('PUT', $url, $edit, Fixture::WEST, key(632)), 409, 'STALE_VERSION');
    error(request('POST', '/saved-views', array_replace($definition, ['name' => $updated['name']]), Fixture::WEST, key(633)), 409, 'IDENTITY_CONFLICT', '/name');
    error(request('POST', '/saved-views', array_replace($definition, ['query' => ['from' => '2026-10-01']]), Fixture::WEST, key(634)),
        422, 'INVALID_FIELD', '/relativePeriod');
    $deleted = ok(request('DELETE', $url, ['expectedVersion' => 2], Fixture::WEST, key(635)), 200);
    expect($deleted['deleted'])->toBeTrue();
    nativeReplay(request('DELETE', $url, ['expectedVersion' => 2], Fixture::WEST, key(635)), $deleted, 200);
    error(request('GET', $url.'/run', actor: Fixture::WEST), 404, 'NOT_FOUND');
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read'", [uid(Fixture::WEST)]);
    error(request('PUT', $url, $edit, Fixture::WEST, key(631)), 404, 'NOT_FOUND');
    error(request('POST', '/saved-views', $definition, Fixture::WEST, key(630)), 404, 'NOT_FOUND');
    expect(onlyRead('/saved-views', Fixture::WEST)['rows'])->toBe([]);
})->group('m4-s1');

test('reconciliation validates the cursor before rejecting a future period', function (): void {
    (new Fixture)->reset();
    $path = '/browse/reconciliation?from=2026-10-16&through=2026-10-16';
    error(request('GET', $path.'&cursor=malformed'), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', $path), 422, 'INVALID_TIME', '/from');
});

test('browse validates the cursor before rejecting a future cutoff', function (): void {
    (new Fixture)->reset();
    foreach (['/browse/stock?asOfDay=2026-10-16' => '/asOfDay', '/browse/stock?asOf=2026-10-15T16:00:00.000001Z' => '/asOf',
        '/browse/reconciliation?asOfDay=2026-10-16' => '/asOfDay'] as $path => $field) {
        error(request('GET', $path.'&cursor=malformed'), 422, 'INVALID_FIELD', '/cursor');
        error(request('GET', $path), 422, 'INVALID_TIME', $field);
    }
});

test('default reconciliation period binds the returned query and preserves totals across pages', function (): void {
    new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '2')));
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, qty: '3')));
    $first = browse('reconciliation', ['locationDetail' => 'true', 'groupBy' => 'baseUnit', 'limit' => 1]);
    expect($first['query'])->toMatchArray(['from' => '2026-09-16', 'through' => '2026-10-15']);
    expect($first['nextCursor'])->not->toBeNull()->and($first['rows'])->toHaveCount(1);
    expect($first['totals']['rowCount'])->toBe('2')->and($first['totals']['byUnit'][0]['quantities']['closing'])->toBe('5');

    $query = array_filter($first['query'], static fn ($value) => $value !== null);
    foreach ($query as &$value) {
        $value = match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => implode(',', $value),
            default => $value,
        };
    }
    unset($value);
    $query += ['cursor' => $first['nextCursor'], 'limit' => 2];
    $second = browse('reconciliation', $query);
    expect($second['query'])->toBe($first['query'])->and($second['totals'])->toBe($first['totals'])
        ->and($second['groups'])->toBe($first['groups'])->and($second['nextCursor'])->toBeNull()
        ->and($second['rows'])->toHaveCount(1)->and($second['rows'][0]['id'])->not->toBe($first['rows'][0]['id']);
    $query['from'] = '2026-09-17';
    error(request('GET', '/browse/reconciliation?'.http_build_query($query)), 422, 'INVALID_FIELD', '/cursor');
})->group('m4-s1');

test('one report snapshot holds page rows, group subtotals and opening/closing through a competing commit', function (): void {
    new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '2') + ['effectiveAt' => Fixture::EARLIER]));
    $path = '/browse/reconciliation?from=2026-10-15&groupBy=baseUnit&limit=1';
    $barrier = new Barrier(8471);
    $pending = null;
    try {
        $barrier->hold(function () use ($barrier, $path, &$pending): void {
            $pending = Http::dispatch(Http::native('GET', $path, []), ['X-P3A-Gate-Read-Snapshot' => '8471']);
            $barrier->pid();
            ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '1')));
        });
        [$status, $response] = Http::read($pending);
        expect($status)->toBe(200);
        $snapshot = $response['data'];
        $fresh = onlyRead($path);
        expect($snapshot['rows'][0]['cells'])->toMatchArray(['opening' => '2', 'incoming' => '0', 'closing' => '2'])
            ->and($snapshot['groups'][0]['totals'])->toBe($snapshot['totals'])
            ->and($snapshot['totals']['byUnit'][0]['quantities']['closing'])->toBe('2')
            ->and($fresh['totals']['byUnit'][0]['quantities']['closing'])->toBe('3');
    } finally {
        if (is_resource($pending)) {
            fclose($pending);
        }
    }
})->group('m4-s1');

test('historical aggregate retains local stock while serial detail follows current custody', function (): void {
    new Intake;
    ok(request('POST', '/units/tracked', ['id' => uid(671), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'SYN-HISTORY-SERIAL']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 671)])
        + ['effectiveAt' => Fixture::EARLIER]));
    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 671)));
    $query = ['asOf' => Fixture::EARLIER, 'placeId' => uid(Fixture::ROOM)];
    expect(browse('stock', $query, Fixture::WEST)['rows'][0]['cells']['available'])->toBe('1');
    expect(browse('stock', $query + ['serialDetail' => 'true'], Fixture::WEST)['rows'])->toBe([]);
    $revealed = browse('stock', $query + ['unitId' => uid(671)], Fixture::ADMIN);
    expect($revealed['query']['serialDetail'])->toBeTrue()
        ->and($revealed['rows'][0]['cells']['serial'])->toBe('SYN-HISTORY-SERIAL');
    error(request('GET', '/browse/stock?'.http_build_query($query + ['unitId' => uid(671)]), actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('GET', '/browse/stock?'.http_build_query($query + ['unitId' => uid(671), 'serialDetail' => 'false'])), 422, 'INVALID_FIELD', '/serialDetail');
})->group('m4-s1');
