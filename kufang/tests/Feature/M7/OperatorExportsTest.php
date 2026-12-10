<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LOT_ITEM;

use App\Domain\Access\Access;
use App\Domain\Exports\ExportDependencies;
use App\Domain\Exports\ExportQuery;
use App\Domain\Shared\Store;
use Illuminate\Support\Str;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\countAt;
use function Tests\Feature\M4Blackbox\finishWorker;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\observation;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\privateBytes;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M4Blackbox\startWorker;

require_once __DIR__.'/../M4Blackbox/Support.php';

uses(ProjectionTestCase::class);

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
    return readyExport($fixture, $view, ['profile' => 'operator'] + $query, $actor);
}

/** @param array<string, mixed> $query */
function readyExport(Fixture $fixture, string $view, array $query, int $actor, string $format = 'csv'): string
{
    $queued = post('/exports', ['view' => $view, 'format' => $format, 'query' => (object) $query,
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
            'admission', admission - ARRAY['searchFacts', 'barcodeTarget', 'readPlaces', 'searchRequirements'] - ?::text[],
            'published_dependencies', published_dependencies - ARRAY['searchFacts', 'barcodeTarget', 'readPlaces', 'searchRequirements'] - ?::text[]
        ))).* FROM prior
        SQL, [basename($affected), basename($plain), $use === 'path projection' ? '{operatorFacts}' : '{}',
        $use === 'path projection' ? '{operatorFacts}' : '{}']);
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

test('M7IR-R01 location search retains the exact matching path in the :dataset profile', function (string $profile): void {
    $fixture = seed();
    grants(Fixture::WEST, [Fixture::WEST_TEMPLE => ['read'], A => ['read'], Fixture::SHELF => ['read', 'report']]);
    post('/receipts', receipt(Fixture::SHELF), BASELINE);
    $query = ['placeId' => uid(Fixture::SHELF), 'columns' => ['itemCode']];
    if ($profile === 'operator') {
        $query['profile'] = $profile;
    }
    $path = readyExport($fixture, 'locations', $query + ['q' => 'p210/p211'], Fixture::WEST);
    $parent = readyExport($fixture, 'locations', $query + ['q' => 'p211'], Fixture::WEST);
    $leaf = readyExport($fixture, 'locations', $query + ['q' => 'p212'], Fixture::WEST);
    $before = privateBytes($path.'/download', Fixture::WEST);
    expect($before)->toContain('M2-ITEM-'.ITEM)->toBe(privateBytes($leaf.'/download', Fixture::WEST));

    $fixture->sql("UPDATE capability SET mode = 'deny' WHERE account_id = ? AND name = 'read' AND place_id = ?",
        [uid(Fixture::WEST), uid(Fixture::WEST_TEMPLE)]);
    expect(privateBytes($parent.'/download', Fixture::WEST))->toBe($before);
    error(request('GET', $path.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');

    $fixture->sql("UPDATE capability SET mode = 'deny' WHERE account_id = ? AND name = 'read' AND place_id = ?",
        [uid(Fixture::WEST), uid(A)]);
    expect(privateBytes($leaf.'/download', Fixture::WEST))->toBe($before);
    error(request('GET', $parent.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
})->with(['unmarked', 'operator']);

function exportActivity(Fixture $fixture, int $key, int ...$places): string
{
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    post('/activities/types', ['id' => uid($key), 'label' => 'Synthetic export type '.$key, 'position' => 0, 'active' => true]);
    $id = uid($key + 1);
    post('/activities', ['id' => $id, 'label' => 'Synthetic export activity '.$key, 'typeId' => uid($key),
        'startsOn' => null, 'endsOn' => null, 'archived' => false, 'placeIds' => array_map(uid(...), $places)]);

    return $id;
}

test('M7IR-R02 movement search ignores paths that belong only to activity scope', function (): void {
    $fixture = seed();
    grants(Fixture::WEST, [Fixture::WEST_TEMPLE => ['read'], Fixture::SHELF => ['read', 'report'], B => ['read', 'report']]);
    $activity = exportActivity($fixture, 780, B, Fixture::SHELF);
    // The event ID also appears in A's code, which is an ancestor of the activity's shelf only.
    $fixture->sql("SELECT setval(pg_get_serial_sequence('event', 'id'), ?, false)", [A]);
    $event = post('/receipts', receipt(B) + ['activityId' => $activity], BASELINE)['eventId'];
    $fixture->sql('DELETE FROM activity_place WHERE activity_id = ? AND place_id = ?', [$activity, uid(B)]);
    $path = readyOperatorCsv($fixture, 'movements', ['placeId' => uid(B), 'recordId' => $event, 'columns' => ['recordId'],
        'q' => $event, 'searchFields' => ['record', 'place']], Fixture::WEST);
    $before = privateBytes($path.'/download', Fixture::WEST);
    expect($before)->toContain('"'.$event.'"');

    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Fixture::WEST), uid(A)]);
    expect(privateBytes($path.'/download', Fixture::WEST))->toBe($before);
});

test('M7IR-R02 a group-only :dataset heading retains its ancestor read dependencies', function (string $format): void {
    $fixture = seed();
    grants(Fixture::WEST, [Fixture::WEST_TEMPLE => ['read'], Fixture::SHELF => ['read', 'report']]);
    post('/receipts', receipt(Fixture::SHELF), BASELINE);
    $path = readyExport($fixture, 'movements', ['profile' => 'operator', 'placeId' => uid(Fixture::SHELF),
        'layout' => 'lines', 'columns' => ['recordId'], 'groupBy' => ['destinationPlace']], Fixture::WEST, $format);
    $bytes = privateBytes($path.'/download', Fixture::WEST);
    $published = $fixture->sql('SELECT published_dependencies FROM m4_export_job WHERE id = ?', [basename($path)])[0];
    expect(json_decode($published['published_dependencies'], true, flags: JSON_THROW_ON_ERROR)['readPlaces'])
        ->toBe([uid(Fixture::WEST_TEMPLE), uid(A)]);
    if ($format === 'xlsx') {
        $file = tempnam(sys_get_temp_dir(), 'm7-group-');
        expect($file)->not->toBeFalse();
        try {
            file_put_contents($file, $bytes);
            $book = new \ZipArchive;
            expect($book->open($file))->toBeTrue();
            expect($book->getFromName('xl/sharedStrings.xml'))->toContain('P210/P211/P212');
            $book->close();
        } finally {
            unlink($file);
        }
    } else {
        expect($bytes)->toStartWith('%PDF-');
    }

    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Fixture::WEST), uid(A)]);
    error(request('GET', $path.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
})->with(['xlsx', 'pdf']);

