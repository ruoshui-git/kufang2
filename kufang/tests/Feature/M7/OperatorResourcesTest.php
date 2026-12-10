<?php

namespace Tests\Feature\M7;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M5Blackbox\accept;
use function Tests\Feature\M5Blackbox\change;
use function Tests\Feature\M5Blackbox\plan;
use function Tests\Feature\M5Blackbox\room;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/../M4Blackbox/Support.php';
require_once __DIR__.'/../M5Blackbox/Intake.php';

test('operator item detail keeps place scope, stock and taxonomy authority separate', function (): void {
    $fixture = seed();
    post('/receipts', receipt(Fixture::ROOM, qty: '3'));
    post('/receipts', receipt(Fixture::OTHER_ROOM, qty: '7'));
    $item = '/operator/items/'.uid(Fixture::PLAIN);
    $east = get($item, ['placeId' => uid(Fixture::OTHER_ROOM)]);
    expect($east['item']['id'])->toBe(uid(Fixture::PLAIN))
        ->and($east['stock']['totals']['byUnit'][0]['quantities']['available'])->toBe('7')
        ->and($east['thumbnail'])->toBeNull()
        ->and($east['unitLabels'])->toHaveKey('m2ea');
    error(request('GET', $item.'?placeId='.uid(Fixture::OTHER_ROOM), actor: Fixture::WEST), 404, 'NOT_FOUND');
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    $west = get($item, actor: Fixture::WEST);
    expect($west['stock']['totals']['byUnit'][0]['quantities']['available'])->toBe('3')
        ->and(array_intersect(['categoryId', 'category', 'barcodes'], array_keys($west['item'])))->toBe([])
        ->and($west['unitLabels'])->toBe([]);
    error(request('GET', '/operator/items/'.uid(Fixture::SERIAL), actor: Fixture::WEST), 404, 'NOT_FOUND');
});

test('operator units count catalog base and entry references without widening unit access', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO unit (code,label,quantity_scale) VALUES ('m7box','Synthetic Box',0),('m7kg','Synthetic Weight',3)");
    $fixture->sql("INSERT INTO conversion (item_id,entry_unit,factor) VALUES (?,'m7box',5)", [uid(Fixture::PLAIN)]);
    $units = get('/operator/units', ['categoryId' => 'legacy', 'wholeNumber' => 'true']);
    expect(array_column($units['rows'], 'usageCount', 'code'))->toMatchArray(['m2ea' => '3', 'm7box' => '1']);
    expect(in_array('m7kg', array_column($units['rows'], 'code'), true))->toBeFalse();
    $metric = get('/operator/units', ['q' => 'M7KG', 'wholeNumber' => 'false']);
    expect($metric['rows'])->toBe([['code' => 'm7kg', 'label' => 'Synthetic Weight',
        'categoryCode' => 'legacy', 'scale' => 3, 'usageCount' => '0']]);
    error(request('GET', '/operator/units?categoryId=missing'), 404, 'NOT_FOUND');
    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    error(request('GET', '/operator/units', actor: Fixture::WEST), 403, 'FORBIDDEN');
    error(request('GET', '/operator/units?categoryId=legacy', actor: Fixture::WEST), 404, 'NOT_FOUND');
});

test('M7IR-06 operator unit cursors reject same-session grant replacements', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO unit (code,label,quantity_scale) VALUES ('m7box','Synthetic Box',0)");
    $actor = Fixture::WEST;
    $operator = '/operator/units';
    $native = '/catalog/units';
    $first = get($operator, ['limit' => 1], $actor);
    $legacy = get($native, ['limit' => 1], $actor);
    expect($first['nextCursor'])->toBeString()
        ->and($legacy['nextCursor'])->toBeString();
    $next = ['limit' => 1, 'cursor' => $first['nextCursor']];
    $legacyNext = ['limit' => 1, 'cursor' => $legacy['nextCursor']];
    expect(array_column(get($operator, $next, $actor)['rows'], 'code'))->toBe(['m7box'])
        ->and(array_column(get($native, $legacyNext, $actor)['rows'], 'code'))->toBe(['m7box']);

    grants($actor, [0 => ['catalog_read'], Fixture::WEST_TEMPLE => ['read']]);

    expect(get($operator, ['limit' => 1], $actor)['rows'])->toBe($first['rows']);
    expect(array_column(get($native, $legacyNext, $actor)['rows'], 'code'))->toBe(['m7box']);
    error(request('GET', path($operator, $next), actor: $actor, headers: clock()), 422, 'INVALID_FIELD', '/cursor');
});

