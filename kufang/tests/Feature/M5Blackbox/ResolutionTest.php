<?php

namespace Tests\Feature\M5Blackbox;

require_once __DIR__.'/Intake.php';

/**
 * @return array{original:array<string,mixed>,opening:array<string,mixed>,edit:array<string,mixed>,flagged:array<string,mixed>,verify:array<string,mixed>,uploadId:string}
 */
function seedObservationReview(Intake $f, bool $flag = true): array
{
    $targets = [target(Intake::SECOND, '1', condition: 'damaged'), target(Intake::SECOND, '2')];
    $original = plan(690, [room(Intake::SECOND, $targets)], [change(Intake::ITEM)]);
    $original['collections'] = [['id' => uid(920), 'sourceRef' => 'synthetic resolution collection',
        'name' => 'Synthetic resolution collection', 'placeId' => uid(Intake::SECOND),
        'sourceRevision' => 'source-1', 'deferredReason' => null, 'expectedRevision' => null]];
    foreach ([921, 922] as $id) {
        $original['observations'][] = ['id' => uid($id), 'collectionId' => uid(920), 'sourceRef' => 'synthetic resolution '.$id,
            'sourceRevision' => 'source-1', 'expectedRevision' => null, 'observedAt' => Intake::SOURCE_TIME,
            'sourceText' => ['title' => 'Synthetic observation', 'quantity' => 'two', 'unit' => 'each',
                'countDetail' => '', 'dimensions' => '', 'normalizedDimensions' => '', 'notes' => '',
                'entryNotes' => '', 'expiry' => ''],
            'status' => 'imported', 'reason' => null, 'followUp' => null, 'itemId' => uid(Intake::ITEM),
            'placeId' => uid(Intake::SECOND), 'reviewedTargets' => [$targets[1]['key']]];
    }
    $upload = stagePng($f, 800);
    $original['evidence'] = [['digest' => $upload['digest'], 'bytes' => strlen(png()), 'mediaType' => 'image/png']];
    $original['evidenceLinks'] = [['digest' => $upload['digest'], 'filename' => 'synthetic-observation.png',
        'collectionId' => null, 'observationId' => uid(921), 'roomId' => null]];
    $opening = accept($f->call('POST', '/apply', $f->approved($original), 801));
    sameValue($opening['observations'], [
        ['id' => uid(921), 'revision' => 1, 'status' => 'imported', 'needsReview' => false],
        ['id' => uid(922), 'revision' => 1, 'status' => 'imported', 'needsReview' => false],
    ]);

    $verify = plan(691, [room(Intake::SECOND, $targets, 1, $opening['rooms'][0]['eventId'], 'verify')],
        [change(Intake::ITEM)], sourceTime: null);
    $verify['collections'] = $original['collections'];
    $verify['collections'][0]['expectedRevision'] = 1;
    $verify['observations'] = $original['observations'];
    $verify['observations'][0]['expectedRevision'] = 1;
    $verify['observations'][1]['expectedRevision'] = 1;
    $edit = $flagged = [];
    if ($flag) {
        $edit = $verify;
        array_pop($edit['observations']);
        $edit['observations'][0]['sourceRevision'] = 'source-2';
        $edit['observations'][0]['sourceText']['quantity'] = 'five, unreviewed';
        $flagged = accept($f->call('POST', '/apply', $f->approved($edit), 802));
        sameValue($flagged['observations'], [['id' => uid(921), 'revision' => 2, 'status' => 'imported', 'needsReview' => true]]);

        $verify = plan(692, $edit['rooms'], $edit['catalog'], sourceTime: null);
        $verify['collections'] = $edit['collections'];
        $verify['observations'] = $edit['observations'];
        $verify['observations'][0]['expectedRevision'] = 2;
    }

    return ['original' => $original, 'opening' => $opening, 'edit' => $edit, 'flagged' => $flagged,
        'verify' => $verify, 'uploadId' => $upload['uploadId']];
}

