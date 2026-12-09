<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LOT_ITEM;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\finishWorker;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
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

/** @param array<string, mixed> $query */
function readyOperatorCsv(Fixture $fixture, string $view, array $query, int $actor = Fixture::ADMIN): string
{
    $queued = post('/exports', ['view' => $view, 'format' => 'csv', 'query' => (object) (['profile' => 'operator'] + $query),
        'paper' => null, 'archive' => null], actor: $actor, status: 202);
    $path = '/exports/'.$queued['id'];
    $outboxId = (string) $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$queued['id']])[0]['outbox_id'];
    [$worker, $log] = startWorker(Fixture::NOW, jobId: $outboxId);
    finishWorker($worker, $log);
    expect(get($path, actor: $actor)['status'])->toBe('ready');

    return $path;
}

test('M7IR-01 operator exports recheck ancestor read used by :dataset with leaf grants intact', function (string $use): void {
    $fixture = seed();
    // Only the shelf requires report authority. Both ancestors are readable at admission.
    grants(Fixture::WEST, [Fixture::WEST_TEMPLE => ['read'], Fixture::SHELF => ['read', 'report']]);
    $event = post('/receipts', receipt(Fixture::SHELF), BASELINE)['eventId'];
    [$query, $file, $text] = match ($use) {
        'endpoint cell' => [['columns' => ['destinationPlace']], '/download', 'P210/P211/P212'],
        'group heading' => [['layout' => 'lines', 'columns' => ['destinationPlace'], 'groupBy' => ['destinationPlace']], '/summary', 'P210/P211/P212'],
        'place match' => [['q' => 'P210/P211', 'searchFields' => ['place'], 'columns' => ['recordId']], '/download', '"'.$event.'"'],
        default => throw new \InvalidArgumentException($use),
    };
    $job = readyOperatorCsv($fixture, 'movements', ['placeId' => uid(Fixture::SHELF)] + $query, Fixture::WEST);
    expect(privateBytes($job.$file, Fixture::WEST))->toContain($text);
    $plain = readyOperatorCsv($fixture, 'movements', ['placeId' => uid(Fixture::SHELF), 'columns' => ['recordId']], Fixture::WEST);

    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Fixture::WEST), uid(A)]);
    expect(get('/places/'.uid(Fixture::SHELF), actor: Fixture::WEST)['id'])->toBe(uid(Fixture::SHELF));
    expect(privateBytes($plain.'/download', Fixture::WEST))->toContain('"'.$event.'"');
    [$status, $body] = \sendRaw('GET', '/api/v1'.$job.$file, actor: Fixture::WEST, headers: clock());
    expect($status)->toBe(404)
        ->and(json_decode($body, true))->toBe(['error' => ['code' => 'NOT_FOUND', 'field' => null]]);
})->with(['endpoint cell', 'group heading', 'place match']);

test('M7IR-02 an item barcode match requires catalog read even in a record-only export', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('M7-IR-ITEM','item',?,'barcode',true)", [uid(ITEM)]);
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('M7-IR-PLACE','place',?,'barcode',true)", [uid(A)]);
    $event = post('/receipts', receipt(A), BASELINE)['eventId'];
    $query = ['placeId' => uid(A), 'searchFields' => ['barcode'], 'columns' => ['recordId']];
    $job = readyOperatorCsv($fixture, 'movements', $query + ['q' => 'M7-IR-ITEM'], Fixture::WEST);
    $placeJob = readyOperatorCsv($fixture, 'movements', $query + ['q' => 'M7-IR-PLACE'], Fixture::WEST);
    expect(privateBytes($job.'/download', Fixture::WEST))->toContain('"'.$event.'"');
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    expect(privateBytes($placeJob.'/download', Fixture::WEST))->toContain('"'.$event.'"');
    [$status, $body] = \sendRaw('GET', '/api/v1'.$job.'/download', actor: Fixture::WEST, headers: clock());
    expect($status)->toBe(404)
        ->and(json_decode($body, true))->toBe(['error' => ['code' => 'NOT_FOUND', 'field' => null]]);
});

