<?php

namespace Tests\Feature\M3Blackbox;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;
use function Tests\Feature\M5Blackbox\accept;
use function Tests\Feature\M5Blackbox\reject;
use function Tests\Feature\M5Blackbox\room;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/Support.php';

test('M3 §D binds a count review to one saved version across native and draft confirms', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '4')));
    $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '3')]);
    $draft = createDraft(360, 'count', $input);
    $path = '/drafts/'.$draft['id'];
    expect($draft['version'])->toBe(1);
    deny($f, 'POST', "$path/confirm", ['expectedVersion' => 1], 409, 'REVIEW_REQUIRED');
    deny($f, 'POST', "$path/review", ['expectedVersion' => 1], 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    $first = ok(request('POST', "$path/review", ['expectedVersion' => 1], headers: key(8320)));
    $again = ok(request('POST', "$path/review", ['expectedVersion' => 1], headers: key(8321)));
    expect($again)->toEqual($first)->and($f->count('count_session'))->toBe(1);
    expect(onlyRead('/counts/'.$first['countId'])['reviewDigest'])->toBe($first['reviewDigest']);

    $updated = countInput([Fixture::ROOM], [target(Fixture::ROOM, '2')]);
    saveDraft($path, $updated, 1, 8322);
    $old = '/counts/'.$first['countId'].'/confirm';
    deny($f, 'POST', $old, ['reviewDigest' => BAD_DIGEST], 409, 'STALE_VERSION');
    deny($f, 'POST', "$path/confirm", ['expectedVersion' => 2], 409, 'REVIEW_REQUIRED');
    $second = ok(request('POST', "$path/review", ['expectedVersion' => 2], headers: key(8323)));
    expect($second['countId'])->not->toBe($first['countId']);
    $reviewPath = '/counts/'.$second['countId'].'/confirm';
    $body = ['reviewDigest' => $second['reviewDigest']];
    $key = key(8324);
    $posted = ok(request('POST', $reviewPath, $body, headers: $key));
    $saved = onlyRead($path);
    expect($saved['status'])->toBe('posted')->and($saved['eventId'])->toBe($posted['eventId'])
        ->and(balance(Fixture::ROOM)['fit'])->toBe('2');
    $after = $f->snapshot();
    nativeReplay(request('POST', $reviewPath, $body, headers: $key), $posted);
    expect($f->snapshot())->toBe($after);
    deny($f, 'POST', "$path/confirm", ['expectedVersion' => 2], 409, 'STALE_VERSION');
})->group(WORKFLOWS);