test('M7IR-R03 and S01 movement :dataset matches require current lot visibility', function (array $filter): void {
    $fixture = seed();
    post('/lots', lot(782, null, null, 'unknown'), BASELINE);
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('M7-IR-LOT','lot',?,'barcode',true)", [uid(782)]);
    $event = post('/receipts', receipt(A, LOT_ITEM, '1', [allocation('1', 782)]), BASELINE)['eventId'];
    $query = ['placeId' => uid(A), 'recordId' => $event, 'columns' => ['recordId']];
    $path = readyOperatorCsv($fixture, 'movements', $query + $filter, Fixture::WEST);
    $plain = readyOperatorCsv($fixture, 'movements', $query, Fixture::WEST);
    $before = privateBytes($path.'/download', Fixture::WEST);
    expect($before)->toContain('"'.$event.'"');

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    expect(privateBytes($path.'/download', Fixture::WEST))->toBe($before);
    post('/transfers', ['lines' => [line(LOT_ITEM, '1', [allocation('1', 782)]) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]]);
    expect(privateBytes($plain.'/download', Fixture::WEST))->toBe($before);
    error(request('GET', $path.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
})->with([
    'lot barcode' => [['q' => 'M7-IR-LOT', 'searchFields' => ['barcode']]],
    'lot code' => [['q' => lot(782, null, null, 'unknown')['code'], 'searchFields' => ['lot']]],
]);

test('M7IR-S02 and M7IR4-02 an item match preserves a record export when its matching :dataset becomes hidden', function (string $field): void {
    $fixture = seed();
    $lot = lot(800, null, null, 'unknown');
    post('/lots', $lot, BASELINE);
    $code = $field === 'barcode' ? 'M7-IR-DUAL-MATCH' : $lot['code'];
    $fixture->sql('UPDATE item SET name = ? WHERE id = ?', ['Synthetic '.$code, uid(LOT_ITEM)]);
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES (?,'lot',?,'barcode',true)", [$code, uid(800)]);
    $trace = [allocation('1', 800)];
    $event = post('/receipts', receipt(A, LOT_ITEM, '1', $trace), BASELINE)['eventId'];
    $query = ['placeId' => uid(A), 'recordId' => $event, 'q' => $code, 'searchFields' => ['item', $field]];
    $record = readyOperatorCsv($fixture, 'movements', $query + ['columns' => ['recordId']], Fixture::WEST);
    $lotDetail = readyOperatorCsv($fixture, 'movements', $query + ['layout' => 'lines', 'columns' => ['recordId', 'lot']], Fixture::WEST);
    $before = privateBytes($record.'/download', Fixture::WEST);
    expect($before)->toContain('"'.$event.'"');
    expect(privateBytes($lotDetail.'/download', Fixture::WEST))->toContain($lot['code']);

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    post('/transfers', ['lines' => [line(LOT_ITEM, '1', $trace) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]]);
    expect(privateBytes($record.'/download', Fixture::WEST))->toBe($before);
    error(request('GET', $lotDetail.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Fixture::WEST), uid(A)]);
    error(request('GET', $record.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
})->with(['barcode', 'lot']);

/** @param list<string> $fields */
function removePublishedExportEvidence(Fixture $fixture, string $id, array $fields, bool $legacy = false): void
{
    $keys = '{'.implode(',', $fields).'}';
    $fixture->sql(<<<'SQL'
        WITH prior AS (DELETE FROM m4_export_job WHERE id = ? RETURNING *)
        INSERT INTO m4_export_job
        SELECT (jsonb_populate_record(NULL::m4_export_job, to_jsonb(prior) || jsonb_build_object(
            'published_dependencies', published_dependencies - ?::text[],
            'admission', admission - ?::text[]
        ))).* FROM prior
        SQL, [$id, $keys, $legacy ? $keys : '{}']);
}

function expectMissingOperatorExport(string $path): void
{
    error(request('GET', $path, actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
    error(request('GET', $path.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
    expect(array_column(get('/exports', actor: Fixture::WEST)['rows'], 'id'))->not->toContain(basename($path));
}

test('M7BL-01 projected lots gated by current visibility require projection evidence in :dataset', function (string $view): void {
    $fixture = seed();
    $lot = lot(803, null, null, 'unknown');
    post('/lots', $lot, BASELINE);
    $trace = [allocation('1', 803)];
    $event = post('/receipts', receipt(A, LOT_ITEM, '1', $trace), BASELINE)['eventId'];
    $untracked = post('/receipts', receipt(A), BASELINE)['eventId'];
    $query = ['placeId' => uid(A)] + ($view === 'movements'
        ? ['profile' => 'operator', 'layout' => 'lines', 'columns' => ['recordId', 'lot']]
        : ['asOf' => BASELINE, 'lotDetail' => true, 'columns' => ['itemCode', 'lot']]);
    $tracked = $view === 'movements' ? ['recordId' => $event] : ['itemId' => uid(LOT_ITEM)];
    $plain = $view === 'movements' ? ['recordId' => $untracked] : ['itemId' => uid(ITEM)];
    $legacy = readyExport($fixture, $view, $query + $tracked, Fixture::WEST);
    $fresh = readyExport($fixture, $view, $query + $tracked, Fixture::WEST);
    $empty = readyExport($fixture, $view, $query + $plain, Fixture::WEST);
    expect(privateBytes($legacy.'/download', Fixture::WEST))->toContain($lot['code']);
    expect(privateBytes($fresh.'/download', Fixture::WEST))->toContain($lot['code']);
    removePublishedExportEvidence($fixture, basename($legacy), ['traceProjection', 'traceTargets'], legacy: true);

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    post('/transfers', ['lines' => [line(LOT_ITEM, '1', $trace) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]]);
    expectMissingOperatorExport($legacy);
    expectMissingOperatorExport($fresh);
    expect(privateBytes($empty.'/download', Fixture::WEST))->toContain($view === 'movements' ? '"'.$untracked.'"' : 'M2-ITEM-'.ITEM);
    $published = $fixture->sql('SELECT published_dependencies FROM m4_export_job WHERE id = ?', [basename($empty)])[0];
    expect(json_decode($published['published_dependencies'], true, flags: JSON_THROW_ON_ERROR)['traceProjection'])
        ->toBe(['lots' => [], 'units' => []]);
})->with(['operator movement lines' => 'movements', 'native lot stock' => 'stock']);

test('M7BL2-01 native :dataset exports retain lot evidence under whole-record visibility', function (string $view): void {
    $fixture = seed();
    $lot = lot(805, null, null, 'unknown');
    post('/lots', $lot, BASELINE);
    $trace = [allocation('1', 805)];
    $event = post('/receipts', receipt(A, LOT_ITEM, '1', $trace), BASELINE)['eventId'];
    if ($view === 'loans') {
        $event = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
            line(LOT_ITEM, '1', $trace) + ['from' => uid(A), 'loanAllocationIds' => [uid(806)]],
        ]], BASELINE)['eventId'];
        post('/settlements', ['lines' => [[
            'loanAllocationId' => uid(806), 'memberId' => uid(Fixture::MEMBER), 'lotId' => uid(805), 'unitId' => null,
            'qty' => '1', 'outcome' => 'returned', 'to' => uid(A),
        ]]], BASELINE);
    }
    $query = ['placeId' => uid(A), 'recordId' => $event, 'layout' => 'lines', 'columns' => ['recordId', 'lot']]
        + ($view === 'loans' ? ['state' => 'all'] : []);
    $before = readyExport($fixture, $view, $query, Fixture::WEST);
    $bytes = privateBytes($before.'/download', Fixture::WEST);
    expect($bytes)->toContain($lot['code']);
    // Recreate the overly broad projection evidence from the previous implementation.
    $traceEvidence = json_encode(['traceProjection' => ['lots' => [uid(805)], 'units' => []]], JSON_THROW_ON_ERROR);
    $fixture->sql(<<<'SQL'
        WITH prior AS (DELETE FROM m4_export_job WHERE id = ? RETURNING *)
        INSERT INTO m4_export_job
        SELECT (jsonb_populate_record(NULL::m4_export_job, to_jsonb(prior) || jsonb_build_object(
            'published_dependencies', published_dependencies || ?::jsonb,
            'admission', admission || ?::jsonb
        ))).* FROM prior
        SQL, [basename($before), $traceEvidence, $traceEvidence]);
    $job = post('/exports', ['view' => $view, 'format' => 'csv', 'query' => (object) $query,
        'paper' => null, 'archive' => null], actor: Fixture::WEST, status: 202);
    $queued = '/exports/'.$job['id'];
    $outbox = $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$job['id']])[0]['outbox_id'];

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    post('/transfers', ['lines' => [line(LOT_ITEM, '1', $trace) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]]);
    $previewQuery = ['view' => $view, 'columns' => 'recordId,lot'] + $query;
    expect(get('/exports/preview', $previewQuery, Fixture::WEST)['rows'][0]['cells']['lot'])->toBe($lot['code']);
    expect(get('/exports/preview', ['profile' => 'operator'] + $previewQuery, Fixture::WEST)['rows'][0]['cells']['lot'])->toBeNull();
    [$worker, $log] = startWorker(Fixture::NOW, jobId: (string) $outbox);
    finishWorker($worker, $log);
    expect(get($queued, actor: Fixture::WEST)['status'])->toBe('ready');
    expect(privateBytes($queued.'/download', Fixture::WEST))->toBe($bytes);
    $after = readyExport($fixture, $view, $query, Fixture::WEST);
    expect(privateBytes($after.'/download', Fixture::WEST))->toBe($bytes);
    expect(privateBytes($before.'/download', Fixture::WEST))->toBe($bytes);
    $saved = $fixture->sql('SELECT published_dependencies FROM m4_export_job WHERE id = ?', [basename($after)])[0];
    $published = json_decode($saved['published_dependencies'], true, flags: JSON_THROW_ON_ERROR);
    expect($published['events'])->toBe([$event]);
    expect($published)->not->toHaveKey('traceProjection');

    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Fixture::WEST), uid(A)]);
    expectMissingOperatorExport($after);
})->with(['movements', 'loans']);

