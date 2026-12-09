<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('M7 saved operator definitions run with their filters and reauthorize explicit scope on replay', function (): void {
    $fixture = seed();
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/receipts', receipt(B, qty: '3'), BASELINE);
    $query = ['profile' => 'operator', 'placeIds' => [uid(A)], 'columns' => ['available'], 'groupBy' => ['baseUnit']];
    $definition = ['name' => 'Synthetic stock view', 'view' => 'stock', 'query' => $query, 'relativePeriod' => null];
    $actor = Fixture::WEST;
    $created = ok(request('POST', '/saved-views', $definition, $actor, key(1780)));
    $url = '/saved-views/'.$created['id'];
    expect($created['version'])->toBe(1)
        ->and($created['query'])->toMatchArray($query)
        ->and(get($url, actor: $actor))->toEqual($created)
        ->and(get('/saved-views', actor: $actor)['rows'])->toEqual([$created]);
    error(request('GET', $url, actor: Fixture::ADMIN), 404, 'NOT_FOUND');
    $run = get($url.'/run', actor: $actor);
    expect($run['query'])->toEqual($created['query'])
        ->and($run['operator']['matchedItemCount'])->toBe('1')
        ->and($run['rows'][0]['cells'])->toBe(['available' => '5']);
    $update = array_replace($definition, ['name' => 'Synthetic updated stock view', 'expectedVersion' => 1]);
    $version = ok(request('PUT', $url, $update, $actor, key(1781)), 200);
    expect($version['version'])->toBe(2)
        ->and(ok(request('PUT', $url, $update, $actor, key(1781)), 200))->toEqual($version);
    error(request('PUT', $url, $update, $actor, key(1782)), 409, 'STALE_VERSION');

    foreach (['cursor' => 'old', 'limit' => 50, 'thumbnail' => 'visible', 'displayDensity' => 'compact'] as $field => $value) {
        $invalid = array_replace($definition, ['query' => $query + [$field => $value]]);
        error(request('POST', '/saved-views', $invalid, $actor, key(1783)), 422, 'INVALID_FIELD', '/query/'.$field);
    }
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read'", [uid($actor)]);
    error(request('GET', $url, actor: $actor), 404, 'NOT_FOUND');
    error(request('GET', $url.'/run', actor: $actor), 404, 'NOT_FOUND');
    error(request('POST', '/saved-views', $definition, $actor, key(1780)), 404, 'NOT_FOUND');
    expect(get('/saved-views', actor: $actor)['rows'])->toBe([]);
});

test('M7 saved operator relative periods open with absolute site dates', function (): void {
    seed();
    $body = ['name' => 'Synthetic recent movements', 'view' => 'movements',
        'query' => ['profile' => 'operator', 'layout' => 'lines', 'placeId' => uid(A)], 'relativePeriod' => ['days' => 2]];
    $created = ok(request('POST', '/saved-views', $body, Fixture::WEST, key(1790)));
    $time = '2026-11-02T05:00:00.000000Z';
    $run = ok(request('GET', '/saved-views/'.$created['id'].'/run', actor: Fixture::WEST, headers: clock($time)), 200);
    expect($created['query']['from'])->toBeNull()
        ->and($run['query'])->toMatchArray(['profile' => 'operator', 'layout' => 'lines',
            'from' => '2026-11-01', 'through' => '2026-11-02', 'asOf' => $time])
        ->and($run['operator']['matchedItemCount'])->toBe('0');
});
