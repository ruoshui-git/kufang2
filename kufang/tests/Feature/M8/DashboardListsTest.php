<?php

namespace Tests\Feature\M8;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\ITEM;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('dashboard full category list pages all tied buckets after the exact dashboard projection', function (): void {
    $fixture = seed();
    $categoryIds = [];
    for ($index = 0; $index < 11; $index++) {
        $category = 9100 + $index;
        $item = 9200 + $index;
        $categoryIds[] = uid($category);
        $fixture->sql('INSERT INTO category (id,label) VALUES (?,?)', [uid($category), 'Synthetic category '.$index]);
        $fixture->sql("INSERT INTO item (id,name,base_unit,tracking,category_id) VALUES (?,?,'m2ea','none',?)",
            [uid($item), 'Synthetic dashboard item '.$index, uid($category)]);
        $fixture->sql('INSERT INTO item_code (code,item_id,canonical) VALUES (?, ?, true)', ['M8-DASH-'.$index, uid($item)]);
        post('/receipts', ['lines' => [line($item, '1') + ['to' => uid(A)]]]);
    }

    sort($categoryIds, SORT_STRING);
    $scope = ['panel' => 'category', 'placeId' => uid(A), 'categoryIds' => implode(',', $categoryIds)];
    $first = get('/operator/dashboard-list', $scope + ['limit' => 10]);
    expect($first['panel'])->toBe('category')
        ->and($first['count'])->toBe('11')
        ->and($first['rows'])->toHaveCount(10)
        ->and($first['nextCursor'])->toBeString()
        ->and(array_column($first['rows'], 'key'))->toBe(array_slice($categoryIds, 0, 10));

    $second = get('/operator/dashboard-list', $scope + ['limit' => 10, 'cursor' => $first['nextCursor']]);
    expect($second['count'])->toBe('11')
        ->and($second['rows'])->toHaveCount(1)
        ->and($second['rows'][0]['key'])->toBe(end($categoryIds))
        ->and($second['nextCursor'])->toBeNull()
        ->and(array_intersect(array_column($first['rows'], 'key'), array_column($second['rows'], 'key')))->toBe([]);
    error(request('GET', path('/operator/dashboard-list', $scope + [
        'limit' => 10, 'cursor' => $first['nextCursor'], 'asOf' => '2026-10-15T17:00:00.000000Z',
    ])), 422, 'INVALID_FIELD', '/cursor');

    $day = $scope + ['asOfDay' => '2026-10-15', 'limit' => 10];
    $historicalFirst = get('/operator/dashboard-list', $day);
    $later = '2026-10-15T18:00:00.000000Z';
    $historicalSecond = get('/operator/dashboard-list', $day + ['cursor' => $historicalFirst['nextCursor']], time: $later);
    expect($historicalFirst['asOf'])->toBe(Fixture::NOW)
        ->and($historicalSecond['asOf'])->toBe(Fixture::NOW)
        ->and($historicalSecond['count'])->toBe('11')
        ->and(array_column($historicalSecond['rows'], 'key'))->toBe([end($categoryIds)])
        ->and($historicalSecond['nextCursor'])->toBeNull();
    error(request('GET', path('/operator/dashboard-list', array_replace($day, [
        'asOfDay' => '2026-10-14', 'cursor' => $historicalFirst['nextCursor'],
    ])), headers: clock($later)), 422, 'INVALID_FIELD', '/cursor');

    $dashboard = get('/dashboard', ['profile' => 'operator', 'placeId' => uid(A), 'categoryIds' => implode(',', $categoryIds)]);
    $categoryDimension = array_column($dashboard['operator']['distribution'], null, 'dimension')['category'];
    parse_str(parse_url($categoryDimension['allHref'], PHP_URL_QUERY) ?? '', $allQuery);
    expect($categoryDimension['count'])->toBe('11')
        ->and($allQuery)->toBe(['panel' => 'category', 'placeId' => uid(A), 'categoryIds' => implode(',', $categoryIds)])
        ->and($categoryDimension['buckets'])->toHaveCount(10)
        ->and($first['rows'])->toBe($categoryDimension['buckets']);
    $emptyDashboard = get('/dashboard', ['profile' => 'operator', 'placeId' => uid(A)]);
    $emptyList = get('/operator/dashboard-list', ['panel' => 'empty', 'placeId' => uid(A)]);
    expect($emptyList['count'])->toBe($emptyDashboard['operator']['emptyPlaces']['count'])
        ->and(array_slice($emptyList['rows'], 0, 10))->toBe($emptyDashboard['operator']['emptyPlaces']['rows']);

    $unfiltered = get('/dashboard', ['profile' => 'operator']);
    foreach ($unfiltered['operator']['distribution'] as $dimension) {
        parse_str(parse_url($dimension['allHref'], PHP_URL_QUERY) ?? '', $allQuery);
        $full = get('/operator/dashboard-list', $allQuery);
        expect($full['count'])->toBe($dimension['count'])
            ->and(array_slice($full['rows'], 0, 10))->toBe($dimension['buckets']);
    }
    parse_str(parse_url($unfiltered['operator']['emptyPlaces']['allHref'], PHP_URL_QUERY) ?? '', $emptyQuery);
    $fullEmpty = get('/operator/dashboard-list', $emptyQuery);
    expect($fullEmpty['count'])->toBe($unfiltered['operator']['emptyPlaces']['count'])
        ->and(array_slice($fullEmpty['rows'], 0, 10))->toBe($unfiltered['operator']['emptyPlaces']['rows']);
});