test('M7BL-02 native location searches require published read places for :dataset', function (string $search, array $places): void {
    $fixture = seed();
    grants(Fixture::WEST, [Fixture::WEST_TEMPLE => ['read'], A => ['read'], Fixture::SHELF => ['read', 'report']]);
    post('/receipts', receipt(Fixture::SHELF), BASELINE);
    $path = readyExport($fixture, 'locations', ['placeId' => uid(Fixture::SHELF), 'columns' => ['itemCode'], 'q' => $search], Fixture::WEST);
    expect(privateBytes($path.'/download', Fixture::WEST))->toContain('M2-ITEM-'.ITEM);
    $saved = $fixture->sql('SELECT published_dependencies FROM m4_export_job WHERE id = ?', [basename($path)])[0];

    removePublishedExportEvidence($fixture, basename($path), ['readPlaces']);
    expectMissingOperatorExport($path);
    $published = json_decode($saved['published_dependencies'], true, flags: JSON_THROW_ON_ERROR);
    expect($published['readPlaces'])->toBe($places);
    if ($places === []) {
        // Legacy direct-code matches used searchFacts with no readPlaces list.
        removePublishedExportEvidence($fixture, basename($path), ['readPlacesTracked'], legacy: true);
        expect(privateBytes($path.'/download', Fixture::WEST))->toContain('M2-ITEM-'.ITEM);
    }
})->with([
    'an ancestor path' => ['p210/p211', [uid(Fixture::WEST_TEMPLE), uid(A)]],
    'a direct leaf code' => ['p212', []],
]);

