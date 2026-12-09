<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\privateBytes;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M4Blackbox\workUntil;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('M7 operator export preview and render share one root and the frozen cutoff', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/receipts', receipt(B, qty: '3'), BASELINE);
    $query = ['profile' => 'operator', 'itemId' => uid(ITEM), 'placeIds' => [uid(A)],
        'columns' => ['itemCode', 'locationCount', 'lotCount', 'placeCodePath', 'available']];
    $flat = array_map(static fn ($value) => is_array($value) ? implode(',', $value) : $value, $query);
    $preview = get('/exports/preview', ['view' => 'stock'] + $flat);
    expect($preview['query']['placeId'])->toBe(uid(A))
        ->and($preview['query'])->not->toHaveKey('placeIds')
        ->and($preview['scopeNarrower'])->toBeFalse()
        ->and($preview['formatLimits'])->toBe(['xlsx' => 5000, 'csv' => 50000, 'pdf' => 250])
        ->and($preview['rows'][0]['cells'])->toMatchArray([
            'locationCount' => '1', 'lotCount' => null, 'placeCodePath' => 'P210/P211', 'available' => '5',
        ]);
    $queued = post('/exports', ['view' => 'stock', 'format' => 'csv', 'query' => (object) $query,
        'paper' => null, 'archive' => null], status: 202);
    $jobPath = '/exports/'.$queued['id'];
    post('/transfers', ['lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]], Fixture::LATER);
    $job = workUntil(fn () => get($jobPath), fn (array $job) => in_array($job['status'], ['ready', 'failed'], true));
    expect($job['status'])->toBe('ready')
        ->and($job['manifest']['asOf'])->toBe($preview['asOf'])
        ->and($job['totals']['byUnit'])->toBe($preview['totals']['byUnit']);

    $multiple = array_replace($query, ['placeIds' => [uid(A), uid(B)]]);
    error(request('GET', path('/exports/preview', ['view' => 'stock'] + array_replace($flat, ['placeIds' => uid(A).','.uid(B)]))),
        422, 'INVALID_FIELD', '/placeIds');
    error(request('POST', '/exports', ['view' => 'stock', 'format' => 'csv', 'query' => (object) $multiple,
        'paper' => null, 'archive' => null]), 422, 'INVALID_FIELD', '/query/placeIds');
    error(request('GET', path('/exports/preview', ['view' => 'stock'] + array_replace($flat, ['placeIds' => uid(B)])), actor: Fixture::WEST),
        404, 'NOT_FOUND');
    error(request('GET', path('/exports/preview', ['view' => 'stock'] + $flat), actor: Fixture::WEST), 403, 'FORBIDDEN');
});

test('M7 operator export preserves a readable prefix when a category is withheld', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::WEST, ['report'], Fixture::WEST_TEMPLE);
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    $query = ['profile' => 'operator', 'placeId' => uid(A),
        'columns' => ['baseUnit', 'category', 'available'], 'groupBy' => ['baseUnit', 'category']];
    $queued = post('/exports', ['view' => 'stock', 'format' => 'csv', 'query' => (object) $query,
        'paper' => null, 'archive' => null], actor: Fixture::WEST, status: 202);
    $jobPath = '/exports/'.$queued['id'];
    $job = workUntil(fn () => get($jobPath, actor: Fixture::WEST), fn (array $job) => in_array($job['status'], ['ready', 'failed'], true));
    expect($job['status'])->toBe('ready')->and($job['totals']['rowCount'])->toBe('1');

    $csv = privateBytes($jobPath.'/summary', Fixture::WEST);
    expect($csv)->toContain('分组小计', 'm2ea')->not->toContain('未指定');
});
