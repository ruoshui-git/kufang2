<?php

namespace Tests\Feature\M8;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M3Blackbox\deny;
use function Tests\Feature\M3Blackbox\nativeReplay;
use function Tests\Feature\M3Blackbox\onlyRead;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M5Blackbox\accept;
use function Tests\Feature\M5Blackbox\attested;
use function Tests\Feature\M5Blackbox\change;
use function Tests\Feature\M5Blackbox\plan;
use function Tests\Feature\M5Blackbox\reject;
use function Tests\Feature\M5Blackbox\replayed;

require_once __DIR__.'/../M3Blackbox/Support.php';
require_once __DIR__.'/../M4Blackbox/Support.php';

const CATEGORY_LIST = '/operator/catalog/categories';

const NATIVE_CATEGORIES = '/catalog/categories';

function categoryDatabase(): Intake
{
    $fixture = new Intake;
    $fixture->sql('DELETE FROM category');

    return $fixture;
}

function archivePath(int $id): string
{
    return CATEGORY_LIST.'/'.uid($id).'/archive';
}

/** @return array<string,mixed> */
function categoryFixture(int $id, string $label, ?int $parent = null): array
{
    return ok(request('POST', NATIVE_CATEGORIES, ['id' => uid($id), 'parentId' => $parent === null ? null : uid($parent), 'label' => $label]));
}

/** @return array<string,mixed> */
function itemFixtureInput(int $id, int $category): array
{
    return ['id' => uid($id), 'code' => 'M8-ITEM-'.$id, 'aliases' => [], 'name' => 'Synthetic M8 item '.$id,
        'description' => '', 'category' => null, 'categoryId' => uid($category), 'variant' => null,
        'baseUnit' => 'm2ea', 'tracking' => 'none', 'isSet' => false, 'compositionNote' => null, 'conversions' => []];
}

test('000021 is additive and grants the app access to the archive column', function (): void {
    $fixture = categoryDatabase();
    $category = categoryFixture(7101, 'Synthetic migration category');
    $item = itemFixtureInput(7102, 7101);
    ok(request('POST', '/items', $item));
    $fixture->db->beginTransaction();
    try {
        $fixture->db->exec('ALTER TABLE category DROP COLUMN archived_at');
        $fixture->db->exec(file_get_contents(__DIR__.'/../../../database/migrations/sql/000021_m8_category_archive.sql'));
        $fixture->db->exec('SET LOCAL ROLE kufang_app');
        expect($fixture->sql('SELECT id, label, version, archived_at FROM category WHERE id = ?', [$category['id']]))
            ->toEqual([['id' => $category['id'], 'label' => $category['label'], 'version' => 1, 'archived_at' => null]]);
        expect($fixture->sql('UPDATE category SET archived_at = now() WHERE id = ? RETURNING archived_at', [$category['id']])[0]['archived_at'])->toBeString();
        expect($fixture->sql('SELECT category_id FROM item WHERE id = ?', [$item['id']])[0]['category_id'])->toBe($category['id']);
    } finally {
        $fixture->db->rollBack();
    }
});