test('M3 §D a fresh native approval inherits count draft binding and a distinct reviewer posts only its current version', function (bool $viaNative): void {
    $f = new Intake;
    $f->native->grant(Fixture::OTHER_ADMIN, ['approve']);
    $f->sql("UPDATE capability SET mode = 'approval' WHERE account_id = ? AND name = 'adjust'", [uid(Fixture::ADMIN)]);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '4')));
    $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '2')]);
    $draft = createDraft(361, 'count', $input);
    $path = '/drafts/'.$draft['id'];
    $preview = ok(request('POST', "$path/review", ['expectedVersion' => 1]));
    $reviewBody = ['expectedVersion' => 1, 'approvalId' => uid(362)];
    if ($viaNative) {
        $proposal = ok(request('POST', '/approvals', ['id' => uid(362), 'command' => 'count_confirm',
            'input' => ['countId' => $preview['countId'], 'reviewDigest' => $preview['reviewDigest']],
        ]));
    } else {
        $proposal = ok(request('POST', "$path/review", $reviewBody, headers: key(8325)));
        $duplicate = ok(request('POST', "$path/review", $reviewBody, headers: key(8326)));
        expect($duplicate)->toEqual($proposal)->and($f->count('approval'))->toBe(1);
        deny($f, 'POST', "$path/review", array_replace($reviewBody, ['approvalId' => uid(363)]), 409, 'STALE_VERSION');
    }
    $approval = '/approvals/'.uid(362);
    $approve = ['basisDigest' => $proposal['basisDigest']];
    expect(onlyRead($approval, Fixture::OTHER_ADMIN)['status'])->toBe('pending');
    deny($f, 'GET', $approval, null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    deny($f, 'POST', "$approval/approve", $approve, 403, 'FORBIDDEN');
    saveDraft($path, $input, 1, 8327);
    deny($f, 'POST', "$approval/approve", ['basisDigest' => BAD_DIGEST], 409, 'STALE_VERSION', actor: Fixture::OTHER_ADMIN);

    $newPreview = ok(request('POST', "$path/review", ['expectedVersion' => 2]));
    expect($newPreview['countId'])->not->toBe($preview['countId']);
    $newProposal = ok(request('POST', "$path/review", ['expectedVersion' => 2, 'approvalId' => uid(364)]));
    $newApproval = '/approvals/'.uid(364);
    $input = ['basisDigest' => $newProposal['basisDigest']];
    $posted = ok(request('POST', "$newApproval/approve", $input, Fixture::OTHER_ADMIN, key(8328)));
    expect(onlyRead($newApproval, Fixture::OTHER_ADMIN)['eventId'])->toBe($posted['eventId'])
        ->and(onlyRead($path)['eventId'])->toBe($posted['eventId'])
        ->and(balance(Fixture::ROOM)['fit'])->toBe('2');
    $snapshot = $f->snapshot();
    nativeReplay(request('POST', "$newApproval/approve", $input, Fixture::OTHER_ADMIN, key(8328)), $posted);
    expect($f->snapshot())->toBe($snapshot);
})->with(['native proposal' => [true], 'draft proposal' => [false]])->group(WORKFLOWS);

test('M3 §D and §K native count and approval finalizers serialize against a linked draft edit', function (bool $editFirst, bool $approval): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
        $draft = createDraft(365, 'count', countInput([Fixture::ROOM], [target(Fixture::ROOM, '2')]));
        $path = '/drafts/'.$draft['id'];
        $review = ok(request('POST', "$path/review", ['expectedVersion' => 1]));
        if ($approval) {
            $f->native->grant(Fixture::OTHER_ADMIN, ['approve']);
            $f->sql("UPDATE capability SET mode = 'approval' WHERE account_id = ? AND name = 'adjust'", [uid(Fixture::ADMIN)]);
            $proposal = ok(request('POST', "$path/review", ['expectedVersion' => 1, 'approvalId' => uid(399)]));
            $confirm = Http::native('POST', '/approvals/'.uid(399).'/approve', [
                'basisDigest' => $proposal['basisDigest'],
            ], Fixture::OTHER_ADMIN, key(8329));
        } else {
            $confirm = Http::native('POST', '/counts/'.$review['countId'].'/confirm', [
                'reviewDigest' => $review['reviewDigest'],
            ], headers: key(8329));
        }
        $edit = Http::native('PUT', $path, ['expectedVersion' => 1,
            'input' => countInput([Fixture::ROOM], [target(Fixture::ROOM, '1')]),
        ], headers: key(8330));
        $snapshot = $f->snapshot();
        [$first, $second] = $editFirst ? [$edit, $confirm] : [$confirm, $edit];
        [$winner, $loser] = (new Barrier(8304))->compete($first, $second, function () use ($f, $snapshot): void {
            expect($f->snapshot())->toBe($snapshot);
        });
        accept($winner, $editFirst ? 200 : 201);
        reject($loser, 409, 'STALE_VERSION');
        expect(onlyRead($path)['status'])->toBe($editFirst ? 'draft' : 'posted')
            ->and(balance(Fixture::ROOM)['fit'])->toBe($editFirst ? '3' : '2');
    }
})->with([
    'edit before direct confirm' => [true, false], 'direct confirm before edit' => [false, false],
    'edit before distinct approval' => [true, true], 'distinct approval before edit' => [false, true],
])->group(WORKFLOWS);

