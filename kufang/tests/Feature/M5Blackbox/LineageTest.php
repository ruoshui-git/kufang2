<?php

namespace Tests\Feature\M5Blackbox;

use RuntimeException;

require_once __DIR__.'/Intake.php';

test('INTK-08 missing original evidence on a prior intake opening blocks its supersession', function (): void {
    $f = new Intake;
    stagePng($f, 780);
    $targets = [target(Intake::SECOND, '2')];
    $original = evidenceForRoom(plan(670, [room(Intake::SECOND, $targets)], [change(Intake::ITEM)]), Intake::SECOND);
    $result = accept($f->call('POST', '/apply', $f->approved($original), 781));
    $event = $result['rooms'][0]['eventId'];
    $next = plan(671, [room(Intake::SECOND, [], 1, $event)], sourceTime: null);
    $approved = $f->approved($next);

    // The M1 disposable test service shares the private content-addressed volume.
    $path = '/var/lib/kufang/private/'.hash('sha256', png());
    $parked = $path.'.m5-blackbox';
    if (! rename($path, $parked)) {
        throw new RuntimeException('Could not park the original in the disposable media volume.');
    }
    try {
        $f->denied('/apply', $approved, 782, 409, 'FILE_REQUIRED', '/plan/rooms/0/previousOpeningEventId');
        reject($f->call('GET', statusPath($next)), 404, 'NOT_FOUND');
    } finally {
        if (! rename($parked, $path)) {
            throw new RuntimeException('Could not restore the original in the disposable media volume.');
        }
    }
    $posted = accept($f->call('POST', '/apply', $approved, 782))['rooms'][0];
    expect($posted['reviewedOpeningAt'])->toBe(Intake::SOURCE_TIME);
    $f->openingHistory($posted['eventId'], Intake::SECOND, 1, $targets, [], [Intake::SECOND]);
    $f->openingHistory($event, Intake::SECOND, 0, [], $targets, [Intake::SECOND]);
});

test('INTK-04/05/08 multiple observations map once to stock, and a later source edit flags review without posting', function (): void {
    $f = new Intake;
    $target = target(Intake::SECOND, '2');
    $place = uid(Intake::SECOND);
    $plan = plan(672, [room(Intake::SECOND, [$target])], [change(Intake::ITEM)]);
    $plan['collections'] = [['id' => uid(900), 'sourceRef' => 'synthetic collection', 'name' => 'Synthetic collection',
        'placeId' => $place, 'sourceRevision' => 'source-1', 'deferredReason' => null, 'expectedRevision' => null]];
    foreach ([901, 902] as $id) {
        $plan['observations'][] = ['id' => uid($id), 'collectionId' => uid(900), 'sourceRef' => 'synthetic observation '.$id,
            'sourceRevision' => 'source-1', 'expectedRevision' => null, 'observedAt' => '2026-10-10T16:00:00.000000Z',
            'sourceText' => ['title' => 'Synthetic observation', 'quantity' => 'two', 'unit' => 'each',
                'countDetail' => '', 'dimensions' => '', 'normalizedDimensions' => '', 'notes' => '',
                'entryNotes' => '', 'expiry' => ''],
            'status' => 'imported', 'reason' => null, 'followUp' => null, 'itemId' => uid(Intake::ITEM),
            'placeId' => $place, 'reviewedTargets' => [$target['key']]];
    }
    $accepted = accept($f->call('POST', '/apply', $f->approved($plan), 783));
    expect(array_column($accepted['observations'], 'revision'))->toBe([1, 1]);
    expect(array_column($accepted['observations'], 'needsReview'))->toBe([false, false]);
    sameValue($f->basis([Intake::SECOND])['rooms'][0]['targets'], [$target]);

    $event = $accepted['rooms'][0]['eventId'];
    $edit = plan(673, [room(Intake::SECOND, [$target], 1, $event, 'verify')], [change(Intake::ITEM)], sourceTime: null);
    $edit['collections'] = $plan['collections'];
    $edit['collections'][0]['expectedRevision'] = 1;
    $edit['observations'] = [$plan['observations'][0]];
    $edit['observations'][0]['sourceRevision'] = 'source-2';
    $edit['observations'][0]['sourceText']['quantity'] = 'three, unreviewed';
    $edit['observations'][0]['expectedRevision'] = 1;
    $approved = $f->approved($edit);
    $stale = $approved;
    $stale['plan']['observations'][0]['expectedRevision'] = 2;
    $f->denied('/apply', $stale, 784, 409, 'STALE_VERSION');
    $before = $f->snapshot();
    $metadata = accept($f->call('POST', '/apply', $approved, 784));
    expect([$metadata['observations'][0]['revision'], $metadata['observations'][0]['needsReview']])->toBe([2, true]);
    expect([$metadata['rooms'][0]['outcome'], $metadata['rooms'][0]['eventId']])->toBe(['unchanged', null]);
    $after = $f->snapshot();
    foreach (['event', 'opening_revision', 'holding', 'stock_delta', 'place'] as $table) {
        expect($after['kufang.'.$table])->toBe($before['kufang.'.$table]);
    }
    sameValue(accept($f->call('GET', statusPath($plan)), 200), $accepted);
});
