<?php

namespace Tests\Feature\M5Blackbox;

use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Intake.php';

test('OPN-03 go-live requires an opening, closes just one room, and replays the original transition', function (): void {
    $f = new Intake;
    $path = '/rooms/'.uid(Intake::ROOM).'/go-live';
    $verify = plan(629, [room(Intake::ROOM, action: 'verify')], sourceTime: null);
    $asserted = accept($f->call('POST', '/apply', $f->approved($verify), 739))['rooms'][0];
    expect([$asserted['outcome'], $asserted['eventId'], $asserted['reviewedOpeningAt'], $asserted['revision']])
        ->toBe(['unchanged', null, null, 0]);
    $f->denied($path, ['expectedRevision' => 0], 740, 409, 'ROOM_PHASE');

    $plan = plan(630, [room(Intake::ROOM)]);
    $approved = $f->approved($plan);
    $opening = accept($f->call('POST', '/apply', $approved, 741));
    $live = accept($f->call('POST', $path, ['expectedRevision' => 1], 740), 200);
    sameValue($live, ['id' => uid(Intake::ROOM), 'revision' => 2, 'phase' => 'live', 'liveAt' => Intake::CLOCK]);
    expect(array_column($f->basis([Intake::ROOM, Intake::SECOND])['rooms'], 'phase'))->toBe(['live', 'commissioning']);
    $before = $f->snapshot();
    replayed($f->call('POST', $path, ['expectedRevision' => 1], 740), $live, 200);
    replayed($f->call('POST', '/apply', $approved, 741), $opening);
    expect($f->snapshot())->toBe($before);

    $old = plan(631, [room(Intake::ROOM, [], 1, $opening['rooms'][0]['eventId'])], version: 1);
    $f->denied('/apply', attested($old), 742, 409, 'STALE_VERSION');
    $current = plan(631, [room(Intake::ROOM, [], 2, $opening['rooms'][0]['eventId'])]);
    $f->denied('/apply', $f->approved($current), 742, 409, 'ROOM_PHASE');
    $f->denied('/apply', attested($old), 742, 409, 'STALE_VERSION', actor: Intake::LIMITED);
    $f->denied('/apply', $f->approved($current), 742, 403, 'FORBIDDEN', actor: Intake::LIMITED);
    $f->denied($path, ['expectedRevision' => 1], 743, 409, 'STALE_VERSION');
    $f->denied($path, ['expectedRevision' => 2], 743, 409, 'ROOM_PHASE');
});

test('OPN-03 whole covered scope distinguishes missing read from missing commission including an untouched empty leaf', function (): void {
    $f = new Intake;
    $prior = $f->nativeOpening(room(Intake::ROOM, [target(Intake::SHELF, '5')]));
    $plan = plan(632, [room(Intake::ROOM, [], 1, $prior['eventId'])]);
    $approved = $f->approved($plan);
    $actor = Intake::LIMITED;
    $f->native->grant($actor, ['commission'], Intake::ROOM);
    $f->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')", [uid($actor), uid(Intake::OTHER_SHELF)]);
    $f->denied('/apply', $approved, 744, 404, 'NOT_FOUND', actor: $actor);
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read' AND place_id = ?", [uid($actor), uid(Intake::OTHER_SHELF)]);
    $f->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'commission',?,'deny')", [uid($actor), uid(Intake::SHELF)]);
    $f->denied('/apply', $approved, 744, 403, 'FORBIDDEN', actor: $actor);
    $goLive = '/rooms/'.uid(Intake::ROOM).'/go-live';
    $f->denied($goLive, ['expectedRevision' => 1], 745, 403, 'FORBIDDEN', actor: $actor);
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'commission' AND place_id = ?", [uid($actor), uid(Intake::SHELF)]);
    expect(accept($f->call('POST', '/apply', $approved, 744, $actor))['rooms'][0]['revision'])->toBe(2);
});

test('INTK-05 stale room, opening predecessor and reviewed item/lot versions precede a wrong approval digest', function (): void {
    $f = new Intake;
    $prior = $f->nativeOpening(room(Intake::SECOND));
    $lot = \Tests\Feature\M2Blackbox\lot(270, null, null, 'unknown');
    ok(request('POST', '/lots', $lot));
    $review = plan(633, [room(Intake::SECOND, [target(Intake::SECOND, '1', Intake::LOT_ITEM, 270)], 1, $prior['eventId'])],
        [change(Intake::LOT_ITEM), change(270, 'lot')]);
    $approved = $f->approved($review);
    $badDigest = $approved;
    $badDigest['approval']['reviewDigest'] = str_repeat('0', 64);
    $f->denied('/apply', $badDigest, 746, 409, 'REVIEW_REQUIRED', '/approval/reviewDigest');
    foreach (['expectedRevision' => 0, 'previousOpeningEventId' => null] as $field => $value) {
        $stale = $badDigest;
        $stale['plan']['rooms'][0][$field] = $value;
        $f->denied('/apply', $stale, 746, 409, 'STALE_VERSION');
    }
    foreach ([0, 1] as $index) {
        $stale = $badDigest;
        $stale['plan']['catalog'][$index]['expected'] = 2;
        $f->denied('/apply', $stale, 746, 409, 'STALE_VERSION');
    }
    $patch = array_diff_key($lot, array_flip(['id', 'itemId', 'code']));
    $patch['sourceNote'] = 'later independently reviewed lot text';
    ok(request('PUT', '/lots/'.uid(270), $patch + ['expectedVersion' => 1]), 200);
    $f->denied('/apply', $approved, 746, 409, 'STALE_VERSION');
    reject($f->call('GET', statusPath($review)), 404, 'NOT_FOUND');
    $review['catalog'][1]['expected'] = 2;
    $accepted = accept($f->call('POST', '/apply', $f->approved($review), 746));
    expect(array_column($f->sql('SELECT lot_revision FROM allocation WHERE event_id = ?', [$accepted['rooms'][0]['eventId']]), 'lot_revision'))->toBe([2]);
});

test('INTK-05 cookies alone do not authorize a stock plan and a valid token has no catalog capability of its own', function (): void {
    $f = new Intake;
    $plan = plan(634, [room(Intake::ROOM, [target(Intake::ROOM, '2')])],
        [change(Intake::ITEM, operation: 'update', values: ['name' => 'Approved synthetic label'])]);
    $approved = $f->approved($plan);
    reject(Http::send(Http::native('POST', '/intake/apply', $approved)), 401, 'UNAUTHENTICATED');
    $f->native->grant(Intake::LIMITED, ['commission'], Intake::ROOM);
    $f->denied('/apply', $approved, 747, 403, 'FORBIDDEN', actor: Intake::LIMITED);
    $f->native->grant(Intake::LIMITED, ['catalog_write']);
    expect(accept($f->call('POST', '/apply', $approved, 747, Intake::LIMITED))['rooms'][0]['revision'])->toBe(1);
    $item = ok(request('GET', '/items/'.uid(Intake::ITEM)), 200);
    expect([$item['name'], $item['version']])->toBe(['Approved synthetic label', 2]);
});