test('M7BL-02 a tracked search with no admission matches requires published search requirements', function (): void {
    $fixture = seed();
    post('/lots', lot(804, null, null, 'unknown'), BASELINE);
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('M7BL-BARCODE','lot',?,'barcode',true)", [uid(804)]);
    $query = ['profile' => 'operator', 'placeId' => uid(A), 'columns' => ['recordId'], 'q' => 'M7BL-BARCODE',
        'searchFields' => ['barcode', 'lot']];
    $queued = post('/exports', ['view' => 'movements', 'format' => 'csv', 'query' => (object) $query,
        'paper' => null, 'archive' => null], actor: Fixture::WEST, status: 202);
    $job = $fixture->sql('SELECT outbox_id, admission FROM m4_export_job WHERE id = ?', [$queued['id']])[0];
    expect(json_decode($job['admission'], true, flags: JSON_THROW_ON_ERROR)['events'])->toBe([]);

    $trace = [allocation('1', 804)];
    $event = post('/receipts', receipt(A, LOT_ITEM, '1', $trace), BASELINE)['eventId'];
    [$process, $log] = startWorker(Fixture::NOW, jobId: (string) $job['outbox_id']);
    finishWorker($process, $log);
    $path = '/exports/'.$queued['id'];
    expect(privateBytes($path.'/download', Fixture::WEST))->toContain('"'.$event.'"');
    removePublishedExportEvidence($fixture, $queued['id'], ['searchRequirements']);

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    post('/transfers', ['lines' => [line(LOT_ITEM, '1', $trace) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]]);
    expectMissingOperatorExport($path);
    expect(json_decode($job['admission'], true, flags: JSON_THROW_ON_ERROR)['searchRequirements'])->toBe([]);
    $empty = readyOperatorCsv($fixture, 'movements', array_replace($query, ['q' => 'M7BL-NO-MATCH']), Fixture::WEST);
    $published = $fixture->sql('SELECT published_dependencies FROM m4_export_job WHERE id = ?', [basename($empty)])[0];
    expect(json_decode($published['published_dependencies'], true, flags: JSON_THROW_ON_ERROR)['searchRequirements'])->toBe([]);
});

