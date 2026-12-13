<?php

namespace Tests\Feature\M8\LiveNavigation;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LATER;
use const Tests\Feature\M4Blackbox\LOT_ITEM;
use const Tests\Feature\M4Blackbox\NOW;

use Illuminate\Support\Str;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\pageProps;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\quantities;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

const OPERATOR = ['profile' => 'operator'];

const PERIOD = ['from' => '2026-10-01', 'through' => '2026-11-30'];

const NOVEMBER_NOW = '2026-11-02T17:00:00.000000Z';

const NOVEMBER_LATER = '2026-11-02T18:00:00.000000Z';

/** @return array<string,string> */
function criteria(string $href): array
{
    parse_str(parse_url($href, PHP_URL_QUERY) ?? '', $query);

    return $query;
}

function activity(Fixture $fixture): string
{
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    $type = (string) Str::uuid();
    $activity = (string) Str::uuid();
    post('/activities/types', ['id' => $type, 'label' => 'Synthetic kind', 'position' => 0, 'active' => true]);
    post('/activities', ['id' => $activity, 'label' => 'Synthetic activity', 'typeId' => $type,
        'startsOn' => '2026-10-02', 'endsOn' => '2026-11-30', 'archived' => false, 'placeIds' => [uid(A), uid(B)]]);

    return $activity;
}

function checkout(string $activity, int $allocation, string $time): string
{
    return post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => [
        line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid($allocation)]],
    ]], $time)['eventId'];
}

test('M8-01 live dashboard, item and activity destinations include a subsequent permitted write', function (): void {
    $activity = activity(seed());
    $place = ['placeId' => uid(A)];
    $itemPath = '/operator/items/'.uid(ITEM);
    $activityPath = '/operator/activities/'.$activity;
    $first = post('/receipts', receipt(A, qty: '5') + ['activityId' => $activity], BASELINE)['eventId'];
    checkout($activity, 1983, BASELINE);
    post('/settlements', ['lines' => [[
        'loanAllocationId' => uid(1983), 'memberId' => uid(Fixture::MEMBER), 'lotId' => null, 'unitId' => null,
        'qty' => '1', 'outcome' => 'returned', 'to' => uid(A),
    ]]], NOW);

    $native = get('/dashboard', $place);
    $operator = get('/dashboard', $place + OPERATOR + PERIOD);
    $item = get($itemPath, $place);
    $detail = get($activityPath, $place + PERIOD);
    expect(array_keys($native))->toBe(['asOf', 'restrictions', 'cards', 'actions'])
        ->and($operator['cards'])->toBe($native['cards'])
        ->and($native['asOf'])->toBe(NOW)
        ->and($native['actions'])->not->toBe([])
        ->and($detail['outstandingLoans']['recordCount'])->toBe('0');
    $filters = array_column($native['cards'], 'filters', 'label');
    expect($filters['近 30 日发放'])->toBe([
        'from' => '2026-09-16', 'through' => '2026-10-15', 'kind' => 'issue', 'purpose' => 'distribution',
    ] + $place)
        ->and($filters['近 7 日流动'])->toBe(['from' => '2026-10-09', 'through' => '2026-10-15'] + $place);

    $next = post('/receipts', receipt(A, qty: '4') + ['activityId' => $activity], LATER)['eventId'];
    $loan = checkout($activity, 1984, LATER);
    foreach ($native['cards'] as $card) {
        expect(array_intersect_key($card['filters'], ['asOf' => true, 'asOfDay' => true]))->toBe([])
            ->and($card['filters']['placeId'])->toBe(uid(A));
    }
    $nativeStock = $native['cards'][0];
    expect(quantities($nativeStock['totals'])['m2ea']['available'])->toBe('5')
        ->and(quantities(get($nativeStock['destination'], $nativeStock['filters'], time: LATER)['totals'])['m2ea']['available'])->toBe('8');

    $operatorKind = array_column($operator['operator']['kindCounts'], 'href', 'kind')['receipt'];
    $activityKind = array_column($detail['movementKinds'], 'href', 'kind')['receipt'];
    foreach ([$operatorKind, $activityKind] as $href) {
        $link = criteria($href);
        expect($link)->toMatchArray(PERIOD + $place + OPERATOR)
            ->and(array_intersect_key($link, ['asOf' => true, 'asOfDay' => true]))->toBe([]);
        $target = pageProps($href, time: LATER)['data'];
        expect($target['asOf'])->toBe(LATER)->and(array_column($target['rows'], 'id'))->toBe([$next, $first]);
    }
    $distribution = array_column($operator['operator']['distribution'], 'buckets', 'dimension');
    $places = array_column($distribution['place'], 'href', 'key');
    expect(criteria($places[uid(A)]))->toBe(OPERATOR + $place)
        ->and(quantities(get($places[uid(A)], time: LATER)['totals'])['m2ea']['available'])->toBe('8');
    foreach (array_filter(array_column($item['links'], 'href'), static fn ($href) => str_starts_with($href, '/browse/')) as $href) {
        $link = criteria($href);
        expect($link)->toMatchArray(OPERATOR + $place + ['itemId' => uid(ITEM)])
            ->and(array_intersect_key($link, ['asOf' => true, 'asOfDay' => true]))->toBe([]);
        $target = pageProps($href, time: LATER)['data'];
        expect($target['asOf'])->toBe(LATER);
        match ($target['view']) {
            'movements' => expect(array_column($target['rows'], 'id'))->toContain($next),
            'loans' => expect(array_column($target['rows'], 'id'))->toBe([$loan]),
            default => expect(quantities($target['totals'])['m2ea']['available'])->toBe('8'),
        };
    }
    $outstanding = get($detail['outstandingLoans']['href'], time: LATER);
    $link = criteria($detail['outstandingLoans']['href']);
    expect($link)->toMatchArray(PERIOD + ['state' => 'outstanding'])
        ->and(array_intersect_key($link, ['asOf' => true, 'asOfDay' => true]))->toBe([])
        ->and(array_column($outstanding['rows'], 'id'))->toBe([$loan]);
    $general = get($detail['links'][1]['href'], time: LATER);
    expect($general['query']['state'])->toBe('all')->and($general['totals']['recordCount'])->toBe('2');
});

