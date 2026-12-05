<?php

namespace Tests\Feature\M5Blackbox;

use RuntimeException;

require_once __DIR__.'/Intake.php';

test('M5R-01 native posting accepts image evidence but rejects owned intake PDF and WebP stages', function (string $type): void {
    $f = new Intake;
    $bytes = match ($type) {
        'application/pdf' => "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n",
        'image/webp' => base64_decode('UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoCAAEAAUAmJaQAA3AA/v02aAA=', true),
        default => throw new RuntimeException('Expected a synthetic PDF or WebP fixture.'),
    };
    $stage = accept($f->call('POST', '/evidence', $bytes, 850, headers: [
        'Content-Type' => $type, 'X-Content-Sha256' => hash('sha256', $bytes),
    ]));
    $image = stagePng($f, 851);
    $posting = ['lines' => [[
        'to' => uid(Intake::LIVE), 'itemId' => uid(Intake::ITEM), 'entryUnit' => 'm2ea', 'qty' => '1',
        'allocations' => [['qty' => '1']],
    ]], 'evidence' => [['uploadId' => $stage['uploadId'], 'filename' => 'synthetic', 'required' => true]]];
    $before = $f->snapshot();
    \assertError(\send('POST', '/receipts', $posting, Intake::ADMIN), 409, 'FILE_REQUIRED', '/evidence/0/uploadId');
    expect($f->snapshot())->toBe($before);
    $posting['evidence'][0]['uploadId'] = $image['uploadId'];
    expect(\data(\send('POST', '/receipts', $posting, Intake::ADMIN))['attachmentIds'])->toHaveCount(1);
    expect($f->sql("SELECT effect_key FROM outbox WHERE topic = 'thumbnail'"))
        ->toBe([['effect_key' => $image['digest'].':thumbnail']]);
})->with(['application/pdf', 'image/webp']);

test('M5R-01 an existing PDF with an evidence role only delivers as a private download', function (): void {
    $f = new Intake;
    $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
    $digest = hash('sha256', $pdf);
    accept($f->call('POST', '/evidence', $pdf, 850, headers: ['Content-Type' => 'application/pdf', 'X-Content-Sha256' => $digest]));
    $event = $f->nativeOpening(room(Intake::SECOND))['eventId'];
    $id = uid(915);
    $f->sql("INSERT INTO attachment (id, event_id, role, digest, filename, required) VALUES (?, ?, 'evidence', ?, 'synthetic.pdf', true)",
        [$id, $event, $digest]);
    [$status, $bytes, $headers] = \sendRaw('GET', '/api/v1/attachments/'.$id.'/original', actor: Intake::ADMIN);
    expect($status)->toBe(200)->and($bytes)->toBe($pdf)
        ->and(implode("\n", $headers))->toContain('Content-Disposition: attachment', 'X-Content-Type-Options: nosniff');
    \assertError(\send('GET', '/attachments/'.$id.'/thumbnail', actor: Intake::ADMIN), 404, 'NOT_FOUND');
    \assertError(\send('GET', '/attachments/'.$id.'/original', actor: Intake::LIMITED), 404, 'NOT_FOUND');
    expect($f->count('outbox'))->toBe(0);
});

test('M5R-02 exact replay ignores hidden scope introduced by later openings', function (int $retryKey): void {
    $f = new Intake;
    $owner = Intake::LIMITED;
    $f->native->grant($owner, ['commission'], Intake::ROOM);
    $plan = plan(850, [room(Intake::ROOM)]);
    $body = $f->approved($plan, $owner);
    $first = accept($f->call('POST', '/apply', $body, 850, $owner));

    $f->nativeOpening(room(Intake::ROOM, [target(Intake::ROOM, '1')], 1));
    $latest = $f->nativeOpening(room(Intake::ROOM, [], 2))['eventId'];
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid($owner)]);
    \assertError(\send('GET', '/items/'.uid(Intake::ITEM), actor: $owner), 404, 'NOT_FOUND');
    $fresh = plan(851, [room(Intake::ROOM, [], 3, $latest)]);
    $f->denied('/apply', attested($fresh), 852, 404, 'NOT_FOUND', actor: $owner);

    $before = $f->snapshot();
    sameValue(accept($f->call('GET', statusPath($plan), actor: $owner), 200), $first);
    replayed($f->call('POST', '/apply', $body, $retryKey, $owner), $first);
    expect($f->snapshot())->toBe($before);
})->with(['same key' => [850], 'unused key' => [851]]);

