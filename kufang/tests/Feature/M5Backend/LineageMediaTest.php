<?php

use Tests\Feature\M5Backend\Fixture;

test('D-064 binds review resolution to an eligible mapping and preserves the earlier revisions', function (string $action): void {
    $f = new Fixture;
    $plan = Fixture::plan();
    $target = Fixture::row();
    $plan['catalog'][] = Fixture::change();
    $plan['rooms'][] = Fixture::room(targets: [$target]);
    $plan['collections'][] = ['id' => uid(700), 'sourceRef' => 'synthetic-collection', 'name' => 'Synthetic collection',
        'sourceRevision' => '1', 'placeId' => uid(Fixture::ROOM)];
    $observation = ['id' => uid(701), 'collectionId' => uid(700), 'sourceRef' => 'synthetic-observation', 'sourceRevision' => '1',
        'sourceText' => (object) ['title' => 'Synthetic title', 'quantity' => 'two'], 'status' => 'imported', 'itemId' => uid(Fixture::ITEM),
        'placeId' => uid(Fixture::ROOM), 'reviewedTargets' => [$target['key']]];
    $plan['observations'][] = $observation;
    $false = $plan;
    $false['observations'][0]['resolveReview'] = false;
    $approval = $f->approve($plan);
    expect($f->approve($false)['approval']['reviewDigest'])->toBe($approval['approval']['reviewDigest']);
    $invalid = $false;
    $invalid['observations'][0]['resolveReview'] = true;
    $invalidBody = $f->approve($invalid);
    expect($invalidBody['approval']['reviewDigest'])->not->toBe($approval['approval']['reviewDigest']);
    assertError($f->send('/apply', $invalidBody), 422, 'INVALID_FIELD', '/plan/observations/0/resolveReview');

    $first = data($f->send('/apply', $approval));
    $firstEvent = $first['rooms'][0]['eventId'];
    $edit = Fixture::plan(521);
    $observation['sourceRevision'] = '2';
    $observation['sourceText'] = (object) ['title' => 'Synthetic edit', 'quantity' => 'two'];
    $observation['reviewedTargets'] = [];
    $observation['expectedRevision'] = 1;
    $edit['observations'][] = $observation;
    expect(data($f->send('/apply', $f->approve($edit)))['observations'][0])
        ->toEqual(['id' => uid(701), 'revision' => 2, 'status' => 'imported', 'needsReview' => true]);
    $preserve = Fixture::plan(522);
    $observation['expectedRevision'] = 2;
    $observation['reviewedTargets'] = [$target['key']];
    $preserve['observations'][] = $observation;
    $preserve['catalog'][] = Fixture::change();
    $preserve['rooms'][] = Fixture::room(targets: [$target], revision: 1, previous: $firstEvent, action: 'verify');
    expect(data($f->send('/apply', $f->approve($preserve)))['observations'][0]['needsReview'])->toBeTrue();

    $resolve = Fixture::plan(523);
    $observation['expectedRevision'] = 2;
    $observation['resolveReview'] = true;
    $resolve['observations'][] = $observation;
    assertError($f->send('/apply', $f->approve($resolve)), 409, 'STALE_VERSION');
    $resolve['observations'][0]['expectedRevision'] = 3;
    assertError($f->send('/apply', $f->approve($resolve)), 422, 'INVALID_FIELD', '/plan/observations/0/resolveReview');
    $resolve['catalog'][] = Fixture::change();
    $resolve['rooms'][] = Fixture::room(targets: [$target], revision: 1, previous: $firstEvent, action: $action);
    $resolved = data($f->send('/apply', $f->approve($resolve)));
    expect($resolved['observations'][0])->toEqual(['id' => uid(701), 'revision' => 4, 'status' => 'imported', 'needsReview' => false])
        ->and($f->run('SELECT count(*) FROM event')->fetchColumn())->toBe($action === 'verify' ? 1 : 2)
        ->and($f->run('SELECT observation_revision FROM intake_opening_observation WHERE plan_id = ?', [$plan['planId']])->fetchColumn())->toBe(1);
    expect($f->run('SELECT needs_review FROM intake_observation_revision WHERE observation_id = ? ORDER BY revision', [uid(701)])
        ->fetchAll(PDO::FETCH_COLUMN))->toBe([false, true, true, false]);
})->with(['verify', 'replace']);

test('M5 checks cover expectations before approval and retains superseded attachments', function (): void {
    $f = new Fixture;
    $plan = Fixture::plan();
    $assets = [Fixture::png(), Fixture::png(2)];
    $ids = [];
    $previous = null;
    foreach ($assets as $index => $asset) {
        $digest = $f->stage($asset, 'image/png');
        $plan['version'] = $index + 1;
        $plan['evidence'] = [['digest' => $digest, 'mediaType' => 'image/png', 'bytes' => strlen($asset)]];
        $plan['media'] = [['itemId' => uid(Fixture::ITEM), 'placeId' => null, 'digest' => $digest, 'filename' => 'cover.png',
            'role' => 'cover', 'expectedCoverDigest' => null]];
        if ($previous !== null) {
            assertError($f->send('/apply', ['plan' => $plan]), 409, 'STALE_VERSION');
        }
        $plan['media'][0]['expectedCoverDigest'] = $previous;
        $ids[] = data($f->send('/apply', $f->approve($plan)))['media'][0]['attachmentId'];
        $previous = $digest;
    }
    expect($f->run('SELECT detached FROM attachment WHERE role = ? ORDER BY detached DESC', ['cover'])->fetchAll(PDO::FETCH_COLUMN))
        ->toBe([true, false]);
    expect($f->run('SELECT count(*) FROM intake_media')->fetchColumn())->toBe(2)
        ->and($f->run('SELECT count(*) FROM outbox WHERE topic = ?', ['thumbnail'])->fetchColumn())->toBe(2)
        ->and($f->run("SELECT count(*) FROM outbox WHERE topic = ? AND payload->>'profile' = ?", ['m4_media_derivative', 'preview'])->fetchColumn())->toBe(2);
    $basis = Fixture::basis();
    $basis['covers'][] = ['itemId' => uid(Fixture::ITEM), 'placeId' => null];
    expect(data($f->send('/basis', $basis), 200)['covers'][0]['digest'])->toBe($previous);
    assertError(send('GET', '/attachments/'.$ids[0].'/original', actor: Fixture::ACTOR), 404, 'NOT_FOUND');
    expect(sendRaw('GET', '/api/v1/attachments/'.$ids[1].'/original', actor: Fixture::ACTOR)[1])->toBe($assets[1]);
});

test('M5 admits a still WebP through intake and rejects the same bytes on the native upload route', function (): void {
    $f = new Fixture;
    $image = imagecreatetruecolor(2, 1);
    ob_start();
    imagewebp($image);
    $bytes = (string) ob_get_clean();
    $digest = $f->stage($bytes, 'image/webp');
    assertError(send('POST', '/uploads', $bytes, Fixture::ACTOR, ['Content-Type' => 'image/webp', 'X-Content-Sha256' => $digest]),
        415, 'UNSUPPORTED_MEDIA');
    // Set the animation bit on an extended container without asking GD to decode it.
    $chunks = "VP8X\x0a\0\0\0\x02\0\0\0\x01\0\0\0\0\0".substr($bytes, 12);
    $animated = 'RIFF'.pack('V', strlen($chunks) + 4).'WEBP'.$chunks;
    assertError($f->send('/evidence', $animated, ['Content-Type' => 'image/webp']), 415, 'UNSUPPORTED_MEDIA');
})->skip(! gd_info()['WebP Support'], 'The local PHP image was built before WebP support.');