test('room intake evidence seeks the committed opening and pinned observation revision', function (): void {
    $fixture = new Intake;
    $place = uid(Intake::SECOND);
    $target = target(Intake::SECOND, '2');
    $plan = plan(866, [room(Intake::SECOND, [$target])], [change(Intake::ITEM)]);
    $plan['collections'] = [['id' => uid(867), 'sourceRef' => 'synthetic retained collection', 'name' => 'Synthetic retained collection',
        'placeId' => $place, 'sourceRevision' => 'first', 'deferredReason' => null, 'expectedRevision' => null]];
    foreach ([868, 869] as $id) {
        $plan['observations'][] = ['id' => uid($id), 'collectionId' => uid(867), 'sourceRef' => 'synthetic retained observation '.$id,
            'sourceRevision' => 'first', 'expectedRevision' => null, 'observedAt' => null,
            'sourceText' => ['title' => 'Synthetic retained observation'], 'status' => 'imported',
            'reason' => null, 'followUp' => null, 'itemId' => uid(Intake::ITEM), 'placeId' => $place,
            'reviewedTargets' => [$target['key']]];
    }
    $result = accept($fixture->call('POST', '/apply', $fixture->approved($plan), 866));
    $event = $result['rooms'][0]['eventId'];
    $path = '/operator/intake-evidence/room/'.$place;
    $first = get($path, ['limit' => 1]);
    expect($first['rows'])->toBe([[
        'observationId' => uid(868), 'revision' => 1, 'sourceClass' => 'opening',
        'effectiveAt' => $result['rooms'][0]['effectiveAt'], 'eventHref' => '/events/'.$event,
    ]])->and($first['nextCursor'])->toBeString();
    $second = get($path, ['limit' => 1, 'cursor' => $first['nextCursor']]);
    expect(array_column($second['rows'], 'observationId'))->toBe([uid(869)])
        ->and($second['nextCursor'])->toBeNull();

    $edit = plan(870, [room(Intake::SECOND, [$target], 1, $event, 'verify')], [change(Intake::ITEM)], sourceTime: null);
    $edit['collections'] = [array_replace($plan['collections'][0], ['expectedRevision' => 1])];
    $edit['observations'] = [array_replace($plan['observations'][0], [
        'expectedRevision' => 1, 'sourceRevision' => 'second', 'sourceText' => ['title' => 'Synthetic later observation'],
    ])];
    $edited = accept($fixture->call('POST', '/apply', $fixture->approved($edit), 870));
    expect($edited['observations'][0]['revision'])->toBe(2)
        ->and(get($path, ['limit' => 1])['rows'])->toBe($first['rows']);

    error(request('GET', $path.'?cursor=malformed', actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('GET', '/operator/intake-evidence/item/'.$place), 404, 'NOT_FOUND');
    error(request('GET', '/operator/intake-evidence/room/'.uid(Intake::SHELF)), 404, 'NOT_FOUND');
    expect(get('/operator/intake-evidence/event/'.$event)['rows'])->toBe([]);
    error(request('GET', '/operator/intake-evidence/event/'.$event, actor: Fixture::WEST), 404, 'NOT_FOUND');
    expect(get('/events/'.$event.'/record')['opening']['source']['planId'])->toBe($plan['planId']);
});