test('dashboard list permits an empty filtered result and OR filters do not duplicate buckets', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO category (id,label,parent_id) VALUES (?, 'Synthetic assigned', NULL)", [uid(9300)]);
    $fixture->sql("INSERT INTO category (id,label,parent_id) VALUES (?, 'Synthetic child', ?)", [uid(9301), uid(9300)]);
    $fixture->sql("INSERT INTO category (id,label,parent_id) VALUES (?, 'Synthetic empty', NULL)", [uid(9302)]);
    $fixture->sql('UPDATE item SET category_id = ? WHERE id = ?', [uid(9301), uid(ITEM)]);
    post('/receipts', receipt(A, ITEM, '1'));
    $query = ['panel' => 'category', 'placeId' => uid(A), 'categoryIds' => uid(9300).','.uid(9301)];
    $result = get('/operator/dashboard-list', $query);
    expect($result['count'])->toBe('2')
        ->and(array_column($result['rows'], 'key'))->toBe([uid(9300), uid(9301)])
        ->and(array_column($result['rows'], 'itemCount'))->toBe(['1', '1'])
        ->and(array_map(static fn ($row) => $row['quantities'][0]['quantities']['available'], $result['rows']))->toBe(['1', '1']);

    $empty = get('/operator/dashboard-list', ['panel' => 'category', 'placeId' => uid(A), 'categoryIds' => uid(9302)]);
    expect($empty['count'])->toBe('0')->and($empty['rows'])->toBe([])->and($empty['nextCursor'])->toBeNull();
    error(request('GET', path('/operator/dashboard-list', [
        'panel' => 'category', 'placeId' => uid(A), 'categoryIds' => uid(9303),
    ])), 404, 'NOT_FOUND');
    error(request('GET', path('/operator/dashboard-list', [
        'panel' => 'category', 'placeId' => uid(A), 'categoryIds' => uid(9300),
    ]), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
});

test('dashboard list authorizes explicit scope before malformed cursor and binds filters and cutoff', function (): void {
    seed();
    $badCursor = ['panel' => 'place', 'placeId' => uid(A), 'cursor' => 'forged'];
    error(request('GET', path('/operator/dashboard-list', $badCursor), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', path('/operator/dashboard-list', ['panel' => 'place', 'placeId' => uid(B), 'cursor' => 'forged']),
        actor: Fixture::WEST), 404, 'NOT_FOUND');
    $unfiltered = get('/operator/dashboard-list', ['panel' => 'place']);
    expect($unfiltered['panel'])->toBe('place')->and($unfiltered['count'])->toBeString();
    $noReadScope = get('/operator/dashboard-list', ['panel' => 'place'], Fixture::GRANTEE);
    expect($noReadScope['count'])->toBe('0')->and($noReadScope['rows'])->toBe([]);
    error(request('GET', '/operator/dashboard-list?panel=category', actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', path('/operator/dashboard-list', ['panel' => 'invalid', 'placeId' => uid(A)])),
        422, 'INVALID_FIELD', '/panel');
    error(request('GET', path('/operator/dashboard-list', ['panel' => 'place', 'placeId' => uid(B), 'limit' => '0']),
        actor: Fixture::WEST), 422, 'INVALID_FIELD', '/limit');
    error(request('GET', path('/operator/dashboard-list', [
        'panel' => 'place', 'placeId' => uid(B), 'asOf' => Fixture::NOW, 'asOfDay' => '2026-10-15',
    ]), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/asOfDay');

    $historical = get('/operator/dashboard-list', ['panel' => 'place', 'placeId' => uid(A), 'asOfDay' => '2026-10-15', 'limit' => 1]);
    expect($historical['asOf'])->toBe(Fixture::NOW);
    if ($historical['nextCursor'] !== null) {
        error(request('GET', path('/operator/dashboard-list', [
            'panel' => 'place', 'placeId' => uid(A), 'asOfDay' => '2026-10-16', 'cursor' => $historical['nextCursor'],
        ])), 422, 'INVALID_FIELD', '/cursor');
    }

    $historicalDashboard = get('/dashboard', ['profile' => 'operator', 'placeId' => uid(A), 'asOfDay' => '2026-10-15']);
    $placeDimension = array_column($historicalDashboard['operator']['distribution'], null, 'dimension')['place'];
    parse_str(parse_url($placeDimension['allHref'], PHP_URL_QUERY) ?? '', $historicalLink);
    expect($historicalLink)->toMatchArray(['panel' => 'place', 'placeId' => uid(A), 'asOf' => Fixture::NOW])
        ->and($historicalLink)->not->toHaveKey('asOfDay');
    $historicalFull = get('/operator/dashboard-list', $historicalLink, time: '2026-10-16T12:00:00.000000Z');
    expect($historicalFull['asOf'])->toBe(Fixture::NOW)->and($historicalFull['count'])->toBe($placeDimension['count']);
});