test('live item and activity drill-downs retain their unbounded period under a Today account default', function (): void {
    $id = activity(seed());
    $receipt = post('/receipts', receipt(A, qty: '5') + ['activityId' => $id], BASELINE)['eventId'];
    $loan = checkout($id, 1987, BASELINE);
    ok(request('PUT', '/operator/preferences/date-range', ['defaultDateRange' => ['kind' => 'preset', 'preset' => 'today']]), 200);
    expect(pageProps('/browse/movements?profile=operator&placeId='.uid(A))['data']['rows'])->toBe([])
        ->and(pageProps('/browse/loans?profile=operator&placeId='.uid(A))['data']['rows'])->toBe([]);

    $scope = ['placeId' => uid(A)];
    $activity = get('/operator/activities/'.$id, $scope);
    $kind = array_column($activity['movementKinds'], null, 'kind')['receipt'];
    $item = get('/operator/items/'.uid(ITEM), $scope);
    $itemLinks = array_column($item['links'], 'href', 'label');
    foreach ([
        [$kind['href'], [$receipt]],
        [$activity['links'][0]['href'], [$loan, $receipt]],
        [$activity['links'][1]['href'], [$loan]],
        [$activity['outstandingLoans']['href'], [$loan]],
        [$itemLinks['查看货物流动'], [$loan, $receipt]],
        [$itemLinks['查看借用'], [$loan]],
    ] as [$href, $expectedIds]) {
        $query = criteria($href);
        expect($query)->toMatchArray($scope + ['periodMode' => 'explicit'])
            ->and(array_intersect_key($query, array_flip(['from', 'through', 'asOf', 'asOfDay'])))->toBe([]);
        $page = pageProps($href);
        expect(array_column($page['data']['rows'], 'id'))->toEqualCanonicalizing($expectedIds)
            ->and($page['inheritedRange'])->toBeNull();
    }
});