test('operator taxonomy orders like native taxonomy, binds cursors to the owner and counts only direct assignments including retired items', function (): void {
    $fixture = categoryDatabase();
    $parent = categoryFixture(7111, 'M8 Projection A');
    $child = categoryFixture(7112, 'M8 Projection B', 7111);
    $third = categoryFixture(7113, 'M8 Projection C');
    $unreferenced = categoryFixture(7117, 'M8 native delete control');
    expect(ok(request('DELETE', NATIVE_CATEGORIES.'/'.$unreferenced['id'], ['expectedVersion' => 1]), 200))
        ->toEqual(['id' => $unreferenced['id'], 'deleted' => true]);
    foreach ([[7114, 7111], [7115, 7111], [7116, 7112]] as [$id, $category]) {
        ok(request('POST', '/items', itemFixtureInput($id, $category)));
    }
    $fixture->sql('UPDATE item SET retired = true WHERE id = ?', [uid(7115)]);

    $native = onlyRead(NATIVE_CATEGORIES.'?limit=100')['rows'];
    $rows = [];
    $cursor = null;
    do {
        $page = onlyRead(CATEGORY_LIST.'?limit=2'.($cursor ? '&cursor='.rawurlencode($cursor) : ''));
        $cursor = $page['nextCursor'];
        $rows = [...$rows, ...$page['rows']];
    } while ($cursor !== null);
    $byId = array_column($rows, null, 'id');
    expect(array_map(fn ($row) => array_diff_key($row, ['archived' => true, 'itemCount' => true]), $rows))->toEqual($native)
        ->and($byId[$parent['id']])->toEqual($parent + ['archived' => false, 'itemCount' => '2'])
        ->and($byId[$child['id']])->toEqual($child + ['archived' => false, 'itemCount' => '1'])
        ->and($byId[$third['id']])->toEqual($third + ['archived' => false, 'itemCount' => '0']);
    $cursor = onlyRead(CATEGORY_LIST.'?limit=1')['nextCursor'];
    error(request('GET', CATEGORY_LIST.'?cursor='.rawurlencode($cursor), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', CATEGORY_LIST, actor: Fixture::GRANTEE), 403, 'FORBIDDEN');
    error(request('GET', CATEGORY_LIST.'?q=projection'), 422, 'INVALID_FIELD', '/q');
});

test('archive obeys visibility, grant, version, active child and receipt rules without changing assignments or history', function (): void {
    $fixture = categoryDatabase();
    $parent = categoryFixture(7121, 'M8 Historical parent');
    $leaf = categoryFixture(7122, 'M8 Historical leaf', 7121);
    $item = itemFixtureInput(7123, 7122);
    ok(request('POST', '/items', $item));
    $posted = ok(request('POST', '/receipts', receipt(Fixture::ROOM, 7123), headers: clock(Fixture::EARLIER)));
    $archive = archivePath(7122);
    $input = ['expectedVersion' => 1];
    $result = ['id' => $leaf['id'], 'archived' => true, 'version' => 2];
    deny($fixture, 'PUT', archivePath(7199), $input, 404, 'NOT_FOUND');
    deny($fixture, 'PUT', $archive, $input, 404, 'NOT_FOUND', actor: Fixture::GRANTEE);
    deny($fixture, 'PUT', $archive, $input, 403, 'FORBIDDEN', actor: Fixture::WEST);
    deny($fixture, 'PUT', $archive, ['expectedVersion' => 2], 409, 'STALE_VERSION');
    deny($fixture, 'PUT', archivePath(7121), $input, 409, 'REFERENCE_IN_USE');
    deny($fixture, 'PUT', $archive, $input + ['archived' => true], 422, 'INVALID_FIELD', '/archived');

    expect(ok(request('PUT', $archive, $input, headers: key(7131)), 200))->toEqual($result);
    $before = $fixture->snapshot();
    nativeReplay(request('PUT', $archive, $input, headers: key(7131)), $result, 200);
    expect($fixture->snapshot())->toBe($before);
    deny($fixture, 'PUT', $archive, ['expectedVersion' => 2], 409, 'KEY_CONFLICT', headers: key(7131));
    deny($fixture, 'PUT', $archive, $input, 409, 'STALE_VERSION');
    expect(ok(request('PUT', $archive, ['expectedVersion' => 2]), 200))->toEqual($result)
        ->and(array_diff_key($fixture->snapshot(), ['kufang.request_receipt' => true]))->toBe(array_diff_key($before, ['kufang.request_receipt' => true]));

    $catalog = array_column(onlyRead(CATEGORY_LIST.'?limit=100')['rows'], null, 'id');
    expect($catalog[$leaf['id']])->toEqual(array_replace($leaf, $result, ['itemCount' => '1']));
    $stock = get('/browse/stock', ['profile' => 'operator', 'categoryIds' => $leaf['id'], 'asOf' => Fixture::EARLIER]);
    expect(array_column(onlyRead('/catalog/items?categoryId='.$parent['id'])['rows'], 'id'))->toBe([$item['id']])
        ->and(onlyRead('/catalog/items/'.$item['id'])['categoryId'])->toBe($leaf['id'])
        ->and(array_column(array_column($stock['rows'], 'id'), 1))->toBe([$item['id']])
        ->and(array_column(get('/browse/movements', ['profile' => 'operator', 'categoryIds' => $leaf['id']])['rows'], 'id'))->toContain($posted['eventId']);
    expect(ok(request('PUT', archivePath(7121), $input), 200)['archived'])->toBeTrue();
    expect(array_column(onlyRead(NATIVE_CATEGORIES.'?parentId='.$parent['id'])['rows'], null, 'id')[$leaf['id']])
        ->toEqual(array_replace($leaf, ['version' => 2]));
});

test('archive rejects new category assignments and parent choices while native and bearer edits retain unchanged assignments', function (): void {
    $fixture = categoryDatabase();
    $label = 'All Item Groups';
    $native = categoryFixture(7141, $label);
    $other = categoryFixture(7142, 'Synthetic second root');
    $item = itemFixtureInput(7143, 7141);
    ok(request('POST', '/items', $item));
    $createdPlan = plan(7150, catalog: [
        change(7144, 'category', 'create', null, ['parentId' => $other['id'], 'label' => $label]),
        change(7145, 'item', 'create', null, array_diff_key(itemFixtureInput(7145, 7144), ['id' => true])),
    ]);
    $approved = $fixture->approved($createdPlan);
    $accepted = accept($fixture->call('POST', '/apply', $approved, 7151));
    expect(onlyRead('/catalog/items/'.uid(7145))['categoryId'])->toBe(uid(7144));
    ok(request('PUT', archivePath(7141), ['expectedVersion' => 1]), 200);
    ok(request('PUT', archivePath(7144), ['expectedVersion' => 1]), 200);
    $before = $fixture->snapshot();
    replayed($fixture->call('POST', '/apply', $approved, 7151), $accepted);
    expect($fixture->snapshot())->toBe($before);

    deny($fixture, 'POST', '/items', itemFixtureInput(7146, 7141), 409, 'DEPENDENCY', '/categoryId');
    deny($fixture, 'POST', NATIVE_CATEGORIES, ['id' => uid(7147), 'label' => 'New child', 'parentId' => $native['id']], 409, 'DEPENDENCY', '/parentId');
    deny($fixture, 'PUT', NATIVE_CATEGORIES.'/'.$other['id'], ['expectedVersion' => 1, 'label' => $other['label'], 'parentId' => $native['id']],
        409, 'DEPENDENCY', '/parentId');

    $edit = array_diff_key($item, ['id' => true]) + ['retired' => false, 'expectedVersion' => 1];
    expect(ok(request('PUT', '/items/'.$item['id'], $edit), 200)['categoryId'])->toBe($native['id']);
    $edit['expectedVersion'] = 2;
    unset($edit['categoryId']);
    expect(ok(request('PUT', '/items/'.$item['id'], $edit), 200))->not->toHaveKey('categoryId');
    expect(onlyRead('/catalog/items/'.$item['id'])['categoryId'])->toBe($native['id']);
    $edit['expectedVersion'] = 3;
    $edit['categoryId'] = null;
    ok(request('PUT', '/items/'.$item['id'], $edit), 200);
    $edit['expectedVersion'] = 4;
    $edit['categoryId'] = $native['id'];
    deny($fixture, 'PUT', '/items/'.$item['id'], $edit, 409, 'DEPENDENCY', '/categoryId');

    foreach ([
        ['/categoryId', change(7148, 'item', 'create', null, array_diff_key(itemFixtureInput(7148, 7144), ['id' => true]))],
        ['/parentId', change(7149, 'category', 'create', null, ['parentId' => uid(7144), 'label' => 'Invalid child'])],
    ] as [$field, $change]) {
        $rejected = plan(7152, catalog: [$change]);
        $fixture->denied('/apply', attested($rejected), 7153, 409, 'DEPENDENCY', '/plan/catalog/0/values'.$field);
    }
    $bearerEdit = plan(7154, catalog: [change(7145, 'item', 'update', 1, ['description' => 'Changed description'])]);
    accept($fixture->call('POST', '/apply', $fixture->approved($bearerEdit), 7155));
    expect(onlyRead('/catalog/items/'.uid(7145)))->toMatchArray(['description' => 'Changed description', 'categoryId' => uid(7144)]);
});

test('archive serializes concurrent incoming category children and native or bearer item assignments', function (string $incoming, bool $archiveFirst): void {
    $fixture = categoryDatabase();
    $root = categoryFixture(7161, 'M8 Race category');
    $archive = Http::native('PUT', archivePath(7161), ['expectedVersion' => 1], Fixture::OTHER_ADMIN);
    $item = itemFixtureInput(7162, 7161);
    $writer = match ($incoming) {
        'child' => Http::native('POST', NATIVE_CATEGORIES, ['id' => uid(7162), 'parentId' => $root['id'], 'label' => 'Racing child']),
        'native' => Http::native('POST', '/items', $item),
        'bearer' => $fixture->spec('POST', '/apply',
            $fixture->approved(plan(7163, catalog: [change(7162, 'item', 'create', null, array_diff_key($item, ['id' => true]))])), 7164),
        default => throw new \LogicException('Unknown race fixture'),
    };
    $barrier = new Barrier(random_int(1, 2_147_483_647));
    [$firstRequest, $secondRequest] = $archiveFirst ? [$archive, $writer] : [$writer, $archive];
    [$first, $second] = $barrier->compete($firstRequest, $secondRequest, function () use ($fixture, $root): void {
        expect($fixture->sql('SELECT archived_at FROM category WHERE id = ?', [$root['id']])[0]['archived_at'])->toBeNull();
    });
    if ($archiveFirst) {
        expect(accept($first, 200)['archived'])->toBeTrue();
        reject($second, 409, 'DEPENDENCY', match ($incoming) {
            'child' => '/parentId', 'native' => '/categoryId', default => '/plan/catalog/0/values/categoryId',
        });
    } else {
        accept($first);
        if ($incoming === 'child') {
            reject($second, 409, 'REFERENCE_IN_USE');
        } else {
            expect(accept($second, 200)['archived'])->toBeTrue();
            expect(onlyRead('/catalog/items/'.$item['id'])['categoryId'])->toBe($root['id']);
        }
    }
})->with([
    'archive wins against child' => ['child', true],
    'child wins against archive' => ['child', false],
    'archive wins against native assignment' => ['native', true],
    'native assignment is kept when archive follows' => ['native', false],
    'archive wins against bearer assignment' => ['bearer', true],
    'bearer assignment is kept when archive follows' => ['bearer', false],
]);