test('M7IR4-07 ready trace-search exports fail closed when only trace evidence is missing', function (): void {
    $fixture = seed();
    $lot = lot(802, null, null, 'unknown');
    post('/lots', $lot, BASELINE);
    $event = post('/receipts', receipt(A, LOT_ITEM, '1', [allocation('1', 802)]), BASELINE)['eventId'];
    $path = readyOperatorCsv($fixture, 'movements', ['placeId' => uid(A), 'recordId' => $event,
        'q' => $lot['code'], 'searchFields' => ['lot'], 'columns' => ['recordId']], Fixture::WEST);
    expect(privateBytes($path.'/download', Fixture::WEST))->toContain('"'.$event.'"');
    removePublishedExportEvidence($fixture, basename($path), ['traceTargets']);
    expectMissingOperatorExport($path);
});

test('M7IR4-06 export publication batches advisory locks for lot search targets', function (): void {
    $store = new Store;
    $locks = static fn (): array => $store->db->select("SELECT classid, objid, objsubid FROM pg_locks
        WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND mode = 'ExclusiveLock' AND granted
        ORDER BY classid, objid, objsubid");
    $queries = [];
    foreach ([1, 32] as $size) {
        $lots = array_map(uid(...), range(900, 899 + $size));
        $expected = $store->db->transaction(static function () use ($store, $lots, $locks): array {
            foreach ($lots as $id) {
                $store->guard('lot', $id);
            }

            return $locks();
        });
        $queries[] = $store->db->transaction(static function () use ($store, $lots, $locks, $expected): int {
            $store->db->enableQueryLog();
            try {
                ExportDependencies::guard($store, [
                    ['activities' => [], 'attachments' => [], 'traceTargets' => ['lots' => array_reverse($lots), 'units' => []]],
                    ['activities' => [], 'attachments' => [], 'barcodeTarget' => ['kind' => 'lot', 'id' => $lots[0]]],
                ], custody: true);
                $count = count($store->db->getQueryLog());
                expect($locks())->toEqual($expected)->toHaveCount(count($lots));

                return $count;
            } finally {
                $store->db->disableQueryLog();
                $store->db->flushQueryLog();
            }
        });
    }
    expect($queries)->toBe([1, 1]);
});

test('M7BL-05 publication holds the earlier lot lock while waiting for the later lot', function (): void {
    $fixture = seed();
    $earlier = 950;
    $later = 951;
    foreach ([$earlier, $later] as $id) {
        post('/lots', lot($id, null, null, 'unknown'), BASELINE);
        post('/receipts', receipt(A, LOT_ITEM, '1', [allocation('1', $id)]), BASELINE);
    }
    $queued = post('/exports', ['view' => 'movements', 'format' => 'csv', 'query' => (object) [
        'profile' => 'operator', 'placeId' => uid(A), 'q' => 'M2-LOT-95', 'searchFields' => ['lot'], 'columns' => ['recordId'],
    ], 'paper' => null, 'archive' => null], status: 202);
    $job = $fixture->sql('SELECT outbox_id FROM m4_export_job WHERE id = ?', [$queued['id']])[0];

    $blocker = \fixtureDb();
    $blocker->beginTransaction();
    $blockerPid = $blocker->query('SELECT pg_backend_pid()')->fetchColumn();
    $blocker->prepare("SELECT pg_advisory_xact_lock(hashtextextended('lot:' || ?, 0))")->execute([uid($later)]);
    [$process, $log] = startWorker(Fixture::NOW, jobId: (string) $job['outbox_id']);
    try {
        do {
            $locks = $fixture->sql(<<<'SQL'
                SELECT expected.position, locks.granted
                FROM (VALUES (1, hashtextextended('lot:' || ?, 0)), (2, hashtextextended('lot:' || ?, 0))) AS expected(position, key)
                JOIN pg_locks AS locks ON locks.classid::bigint = ((expected.key >> 32) & 4294967295)
                    AND locks.objid::bigint = (expected.key & 4294967295)
                    AND locks.locktype = 'advisory' AND locks.mode = 'ExclusiveLock' AND locks.objsubid = 1
                WHERE ?::integer = ANY(pg_blocking_pids(locks.pid))
                ORDER BY expected.position
                SQL, [uid($earlier), uid($later), $blockerPid]);
            if ($locks !== []) {
                break;
            }
            usleep(10000);
        } while (proc_get_status($process)['running']);
    } finally {
        $blocker->rollBack();
        finishWorker($process, $log);
    }
    expect($locks)->toBe([['position' => 1, 'granted' => true], ['position' => 2, 'granted' => false]]);
    expect(get('/exports/'.$queued['id'])['status'])->toBe('ready');
});

test('M7IR-R03 and S01 historical stock :dataset matches require current custody visibility', function (array $filter): void {
    $fixture = seed();
    post('/units/tracked', ['id' => uid(783), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'M7-IR-TAG', 'manufacturerSerial' => null], BASELINE);
    $fixture->sql("INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('M7-IR-UNIT','unit',?,'barcode',true)", [uid(783)]);
    $trace = [allocation('1', unit: 783)];
    post('/receipts', receipt(A, Fixture::SERIAL, '1', $trace), BASELINE);
    $query = ['placeId' => uid(A), 'asOf' => BASELINE, 'itemId' => uid(Fixture::SERIAL), 'columns' => ['itemCode']];
    $path = readyOperatorCsv($fixture, 'stock', $query + $filter, Fixture::WEST);
    $plain = readyOperatorCsv($fixture, 'stock', $query, Fixture::WEST);
    $before = privateBytes($path.'/download', Fixture::WEST);
    expect($before)->toContain('M2-ITEM-'.Fixture::SERIAL);

    post('/transfers', ['lines' => [line(Fixture::SERIAL, '1', $trace) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit']]]);
    expect(privateBytes($plain.'/download', Fixture::WEST))->toBe($before);
    error(request('GET', $path.'/download', actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
})->with([
    'unit barcode' => [['q' => 'M7-IR-UNIT', 'searchFields' => ['barcode']]],
    'asset tag' => [['q' => 'M7-IR-TAG', 'searchFields' => ['serial']]],
]);

test('M7IR-S07 loan preview detects suppressed activity cells without losing a checkout row', function (): void {
    $fixture = seed();
    grants(Fixture::WEST, [0 => ['read'], A => ['report']]);
    $activity = exportActivity($fixture, 795, A, B);
    post('/receipts', receipt(A, qty: '3'), BASELINE);
    $event = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => [
        line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(797)]],
    ]])['eventId'];
    $query = ['profile' => 'operator', 'placeId' => uid(A), 'recordId' => $event, 'columns' => 'recordId,activity'];
    $screen = get('/browse/loans', $query, Fixture::WEST);
    $preview = get('/exports/preview', ['view' => 'loans'] + $query, Fixture::WEST);
    expect($screen['totals']['rowCount'])->toBe('1')->and($preview['totals']['rowCount'])->toBe('1')
        ->and($screen['rows'][0]['cells']['activity'])->toBe('Synthetic export activity 795')
        ->and($preview['rows'][0]['cells']['activity'])->toBeNull()
        ->and(get('/exports/preview', ['view' => 'loans', 'columns' => 'recordId'] + $query, Fixture::WEST)['scopeNarrower'])->toBeFalse()
        ->and($preview['scopeNarrower'])->toBeTrue();
});

test('M7IR-R08 activity preview detects fenced linked events with the same activity and leaf counts', function (): void {
    $fixture = seed();
    grants(Fixture::WEST, [0 => ['read'], A => ['report']]);
    $activity = exportActivity($fixture, 786, A, B);
    post('/receipts', receipt(A, qty: '3') + ['activityId' => $activity], BASELINE);
    post('/receipts', receipt(B) + ['activityId' => $activity], BASELINE);
    post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => [
        line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(784)]],
        line(ITEM, '1') + ['from' => uid(B), 'loanAllocationIds' => [uid(785)]],
    ]]);
    $fixture->sql('DELETE FROM activity_place WHERE activity_id = ? AND place_id = ?', [$activity, uid(B)]);
    $query = ['profile' => 'operator', 'placeId' => uid(A), 'columns' => 'activity,movementCount,loanCount'];
    $screen = get('/browse/activities', $query, Fixture::WEST);
    $preview = get('/exports/preview', ['view' => 'activities'] + $query, Fixture::WEST);
    expect($screen['totals']['rowCount'])->toBe('1')->and($preview['totals']['rowCount'])->toBe('1');
    expect($screen['rows'][0]['cells'])->toMatchArray(['movementCount' => '2', 'loanCount' => '1']);
    expect($preview['rows'][0]['cells'])->toMatchArray(['movementCount' => '1', 'loanCount' => '0']);
    expect(get('/exports/preview', ['view' => 'activities'] + $query)['scopeNarrower'])->toBeFalse();
    expect($preview['scopeNarrower'])->toBeTrue();
});