test('M8-01 resolves both historical selectors across DST and pins dashboard, item and document targets', function (array $selector, string $cutoff, string $siteDay): void {
    $fixture = seed();
    $activity = activity($fixture);
    post('/lots', lot(1985, '2026-11-16', '2026-11-16'), BASELINE);
    $receipt = post('/receipts', receipt(A, qty: '5') + ['activityId' => $activity], BASELINE)['eventId'];
    post('/receipts', receipt(A, LOT_ITEM, '2', [allocation('2', 1985)]), BASELINE);
    $loan = checkout($activity, 1986, NOW);
    $hidden = post('/receipts', receipt(B, qty: '7'), NOW)['eventId'];
    post('/receipts', receipt(A, qty: '3') + ['activityId' => $activity], NOVEMBER_LATER);

    $place = ['placeId' => uid(A)];
    $history = ['asOf' => $cutoff];
    $dashboard = get('/dashboard', OPERATOR + $selector, time: NOVEMBER_NOW);
    expect($dashboard['asOf'])->toBe($cutoff)
        ->and($dashboard['actions'])->toBe([])
        ->and($dashboard['cards'][8]['filters']['through'])->toBe($siteDay)
        ->and(array_column($dashboard['operator']['restrictions'], 'value', 'key')['movementPeriod'])->toEndWith($siteDay);
    foreach ($dashboard['cards'] as $card) {
        expect($card['filters'])->toMatchArray($history)->and($card['filters'])->not->toHaveKey('asOfDay');
        expect(get($card['destination'], $card['filters'], time: NOVEMBER_LATER)['totals'])->toBe($card['totals']);
    }

    $operator = get('/dashboard', OPERATOR + PERIOD + $selector, Fixture::WEST, NOVEMBER_NOW);
    $panels = $operator['operator'];
    $movement = array_column($panels['recentEvents'], 'href', 'id');
    expect($movement)->not->toHaveKey($hidden)->and($movement)->toHaveKey($receipt);
    foreach ([
        [$movement[$receipt], PERIOD + ['recordId' => $receipt], $receipt],
        [$panels['outstandingPreview'][0]['href'], ['recordId' => $loan, 'state' => 'outstanding'], $loan],
        [$panels['expiryPreview'][0]['href'], ['lotId' => uid(1985)] + $place, [uid(A), uid(LOT_ITEM), uid(1985), null]],
    ] as [$href, $expected, $id]) {
        $link = criteria($href);
        expect($link)->toMatchArray($history + $expected + OPERATOR)->and($link)->not->toHaveKey('asOfDay');
        expect(array_column(pageProps($href, Fixture::WEST, NOVEMBER_LATER)['data']['rows'], 'id'))->toBe([$id]);
    }
    foreach ($panels['distribution'] as $dimension) {
        foreach ($dimension['buckets'] as $bucket) {
            expect(criteria($bucket['href']))->toMatchArray($history + OPERATOR);
            expect(get($bucket['href'], actor: Fixture::WEST, time: NOVEMBER_LATER)['totals']['byUnit'])->toBe($bucket['quantities']);
        }
    }
    foreach ($panels['emptyPlaces']['rows'] as $empty) {
        expect($empty['href'])->toStartWith('/browse/stock?');
        expect(criteria($empty['href']))->toMatchArray($history + ['placeId' => $empty['placeId']]);
        expect(get($empty['href'], actor: Fixture::WEST, time: NOVEMBER_LATER)['rows'])->toBe([]);
    }

    $item = get('/operator/items/'.uid(LOT_ITEM), $place + $selector, time: NOVEMBER_NOW);
    $browser = path('/items/'.uid(LOT_ITEM), $place + $selector);
    [$status, $body] = \sendRaw('GET', $browser, actor: Fixture::ADMIN, headers: clock(NOVEMBER_NOW) + ['X-Inertia' => 'true']);
    $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
    expect($status)->toBe(200)->and($props['canEditItem'])->toBeFalse()->and($props['data'])->toBe($item);
    expect($item['stock']['asOf'])->toBe($cutoff)->and($item['links'])->toHaveCount(5);
    foreach (array_column($item['links'], 'href') as $href) {
        $link = criteria($href);
        expect($link)->toMatchArray($history + $place + ['itemId' => uid(LOT_ITEM)])->and($link)->not->toHaveKey('asOfDay');
        expect(pageProps($href, time: NOVEMBER_LATER)['data']['asOf'])->toBe($cutoff);
    }

    $activityQuery = $place + PERIOD + $selector;
    $detail = get('/operator/activities/'.$activity, $activityQuery, time: NOVEMBER_NOW);
    $outstanding = $detail['outstandingLoans'];
    expect($detail['asOf'])->toBe($cutoff)
        ->and(get($outstanding['href'], time: NOVEMBER_LATER)['totals'])->toBe($outstanding['totals']);
    $activityRow = get('/browse/activities', OPERATOR + $activityQuery, time: NOVEMBER_NOW)['rows'][0];
    $activityHref = $activityRow['links'][0]['href'];
    expect(criteria($activityHref))->toBe($history + PERIOD + $place);
    $kindHref = array_column($detail['movementKinds'], 'href', 'kind')['receipt'];
    expect(criteria($kindHref))->toMatchArray($history + PERIOD + $place + ['activityId' => $activity]);
    $row = get($kindHref, time: NOVEMBER_LATER)['rows'][0];
    expect($row['id'])->toBe($receipt)->and($row['links'][1]['href'])->toBe($activityHref)
        ->and(criteria($row['links'][0]['href']))->toMatchArray($history + PERIOD + ['recordId' => $receipt]);
    $nativeRecord = get('/browse/movements', $history + PERIOD + ['recordId' => $receipt], time: NOVEMBER_LATER)['rows'][0];
    expect(criteria($nativeRecord['links'][0]['href']))->toBe(['recordId' => $receipt] + $history);
})->with([
    'normalized repeated hour' => [['asOf' => '2026-11-01T01:30:00-05:00'], '2026-11-01T06:30:00.000000Z', '2026-11-01'],
    '25-hour New York day' => [['asOfDay' => '2026-11-01'], '2026-11-02T04:59:59.999999Z', '2026-11-01'],
    'today remains historical' => [['asOfDay' => '2026-11-02'], NOVEMBER_NOW, '2026-11-02'],
]);