test('M3 §A and §D draft cursors bind their actor and exclude a removed or hidden document', function (): void {
    $f = new Intake;
    createDraft(366, 'receipt', receipt(Fixture::ROOM));
    createDraft(367, 'receipt', receipt(Fixture::OTHER_ROOM));
    $first = onlyRead('/drafts?limit=1');
    expect(array_column($first['rows'], 'id'))->toBe([uid(367)]);
    expect($first['nextCursor'])->toBeString();
    $next = '/drafts?limit=1&cursor='.rawurlencode($first['nextCursor']);
    expect(array_column(onlyRead($next)['rows'], 'id'))->toBe([uid(366)]);
    deny($f, 'GET', $next, null, 422, 'INVALID_FIELD', '/cursor', Fixture::OTHER_ADMIN);
    deny($f, 'GET', '/drafts/'.uid(366), null, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    ok(request('DELETE', '/drafts/'.uid(367), ['expectedVersion' => 1]), 200);
    deny($f, 'GET', '/drafts/'.uid(367), null, 404, 'NOT_FOUND');
    expect(array_column(onlyRead('/drafts')['rows'], 'id'))->toBe([uid(366)]);
    $f->sql("INSERT INTO capability VALUES (?, 'read', ?, 'deny')", [uid(Fixture::ADMIN), uid(Fixture::ROOM)]);
    expect(onlyRead('/drafts')['rows'])->toBe([]);
})->group(WORKFLOWS);

test('M3 §E and D-067 retain append-only private signed originals and recheck attachment scope', function (): void {
    $f = new Intake;
    $body = receipt(Fixture::ROOM, qty: '2');
    $body['lines'][] = line(Fixture::PLAIN, '3') + ['to' => uid(Fixture::OTHER_ROOM)];
    $receipt = ok(request('POST', '/receipts', $body));
    $path = '/events/'.$receipt['eventId'].'/signed-evidence';
    $first = upload(1, Fixture::ADMIN, 8331);
    $key = key(8332);
    $f->sql("INSERT INTO capability VALUES (?, 'attach', ?, 'approval')", [uid(Fixture::ADMIN), uid(Fixture::OTHER_ROOM)]);
    deny($f, 'POST', $path, $first, 403, 'FORBIDDEN', headers: $key);
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'attach' AND place_id = ?", [uid(Fixture::ADMIN), uid(Fixture::OTHER_ROOM)]);
    $before = totals($f);
    $savedFirst = ok(request('POST', $path, $first, headers: $key));
    $after = $f->snapshot();
    nativeReplay(request('POST', $path, $first, headers: $key), $savedFirst);
    expect($f->snapshot())->toBe($after);

    $duplicate = upload(1, Fixture::ADMIN, 8333);
    deny($f, 'POST', $path, $duplicate, 409, 'IDENTITY_CONFLICT', '/uploadId');
    $second = upload(2, Fixture::ADMIN, 8334);
    deny($f, 'POST', $path, $second, 409, 'FILE_REQUIRED', '/uploadId', headers: clock('2026-10-18T16:00:00.000000Z'));
    $savedSecond = ok(request('POST', $path, $second, headers: key(8335)));
    expect($f->count('attachment'))->toBe(2)->and($f->count('event'))->toBe($before['event'])
        ->and($f->count('stock_delta'))->toBe($before['stock_delta']);
    assertOriginal($savedFirst['attachmentId'], 1, Fixture::OTHER_ADMIN);
    assertOriginal($savedSecond['attachmentId'], 2, Fixture::ADMIN);
    deny($f, 'GET', '/attachments/'.$savedFirst['attachmentId'].'/original', null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    $fresh = upload(3, Fixture::ADMIN, 8336);
    $inverse = reverse($receipt['eventId']);
    deny($f, 'POST', $path, $fresh, 409, 'DEPENDENCY');
    deny($f, 'POST', '/events/'.$inverse['eventId'].'/signed-evidence', $fresh, 409, 'DEPENDENCY');
    assertOriginal($savedFirst['attachmentId'], 1, Fixture::ADMIN);
    assertOriginal($savedSecond['attachmentId'], 2, Fixture::ADMIN);
})->group(WORKFLOWS);

test('M3 §G readiness distinguishes empty opening, grant loss and hidden covered scope', function (): void {
    $f = new Intake;
    $path = '/rooms/'.uid(Intake::ROOM).'/go-live-status';
    $before = onlyRead($path);
    expect($before['hasOpening'])->toBeFalse();
    $f->nativeOpening(room(Intake::ROOM));
    $ready = onlyRead($path);
    expect($ready['hasOpening'])->toBeTrue()->and($ready['canGoLive'])->toBeTrue();
    expect(onlyRead($path, Fixture::WEST)['canGoLive'])->toBeFalse();
    $f->sql("INSERT INTO capability VALUES (?, 'read', ?, 'deny')", [uid(Fixture::ADMIN), uid(Intake::SHELF)]);
    deny($f, 'GET', $path, null, 404, 'NOT_FOUND');
})->group(WORKFLOWS);

test('M3 §A and §E history omits partially hidden records before paging and hides their record detail', function (): void {
    $f = new Intake;
    $visible = ok(request('POST', '/receipts', receipt(Fixture::ROOM)));
    $mixed = receipt(Fixture::ROOM);
    $mixed['lines'][] = line(Fixture::PLAIN, '1') + ['to' => uid(Fixture::OTHER_ROOM)];
    $hidden = ok(request('POST', '/receipts', $mixed, headers: clock(NEXT)));
    $result = onlyRead('/events?limit=1', Fixture::WEST);
    expect(array_column($result['rows'], 'eventId'))->toBe([$visible['eventId']])
        ->and($result['nextCursor'])->toBeNull();
    $record = onlyRead('/events/'.$visible['eventId'].'/record', Fixture::WEST);
    expect($record['posted'])->toEqual($visible)->and($record['state'])->toBe('posted')
        ->and($record['actorId'])->toBe(uid(Fixture::ADMIN));
    deny($f, 'GET', '/events/'.$hidden['eventId'].'/record', null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    deny($f, 'GET', '/events?placeId='.uid(Fixture::OTHER_ROOM), null, 404, 'NOT_FOUND', actor: Fixture::WEST);
})->group(WORKFLOWS);

test('M3 §B damage queue exposes outstanding arrivals and scopes explicit filters', function (): void {
    $f = new Intake;
    $f->native->grant(Fixture::ADMIN, ['damage', 'repair']);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    $scope = ['from' => uid(Fixture::ROOM), 'to' => uid(Fixture::ROOM)];
    $damage = ok(request('POST', '/damage', ['lines' => [line(Fixture::PLAIN, '3') + $scope]]));
    $arrival = (string) $f->sql('SELECT id FROM stock_delta WHERE event_id = ? AND qty > 0', [$damage['eventId']])[0]['id'];
    $repair = line(Fixture::PLAIN, '1') + $scope;
    $repair['allocations'][0]['damageFrom'] = [['deltaId' => $arrival, 'qty' => '1']];
    ok(request('POST', '/repairs', ['lines' => [$repair]]));
    $list = '/damage/pending?placeId='.uid(Fixture::ROOM);
    $result = onlyRead($list, Fixture::WEST);
    expect($result['rows'])->toHaveCount(1);
    expect($result['rows'][0]['arrivalDeltaId'])->toBe($arrival)
        ->and($result['rows'][0]['arrivalEventId'])->toBe($damage['eventId'])
        ->and($result['rows'][0]['remaining'])->toBe('2')->and($result['nextCursor'])->toBeNull();
    deny($f, 'GET', $list, null, 404, 'NOT_FOUND', actor: Fixture::EAST);
})->group(WORKFLOWS);

test('M3 §C loan lists keep an empty deadline and scope before filtering and paging', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '2')));
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, qty: '2')));
    $visible = ok(request('POST', '/loans', checkout(Fixture::ROOM, '1', 396)));
    $hidden = ok(request('POST', '/loans', checkout(Fixture::OTHER_ROOM, '1', 397, '2026-10-20'), headers: clock(NEXT)));
    $result = onlyRead('/loans?limit=1', Fixture::WEST);
    expect(array_column($result['rows'], 'checkoutId'))->toBe([$visible['eventId']])
        ->and($result['rows'][0]['dueOn'])->toBeNull()->and($result['nextCursor'])->toBeNull();
    expect(onlyRead('/loans/'.$visible['eventId'], Fixture::WEST)['dueOn'])->toBeNull();
    deny($f, 'GET', '/loans/'.$hidden['eventId'], null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    expect(onlyRead('/loans?status=settled', Fixture::WEST)['rows'])->toBe([]);
})->group(WORKFLOWS);