test('M5R2-06 lower unaccepted versions authorize submitted scope without reading later openings', function (bool $submitHiddenItem): void {
    $f = new Intake;
    $owner = Intake::LIMITED;
    $f->native->grant($owner, ['commission'], Intake::ROOM);
    $latest = plan(850, [room(Intake::ROOM)], version: 2);
    $accepted = accept($f->call('POST', '/apply', $f->approved($latest, $owner), 850, $owner));

    $f->nativeOpening(room(Intake::ROOM, [target(Intake::ROOM, '1')], 1));
    $f->nativeOpening(room(Intake::ROOM, [], 2));
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid($owner)]);
    \assertError(\send('GET', '/items/'.uid(Intake::ITEM), actor: $owner), 404, 'NOT_FOUND');
    sameValue(accept($f->call('GET', statusPath($latest), actor: $owner), 200), $accepted);

    $rooms = [room(Intake::ROOM, [], 1, $accepted['rooms'][0]['eventId'])];
    $older = $submitHiddenItem ? plan(850, catalog: [change(Intake::ITEM)]) : plan(850, $rooms);
    $f->denied('/apply', attested($older), 851, $submitHiddenItem ? 404 : 409,
        $submitHiddenItem ? 'NOT_FOUND' : 'STALE_VERSION', actor: $owner);
    reject($f->call('GET', statusPath($older), actor: $owner), 404, 'NOT_FOUND');

    // A new version with the same readable references still inspects the later native before-image.
    $f->denied('/apply', attested(plan(850, $rooms, version: 3)), 851, 404, 'NOT_FOUND', actor: $owner);
})->with(['readable submission' => [false], 'hidden submitted item' => [true]]);

test('M5R-03 predecessor evidence uses the opening scope before inspecting retained item media', function (bool $scoped): void {
    $f = new Intake;
    $stage = stagePng($f, 850);
    $plan = plan(850, [room(Intake::SECOND)]);
    $plan['evidence'][] = ['digest' => $stage['digest'], 'mediaType' => 'image/png', 'bytes' => $stage['bytes']];
    $plan['media'][] = ['itemId' => uid(Intake::ITEM), 'placeId' => $scoped ? uid(Intake::SECOND) : null,
        'digest' => $stage['digest'], 'filename' => 'synthetic.png', 'role' => 'gallery'];
    $event = accept($f->call('POST', '/apply', $f->approved($plan), 851))['rooms'][0]['eventId'];
    $next = plan(851, [room(Intake::SECOND, [], 1, $event)]);
    $approved = $f->approved($next);
    $path = '/var/lib/kufang/private/'.$stage['digest'];
    $parked = $path.'.m5-review';
    if (! rename($path, $parked)) {
        throw new RuntimeException('Could not park the original in the disposable media volume.');
    }
    try {
        if (! $scoped) {
            // An unscoped attachment to an unrelated item is retained by the plan alone.
            accept($f->call('POST', '/apply', $approved, 852));

            return;
        }
        $f->denied('/apply', $approved, 852, 409, 'FILE_REQUIRED', '/plan/rooms/0/previousOpeningEventId');
        $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Intake::ADMIN)]);
        \assertError(\send('GET', '/items/'.uid(Intake::ITEM), actor: Intake::ADMIN), 404, 'NOT_FOUND');
        $f->denied('/apply', $approved, 852, 404, 'NOT_FOUND');
        reject($f->call('POST', '/preview', $next), 404, 'NOT_FOUND');
        $f->native->grant(Intake::ADMIN, ['catalog_read']);
    } finally {
        if (! rename($parked, $path)) {
            throw new RuntimeException('Could not restore the original in the disposable media volume.');
        }
    }
    accept($f->call('POST', '/apply', $approved, 852));
})->with(['scoped media' => [true], 'unrelated unscoped media' => [false]]);