test('D-064 clears a flagged observation through :dataset and keeps its old revision and evidence', function (string $action): void {
    $f = new Intake;
    $seed = seedObservationReview($f);
    $resolution = $seed['verify'];
    $resolution['observations'][0]['resolveReview'] = true;
    $oldRows = $resolution['rooms'][0]['targets'];
    $newRows = $action === 'replace' ? [target(Intake::SECOND, '5')] : $oldRows;
    $resolution['rooms'][0]['action'] = $action;
    $resolution['rooms'][0]['targets'] = $newRows;
    $oldEvent = $seed['opening']['rooms'][0]['eventId'];
    $archived = fn () => $f->sql('SELECT to_jsonb(v)::text AS record FROM intake_plan_version v WHERE plan_id IN (?, ?) ORDER BY plan_id',
        [$seed['original']['planId'], $seed['edit']['planId']]);
    $historicalRecords = $archived();
    expect($historicalRecords)->toHaveCount(2);

    // Only the original observation revision linked these bytes. Expire the separate upload stage.
    $f->sql('UPDATE staged_upload SET expires_at = ? WHERE id = ?', [Intake::SOURCE_TIME, $seed['uploadId']]);
    $preview = $f->preview($resolution);
    expect($preview['findings'])->toBe([]);
    $approved = attested($resolution, $preview['reviewDigest']);
    $f->denied('/apply', ['plan' => $resolution], 803, 409, 'APPROVAL_REQUIRED');
    $before = $f->snapshot();
    $result = accept($f->call('POST', '/apply', $approved, 803));
    $after = $f->snapshot();
    sameValue($result['observations'], [['id' => uid(921), 'revision' => 3, 'status' => 'imported', 'needsReview' => false]]);
    $posted = $result['rooms'][0];

    if ($action === 'verify') {
        sameValue($posted, ['roomId' => uid(Intake::SECOND), 'revision' => 1, 'outcome' => 'unchanged', 'eventId' => null,
            'effectiveAt' => null, 'reviewedOpeningAt' => Intake::SOURCE_TIME,
            'beforeDigest' => digest($oldRows), 'targetDigest' => digest($oldRows)]);
        foreach (['event', 'event_place', 'opening_revision', 'holding', 'stock_delta', 'place'] as $table) {
            expect($after['kufang.'.$table])->toBe($before['kufang.'.$table]);
        }
    } else {
        expect($after['kufang.event']['count'])->toBe($before['kufang.event']['count'] + 1);
        expect($posted['eventId'])->toBeString();
        expect($posted['eventId'])->not->toBe($oldEvent);
        sameValue($posted, ['roomId' => uid(Intake::SECOND), 'revision' => 2, 'outcome' => 'replace', 'eventId' => $posted['eventId'],
            'effectiveAt' => Intake::CLOCK, 'reviewedOpeningAt' => Intake::SOURCE_TIME,
            'beforeDigest' => digest($oldRows), 'targetDigest' => digest($newRows)]);
        $f->openingHistory($posted['eventId'], Intake::SECOND, 1, $oldRows, $newRows, [Intake::SECOND]);
        expect(array_column($f->native->legs($posted['eventId']), 'qty', 'condition'))->toEqual(['damaged' => '-1', 'fit' => '3']);
    }
    $f->openingHistory($oldEvent, Intake::SECOND, 0, [], $oldRows, [Intake::SECOND]);
    $basis = $f->basis([Intake::SECOND])['rooms'][0];
    sameValue($basis['targets'], $newRows);
    expect([$basis['revision'], $basis['openingEventId']])->toBe([$posted['revision'], $posted['eventId'] ?? $oldEvent]);
    $sourceBasis = accept($f->call('POST', '/basis', ['roomIds' => [], 'catalog' => [], 'observationIds' => [uid(921)],
        'collectionIds' => [], 'covers' => []]), 200);
    sameValue($sourceBasis['observations'], [['id' => uid(921), 'revision' => 3, 'sourceRevision' => 'source-2']]);
    sameValue(accept($f->call('GET', statusPath($seed['original'])), 200), $seed['opening']);
    sameValue(accept($f->call('GET', statusPath($seed['edit'])), 200), $seed['flagged']);
    expect($archived())->toBe($historicalRecords);

    $reuse = evidenceForRoom(plan(693, [
        room(Intake::SECOND, $newRows, $basis['revision'], $basis['openingEventId'], 'verify'),
    ], [change(Intake::ITEM)], sourceTime: null), Intake::SECOND);
    $reusePreview = $f->preview($reuse);
    expect($reusePreview['findings'])->toBe([]);
    accept($f->call('POST', '/apply', attested($reuse, $reusePreview['reviewDigest']), 804));
})->with(['matching verify' => 'verify', 'complete replacement' => 'replace']);