test('M3 §F queued print results stay requester-only and lose access with their source document', function (): void {
    $f = new Intake;
    $draft = createDraft(398, 'receipt', receipt(Fixture::ROOM));
    $body = ['kind' => 'draft', 'id' => $draft['id'], 'expectedVersion' => 1, 'reviewDigest' => null];
    $key = key(8349);
    deny($f, 'POST', '/print-jobs', $body, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    deny($f, 'POST', '/print-jobs', array_replace($body, ['expectedVersion' => 2]), 409, 'STALE_VERSION', headers: $key);
    $before = totals($f);
    $queued = ok(request('POST', '/print-jobs', $body, headers: $key), 202);
    $path = '/print-jobs/'.$queued['id'];
    expect(onlyRead($path))->toEqual(['id' => $queued['id'], 'status' => 'queued', 'errorCode' => null]);
    deny($f, 'GET', "$path/pdf", null, 409, 'FILE_PENDING');
    deny($f, 'GET', $path, null, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    expect(totals($f)['outbox'])->toBe($before['outbox'] + 1)
        ->and(totals($f)['request_receipt'])->toBe($before['request_receipt'] + 1);
    $f->sql("INSERT INTO capability VALUES (?, 'read', ?, 'deny')", [uid(Fixture::ADMIN), uid(Fixture::ROOM)]);
    deny($f, 'GET', $path, null, 404, 'NOT_FOUND');
    deny($f, 'GET', "$path/pdf", null, 404, 'NOT_FOUND');
})->group(WORKFLOWS);

test('M3 §E and §K a retained damage draft races leaf deletion in both orders and survives logical removal', function (bool $deleteFirst): void {
    $probe = new Intake;
    $probe->native->grant(Fixture::ADMIN, ['damage']);
    $input = ['lines' => [line(Fixture::PLAIN, '1') + ['from' => uid(Fixture::ROOM), 'to' => uid(Fixture::SHELF)]]];
    // Fail on the draft contract before waiting for a writer that cannot reach the gate.
    createDraft(400, 'damage', $input);

    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        $f->native->grant(Fixture::WEST, ['damage'], Fixture::ROOM);
        $draft = Http::native('POST', '/drafts', ['id' => uid(400), 'kind' => 'damage', 'input' => $input], Fixture::WEST, key(8350));
        $place = '/places/'.uid(Fixture::SHELF);
        $delete = Http::native('DELETE', $place, ['expectedRevision' => 0], Fixture::ADMIN, key(8351));
        $before = $f->snapshot();
        [$first, $second] = $deleteFirst ? [$delete, $draft] : [$draft, $delete];
        [$winner, $loser] = (new Barrier(8306))->compete($first, $second, function () use ($f, $before): void {
            expect($f->snapshot())->toBe($before);
        });
        accept($winner, $deleteFirst ? 200 : 201);
        reject($loser, $deleteFirst ? 404 : 409, $deleteFirst ? 'NOT_FOUND' : 'REFERENCE_IN_USE');
        expect($f->count('request_receipt'))->toBe(1)->and($f->count('event'))->toBe(0);
        if (! $deleteFirst) {
            $path = '/drafts/'.uid(400);
            deny($f, 'GET', $path, null, 404, 'NOT_FOUND');
            ok(request('DELETE', $path, ['expectedVersion' => 1], Fixture::WEST), 200);
            deny($f, 'GET', $path, null, 404, 'NOT_FOUND', actor: Fixture::WEST);
            deny($f, 'DELETE', $place, ['expectedRevision' => 0], 409, 'REFERENCE_IN_USE', headers: key(8351));
        }
    }
})->with(['delete first' => [true], 'draft first' => [false]])->group(WORKFLOWS);