test('M5R-05 an intervening native replacement preserves the room source opening anchor', function (): void {
    $f = new Intake;
    $first = plan(850, [room(Intake::SECOND)]);
    $original = accept($f->call('POST', '/apply', $f->approved($first), 850))['rooms'][0];
    $native = $f->nativeOpening(room(Intake::SECOND, [target(Intake::SECOND, '2')], 1),
        headers: ['X-P3A-Clock' => Intake::LATER]);
    $next = plan(851, [room(Intake::SECOND, [], 2, $native['eventId'])], sourceTime: null);
    $clock = '2026-10-15T16:02:00.000000Z';
    $replacement = accept($f->call('POST', '/apply', $f->approved($next), 851,
        headers: ['X-P3A-Clock' => $clock]))['rooms'][0];
    expect($replacement['reviewedOpeningAt'])->toBe($original['reviewedOpeningAt'])->toBe(Intake::SOURCE_TIME)
        ->and($replacement['effectiveAt'])->toBe($clock);
    expect($f->sql('SELECT previous_event_id::text FROM intake_opening WHERE plan_id = ?', [$next['planId']]))
        ->toBe([['previous_event_id' => $native['eventId']]]);
    $f->openingHistory($replacement['eventId'], Intake::SECOND, 2, [target(Intake::SECOND, '2')], [], [Intake::SECOND], $clock);
});

test('M5R-06 an imported observation can only reference targets in its own room', function (): void {
    $f = new Intake;
    $own = target(Intake::SHELF, '2');
    $other = target(Intake::SECOND, '4');
    $plan = plan(850, [room(Intake::ROOM, [$own]), room(Intake::SECOND, [$other])], [change(Intake::ITEM)]);
    $plan['collections'][] = ['id' => uid(915), 'sourceRef' => 'synthetic collection', 'name' => 'Synthetic collection',
        'placeId' => uid(Intake::ROOM), 'sourceRevision' => '1', 'deferredReason' => null, 'expectedRevision' => null];
    $plan['observations'][] = ['id' => uid(916), 'collectionId' => uid(915), 'sourceRef' => 'synthetic observation',
        'sourceRevision' => '1', 'expectedRevision' => null, 'observedAt' => null,
        'sourceText' => ['title' => 'Synthetic observation'], 'status' => 'imported', 'reason' => null,
        'followUp' => null, 'itemId' => uid(Intake::ITEM), 'placeId' => uid(Intake::ROOM), 'reviewedTargets' => [$other['key']]];
    $f->denied('/apply', $f->approved($plan), 850, 422, 'INVALID_FIELD', '/plan/observations/0/reviewedTargets');
    $plan['observations'][0]['reviewedTargets'] = [$own['key']];
    expect($f->preview($plan)['findings'])->toBe([]);
    accept($f->call('POST', '/apply', $f->approved($plan), 850));
    expect($f->sql('SELECT room_id FROM intake_opening_observation'))->toBe([['room_id' => uid(Intake::ROOM)]]);
});

test('M5R-07 approval stage precedes catalog dependency cycle validation', function (bool $mismatch): void {
    $f = new Intake;
    $parent = $mismatch ? 917 : 915;
    $child = $parent + 1;
    $plan = plan(850, catalog: [
        change($parent, 'category', 'create', null, ['label' => 'Synthetic category '.$parent, 'parentId' => uid($child)]),
        change($child, 'category', 'create', null, ['label' => 'Synthetic category '.$child, 'parentId' => uid($parent)]),
    ]);
    $approved = $f->approved($plan);
    $body = $mismatch ? attested($plan, str_repeat('0', 64)) : ['plan' => $plan];
    $f->denied('/apply', $body, 850, 409, $mismatch ? 'REVIEW_REQUIRED' : 'APPROVAL_REQUIRED',
        $mismatch ? '/approval/reviewDigest' : null);
    $f->denied('/apply', $approved, 850, 422, 'INVALID_FIELD', '/plan/catalog/0/values/parentId');
    $plan['catalog'][0]['values']->parentId = null;
    accept($f->call('POST', '/apply', $f->approved($plan), 850));
    expect($f->sql('SELECT parent_id FROM category WHERE id = ?', [uid($child)]))->toBe([['parent_id' => uid($parent)]]);
})->with(['approval missing' => [false], 'approval digest changed' => [true]]);