/**
 * @param  array<string, mixed>  $query
 * @return array{array<string, mixed>, int, int, list<array{query: string, bindings: array<array-key, mixed>}>}
 */
function measuredOperatorPreview(string $view, array $query): array
{
    $store = new Store;

    return $store->db->transaction(static function () use ($store, $view, $query): array {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $access = Access::principal($store, uid(Fixture::WEST));
        $scope = ExportQuery::scope($access, uid(A));
        $store->db->enableQueryLog();
        try {
            $result = ExportQuery::result($store, $access, ['view' => $view, 'query' => ['profile' => 'operator', 'placeId' => uid(A)] + $query],
                $scope, Fixture::NOW, false);
            $log = $store->db->getQueryLog();
            $queries = array_column($log, 'query');
            $activityQueries = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'activity_place'));
            $links = array_values(array_filter($log, static fn (array $entry): bool => str_contains($entry['query'],
                'from "event_attribution" as "a" inner join "event" as "e"')));

            return [$result, count($queries), count($activityQueries), $links];
        } finally {
            $store->db->disableQueryLog();
            $store->db->flushQueryLog();
        }
    });
}

test('M7BL-03 and M7IR-S08 activity preview batches scope queries and fetches links only for eligible activities', function (): void {
    $fixture = seed();
    grants(Fixture::WEST, [0 => ['read'], A => ['report']]);
    $activity = exportActivity($fixture, 810, A);
    post('/receipts', receipt(A) + ['activityId' => $activity], BASELINE);
    $query = ['columns' => ['activity', 'movementCount', 'loanCount']];
    [$single, $singleCount] = measuredOperatorPreview('activities', $query);
    expect($single['scopeNarrower'])->toBeFalse()
        ->and($single['totals']['rowCount'])->toBe('1')
        ->and($single['rows'][0]['cells'])->toBe([
            'activity' => 'Synthetic export activity 810', 'movementCount' => '1', 'loanCount' => '0',
        ]);
    $fixture->sql("WITH added AS (INSERT INTO activity (id, type_id, label, archived)
        SELECT gen_random_uuid(), ?, 'Synthetic unrelated activity ' || n, false FROM generate_series(1, 104) n RETURNING id)
        INSERT INTO activity_place (activity_id, place_id) SELECT id, ? FROM added", [uid(810), uid(B)]);
    $hiddenActivity = $fixture->sql('SELECT activity_id FROM activity_place WHERE place_id = ? LIMIT 1', [uid(B)])[0]['activity_id'];
    post('/receipts', receipt(B) + ['activityId' => $hiddenActivity], BASELINE);

    [$many, $manyCount, , $links] = measuredOperatorPreview('activities', $query);
    expect(json_encode($many, JSON_THROW_ON_ERROR))->toBe(json_encode($single, JSON_THROW_ON_ERROR))
        ->and($manyCount)->toBeLessThanOrEqual($singleCount + 2)
        ->and($links)->toHaveCount(2);
    foreach ($links as $lookup) {
        expect($lookup['bindings'])->toContain($activity);
        expect($lookup['bindings'])->not->toContain($hiddenActivity);
    }

    $fixture->sql('UPDATE activity_place SET place_id = ? WHERE place_id = ? AND activity_id <> ?',
        [uid(A), uid(B), $hiddenActivity]);
    [$eligible, $eligibleCount, , $eligibleLinks] = measuredOperatorPreview('activities', $query);
    expect($eligible['totals']['rowCount'])->toBe('104')
        ->and($eligible['totals']['movementCount'])->toBe('1')
        ->and($eligible['scopeNarrower'])->toBeFalse()
        ->and($eligibleCount)->toBeLessThanOrEqual($manyCount + 6)
        ->and(count($eligibleLinks))->toBeLessThanOrEqual(4);
});