test('M7IR-01 and M7IR-02 hide pre-release ready artifacts without evidence for :dataset', function (string $use): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('M7-IR-RETAINED','item',?,'barcode',true)", [uid(ITEM)]);
    $event = post('/receipts', receipt(A), BASELINE)['eventId'];
    $plainQuery = ['placeId' => uid(A), 'columns' => ['recordId']];
    [$query, $text] = match ($use) {
        'path projection' => [array_replace($plainQuery, ['columns' => ['destinationPlace']]), 'P210/P211'],
        'barcode match' => [$plainQuery + ['q' => 'M7-IR-RETAINED', 'searchFields' => ['barcode']], '"'.$event.'"'],
        default => throw new \InvalidArgumentException($use),
    };
    $affected = readyOperatorCsv($fixture, 'movements', $query);
    $plain = readyOperatorCsv($fixture, 'movements', $plainQuery);
    expect(privateBytes($affected.'/download'))->toContain($text);

    // Insert pre-fix snapshots as fixture rows through the immutable publication schema.
    $fixture->sql(<<<'SQL'
        WITH prior AS (DELETE FROM m4_export_job WHERE id IN (?, ?) RETURNING *)
        INSERT INTO m4_export_job
        SELECT (jsonb_populate_record(NULL::m4_export_job, to_jsonb(prior) || jsonb_build_object(
            'admission', admission - ARRAY['operatorFacts', 'readPlaces', 'catalogRead'],
            'published_dependencies', published_dependencies - ARRAY['operatorFacts', 'readPlaces', 'catalogRead']
        ))).* FROM prior
        SQL, [basename($affected), basename($plain)]);
    expect(privateBytes($plain.'/download'))->toContain('"'.$event.'"');
    [$status, $body] = \sendRaw('GET', '/api/v1'.$affected.'/download', actor: Fixture::ADMIN, headers: clock());
    expect($status)->toBe(404)
        ->and(json_decode($body, true))->toBe(['error' => ['code' => 'NOT_FOUND', 'field' => null]]);
    error(request('GET', $affected, headers: clock()), 404, 'NOT_FOUND');
    expect(array_column(get('/exports')['rows'], 'id'))->toBe([basename($plain)]);
})->with(['path projection', 'barcode match']);

test('M7IR-07 marked export preview rejects repeated decoded query keys', function (): void {
    seed();
    $query = '?view=stock&placeId='.uid(A).'&place%49d='.uid(B);
    ok(request('GET', '/exports/preview'.$query, headers: clock()), 200);
    error(request('GET', '/exports/preview'.$query.'&profile=operator', headers: clock()), 422, 'INVALID_FIELD', '/placeId');
});

test('M7IR-07 operator export queue reports the nested cutoff pointer', function (): void {
    seed();
    $time = ['asOf' => Fixture::LATER];
    error(request('POST', '/exports', ['view' => 'stock', 'format' => 'csv', 'query' => (object) (['profile' => 'operator'] + $time),
        'paper' => null, 'archive' => null], headers: clock()), 422, 'INVALID_TIME', '/query/asOf');
});

test('M7IR-08 operator export preview detects a whole-document fence with the same selected leaves', function (): void {
    seed();
    grants(Fixture::WEST, [0 => ['read'], A => ['report']]);
    post('/receipts', receipt(A, qty: '3'), BASELINE);
    $event = post('/transfers', ['lines' => [line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]])['eventId'];
    $query = ['profile' => 'operator', 'placeId' => uid(A), 'kind' => 'transfer', 'columns' => 'recordId'];
    $screen = get('/browse/movements', $query, Fixture::WEST);
    expect($screen['rows'][0]['cells']['recordId'])->toBe($event);
    $preview = get('/exports/preview', ['view' => 'movements'] + $query, Fixture::WEST);
    expect($preview['rows'])->toBe([])->and($preview['scopeNarrower'])->toBeTrue();
    $empty = get('/exports/preview', ['view' => 'movements'] + $query + ['q' => 'no matching item'], Fixture::WEST);
    expect($empty['scopeNarrower'])->toBeFalse();
    expect(get('/exports/preview', ['view' => 'movements'] + $query)['scopeNarrower'])->toBeFalse();
});

test('M7IR-09 expiry export defaults to the date bounds instead of the display-only field', function (): void {
    $fixture = seed();
    post('/lots', lot(796, '2026-10-01', '2026-10-31', 'month'), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '2', [allocation('2', 796)]), BASELINE);
    $preview = get('/exports/preview', ['view' => 'expiry', 'profile' => 'operator', 'placeId' => uid(A)]);
    expect($preview['query']['columns'])->toContain('first', 'last');
    expect($preview['query']['columns'])->not->toContain('remainingDays');
    expect($preview['rows'][0]['cells'])->toMatchArray(['first' => '2026-10-01', 'last' => '2026-10-31']);
    $job = readyOperatorCsv($fixture, 'expiry', ['placeId' => uid(A)]);
    $csv = privateBytes($job.'/download');
    expect($csv)->toContain('"2026-10-01","2026-10-31"');
    expect($csv)->not->toContain('剩余天数');
});

test('M7IR-09 expiry export rejects an explicit display-only field at :dataset', function (string $method): void {
    seed();
    $columns = ['first', 'remainingDays', 'last'];
    $query = ['profile' => 'operator', 'columns' => $columns];
    $response = $method === 'GET'
        ? request('GET', path('/exports/preview', ['view' => 'expiry', 'columns' => implode(',', $columns), 'profile' => 'operator']), headers: clock())
        : request('POST', '/exports', ['view' => 'expiry', 'format' => 'csv', 'query' => (object) $query, 'paper' => null, 'archive' => null], headers: clock());
    error($response, 422, 'INVALID_FIELD', $method === 'GET' ? '/columns/1' : '/query/columns/1');
})->with(['GET', 'POST']);