test('M8-01 validates selector syntax before references and future times after current visibility', function (): void {
    $activity = activity(seed());
    foreach ([
        ['/dashboard', OPERATOR, OPERATOR + ['placeId' => uid(B)]],
        ['/operator/items/'.uid(ITEM), [], ['placeId' => uid(B)]],
        ['/operator/activities/'.$activity, [], ['placeId' => uid(B)]],
        ['/dashboard', OPERATOR, OPERATOR + ['categoryIds' => uid(1999)]],
    ] as [$endpoint, $visible, $hidden]) {
        foreach ([['asOf' => LATER, 'asOfDay' => '2026-10-15'], ['asOfDay' => '2026-02-30']] as $invalid) {
            error(request('GET', path($endpoint, $hidden + $invalid), actor: Fixture::WEST, headers: clock()), 422, 'INVALID_FIELD', '/asOfDay');
        }
        foreach (['asOf' => LATER, 'asOfDay' => '2026-10-16'] as $key => $value) {
            error(request('GET', path($endpoint, $hidden + [$key => $value]), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
            error(request('GET', path($endpoint, $visible + [$key => $value]), actor: Fixture::WEST, headers: clock()), 422, 'INVALID_TIME', '/'.$key);
        }
    }
    error(request('GET', '/dashboard?asOfDay=2026-10-15', headers: clock()), 422, 'INVALID_FIELD', '/asOfDay');
});

test('M8-01 keeps historical stock row identity links under current item visibility', function (): void {
    $fixture = seed();
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    post('/receipts', receipt(A, qty: '3'), BASELINE);
    $query = OPERATOR + ['asOfDay' => '2026-10-14', 'placeId' => uid(A)];
    $historical = get('/browse/stock', $query, Fixture::WEST);
    $href = $historical['rows'][0]['operator']['links'][0]['href'];
    expect($href)->toStartWith('/items/'.uid(ITEM).'?')
        ->and(criteria($href))->toBe(['placeId' => uid(A), 'asOf' => '2026-10-15T03:59:59.999999Z']);
    expect(get(str_replace('/items/', '/operator/items/', $href), actor: Fixture::WEST)['stock']['asOf'])->toBe($historical['asOf']);

    post('/issues', ['purpose' => 'distribution', 'lines' => [line(ITEM, '3') + ['from' => uid(A), 'condition' => 'fit']]]);
    $after = get('/browse/stock', $query, Fixture::WEST);
    expect($after['query']['asOfDay'])->toBe('2026-10-14')->and($after['query']['asOf'])->toBeNull()
        ->and($after['rows'][0]['cells'])->toBe($historical['rows'][0]['cells'])
        ->and($after['rows'][0]['operator']['links'])->toBe([]);
    error(request('GET', str_replace('/items/', '/operator/items/', $href), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
});

test('M8-01 related activity links keep the cutoff when document dates no longer overlap the activity', function (): void {
    $fixture = seed();
    $activity = activity($fixture);
    $receipt = post('/receipts', receipt(A, qty: '2') + ['activityId' => $activity])['eventId'];
    $fixture->sql("UPDATE activity SET ends_on = '2026-10-14' WHERE id = ?", [$activity]);

    $query = OPERATOR + ['placeId' => uid(A), 'from' => '2026-10-15', 'through' => '2026-10-15', 'asOfDay' => '2026-10-15'];
    expect(get('/browse/activities', $query)['rows'])->toBe([]);
    $movement = get('/browse/movements', $query + ['recordId' => $receipt]);
    $href = $movement['rows'][0]['links'][1]['href'];
    expect(criteria($href))->toBe(['asOf' => NOW, 'placeId' => uid(A)]);

    [$status, $body] = \sendRaw('GET', $href, actor: Fixture::ADMIN, headers: clock(LATER) + ['X-Inertia' => 'true']);
    $detail = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props']['data'];
    expect($status)->toBe(200)
        ->and($detail['asOf'])->toBe(NOW)
        ->and($detail['activity']['id'])->toBe($activity);
});