test('M7IR4-03 loan preview compares activity scopes without a query per distinct checkout activity', function (): void {
    $fixture = seed();
    grants(Fixture::WEST, [0 => ['read'], A => ['report']]);
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    $type = (string) Str::uuid();
    post('/activities/types', ['id' => $type, 'label' => 'Synthetic loan activity type', 'position' => 0, 'active' => true]);
    $checkouts = [];
    foreach (range(0, 7) as $index) {
        $activity = (string) Str::uuid();
        post('/activities', ['id' => $activity, 'label' => 'Synthetic checkout activity '.$index, 'typeId' => $type,
            'startsOn' => null, 'endsOn' => null, 'archived' => false, 'placeIds' => [uid(A), uid(B)]]);
        $checkouts[] = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => [
            line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(840 + $index)]],
        ]])['eventId'];
    }
    $query = ['columns' => ['recordId', 'activity']];
    [$single, , $singleCount] = measuredOperatorPreview('loans', ['recordId' => $checkouts[0]] + $query);
    [$many, , $manyCount] = measuredOperatorPreview('loans', $query);
    expect($single['scopeNarrower'])->toBeTrue()
        ->and($single['rows'][0]['cells'])->toBe(['recordId' => $checkouts[0], 'activity' => null])
        ->and($many['scopeNarrower'])->toBeTrue()
        ->and($many['totals']['rowCount'])->toBe('8')
        ->and(array_column(array_column($many['rows'], 'cells'), 'recordId'))->toBe($checkouts)
        ->and(array_column(array_column($many['rows'], 'cells'), 'activity'))->toBe(array_fill(0, 8, null))
        ->and($manyCount)->toBe($singleCount);
});

