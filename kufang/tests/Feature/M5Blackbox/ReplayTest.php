<?php

namespace Tests\Feature\M5Blackbox;

require_once __DIR__.'/Intake.php';

test('INTK-05 approved normalized replay and committed status write zero across versions and token rotation', function (): void {
    $f = new Intake;
    $plan = plan(640, [
        room(Intake::ROOM, [target(Intake::ROOM, '4'), target(Intake::SHELF, '2')]),
        room(Intake::SECOND),
    ], [change(Intake::ITEM), change(Intake::LOT_ITEM, operation: 'skip', expected: null)]);
    $plan['skips'] = [['rowId' => uid(1000 + Intake::LOT_ITEM), 'reason' => 'Synthetic deferred item']];
    $old = $f->token();
    $body = $f->approved($plan);
    $f->denied('/apply', ['plan' => $plan], 750, 409, 'APPROVAL_REQUIRED');
    $f->denied('/apply', ['plan' => $plan, 'approval' => null], 750, 409, 'APPROVAL_REQUIRED');
    $future = $body;
    $future['approval']['approvedAt'] = Intake::LATER;
    $f->denied('/apply', $future, 750, 422, 'INVALID_TIME', '/approval/approvedAt');
    $changedSkip = $body;
    $changedSkip['plan']['skips'][0]['reason'] = 'A changed skip requires another review';
    $f->denied('/apply', $changedSkip, 750, 409, 'REVIEW_REQUIRED', '/approval/reviewDigest');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
    $first = accept($f->call('POST', '/apply', $body, 750));
    $unchanged = $f->snapshot();
    sameValue(accept($f->call('GET', statusPath($plan)), 200), $first);
    expect($first['reviewDigest'])->toBe($body['approval']['reviewDigest']);
    sameValue($first['skips'], $plan['skips']);
    foreach ($body['approval'] as $member => $value) {
        expect($first['approval'][$member])->toBe($value);
    }

    $normalizedRetry = $body;
    $normalizedRetry['plan']['rooms'][0]['targets'][0]['qty'] = '4.0000';
    $normalizedRetry['plan']['rooms'][0]['targets'] = array_reverse($normalizedRetry['plan']['rooms'][0]['targets']);
    $normalizedRetry['plan']['rooms'] = array_reverse($normalizedRetry['plan']['rooms']);
    $normalizedRetry['approval']['approvedAt'] = '2026-10-12T12:00:00-04:00';
    replayed($f->call('POST', '/apply', $normalizedRetry, 750), $first);
    replayed($f->call('POST', '/apply', $normalizedRetry, 751), $first);
    expect($f->snapshot())->toBe($unchanged);

    $edited = $body;
    $edited['approval']['reference'] = 'different external attestation';
    $f->denied('/apply', $edited, 750, 409, 'KEY_CONFLICT');
    $f->denied('/apply', $edited, 751, 409, 'STALE_VERSION');
    $f->denied('/apply', $body, 750, 404, 'NOT_FOUND', actor: Intake::OPERATOR);
    reject($f->call('GET', statusPath($plan), actor: Intake::OPERATOR), 404, 'NOT_FOUND');

    $later = plan(640, [room(Intake::ROOM, [], 1, $first['rooms'][0]['eventId'])], version: 3, sourceTime: null);
    $second = accept($f->call('POST', '/apply', $f->approved($later), 751));
    expect($second['rooms'][0]['revision'])->toBe(2);
    $skippedVersion = plan(640, [room(Intake::ROOM, [], 2, $second['rooms'][0]['eventId'])], version: 2);
    $f->denied('/apply', $f->approved($skippedVersion), 752, 409, 'STALE_VERSION');
    reject($f->call('GET', statusPath($skippedVersion)), 404, 'NOT_FOUND');

    $f->token(rotate: true);
    $f->operator('intake-token-revoke', ['--id', $old['id']]);
    $beforeRotationReplay = $f->snapshot();
    reject($f->call('GET', statusPath($plan), headers: ['Authorization' => 'Bearer '.$old['credential']]), 401, 'UNAUTHENTICATED');
    sameValue(accept($f->call('GET', statusPath($plan)), 200), $first);
    replayed($f->call('POST', '/apply', $body, 752), $first);
    expect($f->snapshot())->toBe($beforeRotationReplay);
});