test('D-064 denies resolution of an unflagged observation at its submitted index', function (): void {
    $f = new Intake;
    $plan = seedObservationReview($f, flag: false)['verify'];
    $plan['observations'] = array_reverse($plan['observations']);
    expect($f->preview($plan)['findings'])->toBe([]);
    $plan['observations'][1]['resolveReview'] = true;
    $preview = $f->preview($plan);
    sameValue($preview['findings'], [['severity' => 'blocker', 'code' => 'INVALID_FIELD', 'field' => '/observations/1/resolveReview']]);
    $f->denied('/apply', attested($plan, $preview['reviewDigest']), 805, 422, 'INVALID_FIELD', '/plan/observations/1/resolveReview');
});

test('D-064 denies a flagged observation resolution without an eligible reviewed mapping', function (): void {
    $f = new Intake;
    $plan = seedObservationReview($f)['verify'];
    $plan['observations'][0]['status'] = 'photo-only';
    $plan['observations'][0]['reviewedTargets'] = [];
    expect($f->preview($plan)['findings'])->toBe([]);
    $plan['observations'][0]['resolveReview'] = true;
    $preview = $f->preview($plan);
    sameValue($preview['findings'], [['severity' => 'blocker', 'code' => 'INVALID_FIELD', 'field' => '/observations/0/resolveReview']]);
    $f->denied('/apply', attested($plan, $preview['reviewDigest']), 806, 422, 'INVALID_FIELD', '/plan/observations/0/resolveReview');
});

test('D-064 stale observation revision takes precedence over an invalid resolution', function (): void {
    $f = new Intake;
    $current = seedObservationReview($f)['verify'];
    $current['observations'][0]['status'] = 'photo-only';
    $current['observations'][0]['reviewedTargets'] = [];
    $current['observations'][0]['resolveReview'] = true;
    $f->denied('/apply', attested($current), 807, 422, 'INVALID_FIELD', '/plan/observations/0/resolveReview');

    $stale = $current;
    $stale['observations'][0]['expectedRevision'] = 1;
    $f->denied('/apply', attested($stale), 807, 409, 'STALE_VERSION');
});

test('D-064 omitted and false resolveReview share a normalized digest and true requires new approval', function (): void {
    $f = new Intake;
    $omitted = seedObservationReview($f)['verify'];
    $explicit = $omitted;
    $explicit['observations'][0]['resolveReview'] = false;
    $resolve = $explicit;
    $resolve['observations'][0]['resolveReview'] = true;

    $omittedPreview = $f->preview($omitted);
    $explicitPreview = $f->preview($explicit);
    $resolvePreview = $f->preview($resolve);
    expect($omittedPreview['findings'])->toBe([]);
    expect($explicitPreview['findings'])->toBe([]);
    expect($resolvePreview['findings'])->toBe([]);
    $digest = digest(['schemaVersion' => 1, 'plan' => $explicit]);
    expect($omittedPreview['reviewDigest'])->toBe($digest);
    expect($explicitPreview['reviewDigest'])->toBe($digest);
    expect($resolvePreview['reviewDigest'])->toBe(digest(['schemaVersion' => 1, 'plan' => $resolve]));
    expect($resolvePreview['reviewDigest'])->not->toBe($digest);
    $f->denied('/apply', attested($resolve, $digest), 808, 409, 'REVIEW_REQUIRED', '/approval/reviewDigest');

    $accepted = accept($f->call('POST', '/apply', attested($omitted, $digest), 808));
    sameValue($accepted['observations'], [['id' => uid(921), 'revision' => 2, 'status' => 'imported', 'needsReview' => true]]);
    $beforeReplay = $f->snapshot();
    replayed($f->call('POST', '/apply', attested($explicit, $digest), 808), $accepted);
    expect($f->snapshot())->toBe($beforeReplay);
});

test('D-064 approving a metadata-only edit without resolveReview retains the existing flag', function (): void {
    $f = new Intake;
    $edit = seedObservationReview($f)['verify'];
    $edit['observations'][0]['sourceRevision'] = 'source-3';
    $edit['observations'][0]['sourceText']['notes'] = 'Synthetic follow-up notes';
    $approved = $f->approved($edit);
    $before = $f->snapshot();
    $result = accept($f->call('POST', '/apply', $approved, 809));
    sameValue($result['observations'], [['id' => uid(921), 'revision' => 3, 'status' => 'imported', 'needsReview' => true]]);
    $after = $f->snapshot();
    foreach (['event', 'event_place', 'opening_revision', 'holding', 'stock_delta', 'place'] as $table) {
        expect($after['kufang.'.$table])->toBe($before['kufang.'.$table]);
    }
});