test('M7IR-R08 preview counts only matching :dataset behind the document fence', function (string $view, array $filters): void {
    seed();
    grants(Fixture::WEST, [0 => ['read'], A => ['report']]);
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/receipts', receipt(B, qty: '5'), BASELINE);
    if ($view === 'loans') {
        $id = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
            line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(788)]],
            line(ITEM, '1') + ['from' => uid(B), 'loanAllocationIds' => [uid(789)]],
        ]])['eventId'];
    } else {
        $id = countAt(790, [observation(A, '5'), observation(B, '5')], [A, B], '2026-10-15T14:00:00.000000Z')['eventId'];
    }
    $query = ['profile' => 'operator', 'placeId' => uid(A), 'columns' => 'recordId', 'recordId' => $id] + $filters;
    $screen = get('/browse/'.$view, $query, Fixture::WEST);
    expect($screen['totals']['rowCount'])->toBe('1');
    $preview = get('/exports/preview', ['view' => $view] + $query, Fixture::WEST);
    expect($preview['totals']['rowCount'])->toBe('0')->and($preview['scopeNarrower'])->toBeTrue();
    $empty = get('/exports/preview', ['view' => $view, 'q' => 'no matching item'] + $query, Fixture::WEST);
    expect($empty['scopeNarrower'])->toBeFalse();
})->with([
    'checkout records' => ['loans', ['layout' => 'records', 'state' => 'outstanding', 'due' => 'undated']],
    'checkout lines' => ['loans', ['layout' => 'lines', 'state' => 'outstanding', 'due' => 'undated']],
    'count records' => ['counts', []],
]);
