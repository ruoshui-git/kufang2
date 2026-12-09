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
use function Tests\Feature\M4Blackbox\finishWorker;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\privateBytes;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M4Blackbox\startWorker;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('M7 operator export preview and render share one root and the frozen cutoff', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO category (id, label) VALUES (?, 'Synthetic export category')", [uid(798)]);
    $fixture->sql('UPDATE item SET category_id = ? WHERE id = ?', [uid(798), uid(ITEM)]);
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('M7-EXPORT-BARCODE','item',?,'barcode',true)", [uid(ITEM)]);
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/receipts', receipt(B, qty: '3'), BASELINE);
    $query = ['profile' => 'operator', 'itemId' => uid(ITEM), 'placeIds' => [uid(A)], 'categoryIds' => [uid(798)],
        'q' => 'M7-EXPORT-BARCODE', 'searchFields' => ['barcode'],
        'columns' => ['itemCode', 'category', 'locationCount', 'lotCount', 'placeCodePath', 'available']];
    $flat = array_map(static fn ($value) => is_array($value) ? implode(',', $value) : $value, $query);
    $preview = get('/exports/preview', ['view' => 'stock'] + $flat);
    expect($preview['query']['placeId'])->toBe(uid(A))
        ->and($preview['query'])->not->toHaveKey('placeIds')
        ->and($preview['scopeNarrower'])->toBeFalse()
        ->and($preview['formatLimits'])->toBe(['xlsx' => 5000, 'csv' => 50000, 'pdf' => 250])
        ->and($preview['rows'][0]['cells'])->toMatchArray([
            'category' => 'Synthetic export category', 'locationCount' => '1', 'lotCount' => null, 'placeCodePath' => 'P210/P211', 'available' => '5',
        ]);
    $queued = post('/exports', ['view' => 'stock', 'format' => 'csv', 'query' => (object) $query,
        'paper' => null, 'archive' => null], status: 202);
    [$status, $body] = \sendRaw('GET', '/exports', actor: Fixture::ADMIN, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(200);
    $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect($page['component'])->toBe('ExportList')
        ->and($page['props']['data']['rows'][0]['presentation'])->toBe([
            'createdAt' => Fixture::NOW, 'view' => 'stock', 'scopeLabel' => 'M2 place 211 · P210/P211', 'format' => 'csv',
        ]);
    expect(array_key_exists('presentation', get('/exports')['rows'][0]))->toBeFalse();
    $jobPath = '/exports/'.$queued['id'];
    post('/transfers', ['lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]], Fixture::LATER);
    $outboxId = (string) $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$queued['id']])[0]['outbox_id'];
    [$worker, $log] = startWorker(Fixture::LATER, jobId: $outboxId);
    finishWorker($worker, $log);
    $job = get($jobPath, time: Fixture::LATER);
    $previewQuantities = $preview['totals']['byUnit'][0]['quantities'];
    $jobQuantities = $job['totals']['byUnit'][0]['quantities'];
    ksort($previewQuantities);
    ksort($jobQuantities);
    expect($job['status'])->toBe('ready')
        ->and($job['manifest']['asOf'])->toBe($preview['asOf'])
        ->and(array_column($job['totals']['byUnit'], 'baseUnit'))->toBe(['m2ea'])
        ->and($jobQuantities)->toBe($previewQuantities);
    expect(privateBytes($jobPath.'/download', time: Fixture::LATER))->toContain('Synthetic export category');

    $multiple = array_replace($query, ['placeIds' => [uid(A), uid(B)]]);
    error(request('GET', path('/exports/preview', ['view' => 'stock'] + array_replace($flat, ['placeIds' => uid(A).','.uid(B)]))),
        422, 'INVALID_FIELD', '/placeIds');
    error(request('POST', '/exports', ['view' => 'stock', 'format' => 'csv', 'query' => (object) $multiple,
        'paper' => null, 'archive' => null]), 422, 'INVALID_FIELD', '/query/placeIds');
    error(request('GET', path('/exports/preview', ['view' => 'stock'] + array_replace($flat, ['placeIds' => uid(B)])), actor: Fixture::WEST),
        404, 'NOT_FOUND');
    error(request('GET', path('/exports/preview', ['view' => 'stock'] + array_replace($flat, ['placeIds' => uid(B)])), actor: Fixture::EAST),
        403, 'FORBIDDEN');

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::ADMIN)]);
    error(request('GET', $jobPath.'/download', headers: ['X-P3A-Clock' => Fixture::LATER]), 404, 'NOT_FOUND');
    [$status, $body] = \sendRaw('GET', '/exports', actor: Fixture::ADMIN, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(200)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props']['data']['rows'])->toBe([]);
});

test('M7 operator export preserves a readable prefix when a category is withheld', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO category (id, label) VALUES (?, 'Synthetic withheld category')", [uid(797)]);
    $fixture->sql('UPDATE item SET category_id = ? WHERE id = ?', [uid(797), uid(ITEM)]);
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    $query = ['profile' => 'operator', 'placeId' => uid(A),
        'columns' => ['baseUnit', 'category', 'available'], 'groupBy' => ['baseUnit', 'category']];
    $queued = post('/exports', ['view' => 'stock', 'format' => 'csv', 'query' => (object) $query,
        'paper' => null, 'archive' => null], actor: Fixture::WEST, status: 202);
    $jobPath = '/exports/'.$queued['id'];
    $outboxId = (string) $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$queued['id']])[0]['outbox_id'];
    [$worker, $log] = startWorker(Fixture::NOW, jobId: $outboxId);
    finishWorker($worker, $log);
    $job = get($jobPath, actor: Fixture::WEST);
    expect($job['status'])->toBe('ready')->and($job['totals']['rowCount'])->toBe('1');

    $csv = privateBytes($jobPath.'/summary', Fixture::WEST);
    expect($csv)->toContain('分组小计', 'm2ea');
    expect(str_contains($csv, '未指定'))->toBeFalse();
    expect(str_contains($csv, 'Synthetic withheld category'))->toBeFalse();
});