test('INTK-05 replay reauthorizes both submitted and retained scopes before revealing conflicts', function (): void {
    $f = new Intake;
    $owner = Intake::LIMITED;
    $f->native->grant($owner, ['commission'], Intake::ROOM);
    $plan = plan(641, [room(Intake::ROOM, [target(Intake::SHELF, '2')])], [change(Intake::ITEM)]);
    $body = $f->approved($plan, $owner);
    $result = accept($f->call('POST', '/apply', $body, 753, $owner));
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'commission'", [uid($owner)]);
    $before = $f->snapshot();
    replayed($f->call('POST', '/apply', $body, 753, $owner), $result);
    replayed($f->call('POST', '/apply', $body, 754, $owner), $result);
    sameValue(accept($f->call('GET', statusPath($plan), actor: $owner), 200), $result);
    expect($f->snapshot())->toBe($before);

    $fresh = plan(642, [room(Intake::ROOM, [], 1, $result['rooms'][0]['eventId'])]);
    $f->denied('/apply', $f->approved($fresh), 754, 403, 'FORBIDDEN', actor: $owner);

    // Retained room is visible, while the changed submission introduces a hidden room.
    $changed = $body;
    $changed['plan']['rooms'] = [room(Intake::SECOND)];
    $f->denied('/apply', $changed, 753, 404, 'NOT_FOUND', actor: $owner);
    $f->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')", [uid($owner), uid(Intake::SHELF)]);
    // Now the submitted room is visible, while an implicit retained leaf is hidden.
    $changed['plan']['rooms'] = [room(Intake::OMITTED)];
    $f->denied('/apply', $changed, 753, 404, 'NOT_FOUND', actor: $owner);
    $f->denied('/apply', $body, 754, 404, 'NOT_FOUND', actor: $owner);
    reject($f->call('GET', statusPath($plan), actor: $owner), 404, 'NOT_FOUND');
});

test('IMP-02 missing approved evidence rolls back both rooms and the catalog and allows a same-key retry', function (): void {
    $f = new Intake;
    $plan = evidenceForRoom(plan(643, [
        room(Intake::ROOM, [target(Intake::ROOM, '2')]),
        room(Intake::SECOND, [target(Intake::SECOND, '3')]),
    ], [change(Intake::ITEM, operation: 'update', values: ['name' => 'Synthetic updated label'])]), Intake::SECOND);
    $preview = $f->preview($plan);
    expect(array_column($preview['findings'], 'code'))->toContain('FILE_REQUIRED');
    $body = attested($plan, $preview['reviewDigest']);
    $f->denied('/apply', $body, 755, 409, 'FILE_REQUIRED', '/plan/evidence/0/digest');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
    $stage = stagePng($f, 756);
    expect([$stage['digest'], $stage['bytes']])->toBe([hash('sha256', png()), strlen(png())]);
    $clean = $f->preview($plan);
    expect($clean['reviewDigest'])->toBe($preview['reviewDigest']);
    expect($clean['findings'])->toBe([]);
    $result = accept($f->call('POST', '/apply', $body, 755));
    expect(array_column($result['rooms'], 'revision'))->toBe([1, 1]);
    expect($f->count('opening_revision'))->toBe(2);
    expect($f->count('intake_plan_version'))->toBe(1);
    expect($f->count('intake_plan_approval'))->toBe(1);
    expect($f->count('attachment'))->toBe(0);
    expect($f->count('outbox'))->toBe(0);
});
