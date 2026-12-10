<?php

namespace Tests\Feature\M3Blackbox;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M5Blackbox\accept;
use function Tests\Feature\M5Blackbox\attested;
use function Tests\Feature\M5Blackbox\change;
use function Tests\Feature\M5Blackbox\digest;
use function Tests\Feature\M5Blackbox\plan;
use function Tests\Feature\M5Blackbox\reject;
use function Tests\Feature\M5Blackbox\replayed;
use function Tests\Feature\M5Blackbox\room;
use function Tests\Feature\M5Blackbox\sameValue;
use function Tests\Feature\M5Blackbox\statusPath;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../M4Blackbox/Support.php';

/** @param list<int> $rooms
 * @param  list<int>  $places
 * @return array<string,mixed>
 */
function transactionBasis(Intake $f, array $rooms, array $places, int $actor = Fixture::ADMIN): array
{
    $spec = $f->spec('POST', '/basis', ['schemaVersion' => 2,
        'roomIds' => array_map(uid(...), $rooms), 'placeIds' => array_map(uid(...), $places),
        'catalog' => [], 'observationIds' => [], 'collectionIds' => [], 'covers' => [],
    ], actor: $actor);
    $before = $f->snapshot();
    $result = accept(Http::send($spec), 200);
    expect($f->snapshot())->toBe($before);

    return $result;
}

/** @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function operation(int $id, string $kind, array $input, ?string $basisDigest = null): array
{
    return ['id' => uid($id), 'kind' => $kind, 'input' => $input, 'basisDigest' => $basisDigest];
}

/** @param array<string,mixed> $basis
 * @param  list<array<string,mixed>>  $operations
 * @param  list<array<string,mixed>>  $catalog
 * @return array<string,mixed>
 */
function transactionPlan(int $id, array $basis, array $operations, array $catalog): array
{
    $plan = plan($id, catalog: $catalog);
    unset($plan['rooms']);
    $plan['schemaVersion'] = 2;
    $plan['mode'] = 'transaction';
    $plan['roomBasis'] = array_map(static fn (array $row): array => array_diff_key($row, ['phase' => true]), $basis['roomBasis']);
    $plan['placeBasis'] = $basis['placeBasis'];
    $plan['operations'] = $operations;

    return $plan;
}

/** @param array<string,mixed> $plan
 * @return array{array<string,mixed>,array<string,mixed>,array<string,mixed>}
 */
function reviewTransaction(Intake $f, array $plan, int $actor = Fixture::ADMIN): array
{
    $first = $f->preview($plan, $actor);
    expect($first['reviewDigest'])->toBeNull()->and($first['findings'])->toBe([]);
    expect(array_column($first['operations'], 'id'))->toBe(array_column($plan['operations'], 'id'));
    foreach ($plan['operations'] as $index => &$operation) {
        $proposed = $first['operations'][$index];
        expect($proposed['basisDigest'])->toMatch('/^[0-9a-f]{64}$/D');
        $operation['basisDigest'] = $proposed['basisDigest'];
    }
    unset($operation);
    $final = $f->preview($plan, $actor);
    expect($final['reviewDigest'])->toMatch('/^[0-9a-f]{64}$/D')->and($final['findings'])->toBe([]);
    sameValue($final['operations'], $first['operations']);

    return [$plan, attested($plan, $final['reviewDigest']), $final];
}

/** @param array<string,mixed> $plan
 * @return array<string,mixed>
 */
function syntheticAttestation(array $plan): array
{
    // For a denied request before the approval stage, use syntactically valid digest placeholders.
    return attested($plan, BAD_DIGEST);
}

test('M7 operator operation lineage matches the committed event and disappears with a hidden endpoint', function (): void {
    $fixture = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    $basis = transactionBasis($fixture, [Fixture::ROOM], [Fixture::ROOM, Fixture::SHELF]);
    $plan = transactionPlan(420, $basis, [
        operation(421, 'transfer', transfer(Fixture::ROOM, Fixture::SHELF, '1')),
    ], [change(Fixture::PLAIN)]);
    $place = uid(Fixture::SHELF);
    $item = uid(Fixture::PLAIN);
    $plan['collections'] = [[
        'id' => uid(422), 'sourceRef' => 'synthetic operation collection', 'name' => 'Synthetic operation collection',
        'placeId' => $place, 'sourceRevision' => 'first', 'expectedRevision' => null, 'deferredReason' => null,
    ]];
    $plan['observations'] = [[
        'id' => uid(423), 'collectionId' => uid(422), 'sourceRef' => 'synthetic operation observation',
        'sourceRevision' => 'first', 'expectedRevision' => null, 'observedAt' => null, 'status' => 'imported',
        'reason' => null, 'followUp' => null, 'itemId' => $item, 'placeId' => $place,
        'sourceText' => ['title' => 'Synthetic operation observation'], 'reviewedTargets' => [target(Fixture::SHELF, '1')['key']],
    ]];
    [, $approved] = reviewTransaction($fixture, $plan);
    $posted = accept($fixture->call('POST', '/apply', $approved, 8420))['operations'][0];
    $event = '/events/'.$posted['eventId'];
    $path = '/operator/intake-evidence/event/'.$posted['eventId'];
    expect(get($path, actor: Fixture::WEST)['rows'])->toBe([[
        'observationId' => uid(423), 'revision' => 1, 'sourceClass' => 'operation',
        'effectiveAt' => $posted['effectiveAt'], 'eventHref' => $event,
    ]]);
    expect(array_column(get('/operator/items/'.$item, actor: Fixture::WEST)['links'], 'href'))->toContain($event);
    $fixture->sql("INSERT INTO capability (account_id, name, place_id, mode) VALUES (?, 'read', ?, 'deny')",
        [uid(Fixture::WEST), uid(Fixture::SHELF)]);
    error(request('GET', $path, actor: Fixture::WEST), 404, 'NOT_FOUND');
    expect(in_array($event, array_column(get('/operator/items/'.$item, actor: Fixture::WEST)['links'], 'href'), true))->toBeFalse();
})->group(INTAKE_V2);

test('M3 §H plans transfer lot issue and recount in submitted order and atomically publishes one v2 result', function (): void {
    $f = new Intake;
    ok(request('POST', '/lots', lot(370, '2026-11-01', '2026-11-01')));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '6')));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '4', [allocation('4', 370)])));
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, qty: '9')));
    $basis = transactionBasis($f, [Fixture::ROOM], [Fixture::SHELF, Fixture::ROOM]);
    expect(array_column($basis['roomBasis'], 'phase'))->toBe(['live'])
        ->and(array_column($basis['placeBasis'], 'placeId'))->toBe([uid(Fixture::ROOM), uid(Fixture::SHELF)]);
    $transfer = transfer(Fixture::ROOM, Fixture::SHELF, '2');
    $count = countInput([Fixture::SHELF], [target(Fixture::SHELF, '3')]);
    $plan = transactionPlan(371, $basis, [
        operation(374, 'transfer', $transfer),
        operation(373, 'lot_issue', issue(Fixture::ROOM, '1', Fixture::LOT, 370)),
        operation(372, 'recount', $count),
    ], [change(Fixture::PLAIN), change(Fixture::LOT), change(370, 'lot')]);
    [$pinned, $body, $review] = reviewTransaction($f, $plan);

    $roomKey = target(Fixture::ROOM, '0')['key'];
    $shelfKey = target(Fixture::SHELF, '0')['key'];
    $transferReview = $review['operations'][0]['review'];
    $expected = [
        'scope' => $basis['placeBasis'],
        'time' => ['effectiveAt' => null, 'explicitBackdate' => false],
        'before' => ['holdings' => [
            ['key' => $roomKey, 'qty' => '6', 'lotRevision' => null],
            ['key' => $shelfKey, 'qty' => '0', 'lotRevision' => null],
        ], 'damageSources' => [], 'countRows' => []],
        'effects' => ['legs' => [
            ['key' => $roomKey, 'delta' => '-2', 'damageFrom' => [], 'factor' => '1'],
            ['key' => $shelfKey, 'delta' => '2', 'damageFrom' => [], 'factor' => '1'],
        ], 'countBoundary' => [], 'expiredLotIds' => []],
    ];
    sameValue($transferReview, $expected);
    $transfer += ['effectiveAt' => null, 'note' => null, 'replacesCorrectionId' => null];
    $transfer['lines'][0]['allocations'][0]['damageFrom'] = [];
    expect($pinned['operations'][0]['basisDigest'])->toBe(digest([
        'id' => uid(374), 'kind' => 'transfer', 'input' => $transfer,
    ] + $expected));
    $countReview = $review['operations'][2]['review'];
    expect($countReview['before']['countRows'][0]['baseline'])->toBe('2');
    expect($countReview['effects']['countBoundary'])->toBe([uid(Fixture::SHELF)])
        ->and(array_column($countReview['effects']['legs'], 'delta'))->toBe(['1']);

    $oldBearer = $f->token();
    $f->token(Fixture::OTHER_ADMIN);
    $before = totals($f);
    $f->denied('/apply', $body, 8340, 503, 'RETRYABLE', headers: ['X-P3A-Fault' => 'rollback-before-commit']);
    reject($f->call('GET', statusPath($pinned)), 404, 'NOT_FOUND');
    $gate = 8305;
    $barrier = new Barrier($gate);
    $result = $barrier->hold(function () use ($f, $barrier, $body, $pinned, $gate): array {
        $socket = Http::dispatch($f->spec('POST', '/apply', $body, 8340), ['X-P3A-Gate-After-Commit' => (string) $gate]);
        try {
            $barrier->pid();

            return accept($f->call('GET', statusPath($pinned)), 200);
        } finally {
            // Simulate losing the acknowledgement without discarding the committed result.
            fclose($socket);
        }
    });
    expect(array_column($result['operations'], 'id'))->toBe([uid(374), uid(373), uid(372)])
        ->and(array_column($result['operations'], 'countId'))->toBe([null, null, uid(372)])
        ->and(array_column($result['operations'], 'basisDigest'))->toBe(array_column($pinned['operations'], 'basisDigest'));
    expect($result['reviewDigest'])->toBe($body['approval']['reviewDigest']);
    foreach ($result['operations'] as $index => $row) {
        expect(array_column($f->native->legs($row['eventId']), 'qty'))->toBe([['-2', '2'], ['-1'], ['1']][$index]);
    }
    $after = totals($f);
    expect($after['event'])->toBe($before['event'] + 3)->and($after['stock_delta'])->toBe($before['stock_delta'] + 4)
        ->and($after['request_receipt'])->toBe($before['request_receipt'] + 1)->and($after['outbox'])->toBe($before['outbox'] + 3);
    $notices = $f->sql("SELECT payload->>'source' AS source FROM outbox WHERE topic = 'notification_fanout' AND payload->>'source' IN (?, ?, ?)",
        array_column($result['operations'], 'eventId'));
    expect(array_column($notices, 'source'))->toEqualCanonicalizing(array_column($result['operations'], 'eventId'));
    $plain = onlyRead('/holdings?itemId='.uid(Fixture::PLAIN))['rows'];
    expect(array_column($plain, 'qty', 'placeId'))->toBe([
        uid(Fixture::ROOM) => '4', uid(Fixture::SHELF) => '3', uid(Fixture::OTHER_ROOM) => '9',
    ]);
    expect(balance(Fixture::ROOM, Fixture::LOT)['fit'])->toBe('3');

    sameValue(accept($f->call('GET', statusPath($pinned)), 200), $result);
    reject($f->call('GET', statusPath($pinned), actor: Fixture::OTHER_ADMIN), 404, 'NOT_FOUND');
    $changed = $body;
    $changed['approval']['reference'] = 'different synthetic attestation';
    $f->denied('/apply', $changed, 8340, 409, 'KEY_CONFLICT');
    $f->token(rotate: true);
    $f->operator('intake-token-revoke', ['--id', $oldBearer['id']]);
    reject($f->call('GET', statusPath($pinned), headers: ['Authorization' => 'Bearer '.$oldBearer['credential']]), 401, 'UNAUTHENTICATED');
    $snapshot = $f->snapshot();
    replayed($f->call('POST', '/apply', $body, 8340), $result);
    expect($f->snapshot())->toBe($snapshot);
    $f->sql("INSERT INTO capability VALUES (?, 'read', ?, 'deny')", [uid(Fixture::ADMIN), uid(Fixture::SHELF)]);
    $f->denied('/apply', $changed, 8340, 404, 'NOT_FOUND');
    reject($f->call('GET', statusPath($pinned)), 404, 'NOT_FOUND');
})->group(INTAKE_V2);

test('M3 §H rejects a serial transfer at its submitted allocation without applying the preceding supported line', function (): void {
    $f = new Intake;
    ok(request('POST', '/units/tracked', ['id' => uid(375), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'S0-SYNTHETIC-375']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 375)])));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    $basis = transactionBasis($f, [Fixture::ROOM], [Fixture::ROOM, Fixture::SHELF]);
    $plan = transactionPlan(376, $basis, [
        operation(377, 'transfer', transfer(Fixture::ROOM, Fixture::SHELF, '1'), BAD_DIGEST),
        operation(378, 'transfer', transfer(Fixture::ROOM, Fixture::SHELF, '1', Fixture::SERIAL, 375), BAD_DIGEST),
    ], [change(Fixture::PLAIN), change(Fixture::SERIAL)]);
    $f->denied('/apply', syntheticAttestation($plan), 8341, 422, 'ALLOCATION_MISMATCH', '/plan/operations/1/input/lines/0/allocations/0');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
    expect(balance(Fixture::ROOM)['fit'])->toBe('3')->and(balance(Fixture::SHELF)['fit'])->toBe('0');
})->group(INTAKE_V2);

test('M3 §H compares exact room and leaf revisions before operation and plan digests', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    $basis = transactionBasis($f, [Fixture::ROOM], [Fixture::ROOM, Fixture::SHELF]);
    $plan = transactionPlan(379, $basis, [operation(380, 'transfer', transfer(Fixture::ROOM, Fixture::SHELF, '1'))],
        [change(Fixture::PLAIN)]);
    [$pinned, $body] = reviewTransaction($f, $plan);
    $body['plan']['operations'][0]['basisDigest'] = BAD_DIGEST;
    $body['approval']['reviewDigest'] = BAD_DIGEST;
    $f->denied('/apply', $body, 8342, 409, 'REVIEW_REQUIRED', '/plan/operations/0/basisDigest');
    foreach (['roomBasis', 'placeBasis'] as $set) {
        $stale = $body;
        $stale['plan'][$set][0]['expectedRevision']++;
        $f->denied('/apply', $stale, 8342, 409, 'STALE_VERSION');
    }
    $f->denied('/apply', ['plan' => $pinned], 8342, 409, 'APPROVAL_REQUIRED');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
})->group(INTAKE_V2);

test('D-067 M3-04 a v2 attestation cannot approve a nonzero recount requiring a distinct account', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    $basis = transactionBasis($f, [Fixture::ROOM], [Fixture::ROOM]);
    $plan = transactionPlan(381, $basis, [
        operation(382, 'recount', countInput([Fixture::ROOM], [target(Fixture::ROOM, '0')])),
    ], [change(Fixture::PLAIN)]);
    [, $body] = reviewTransaction($f, $plan);
    $f->sql("UPDATE capability SET mode = 'approval' WHERE account_id = ? AND name = 'adjust'", [uid(Fixture::ADMIN)]);
    $f->denied('/apply', $body, 8343, 409, 'APPROVAL_REQUIRED');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
    expect($f->count('count_session'))->toBe(0)->and(balance(Fixture::ROOM)['fit'])->toBe('3');

    $plan['operations'][0]['input']['observations'] = [target(Fixture::ROOM, '3')];
    [, $matched] = reviewTransaction($f, $plan);
    $result = accept($f->call('POST', '/apply', $matched, 8343));
    expect($result['operations'][0]['countId'])->toBe(uid(382));
    expect($f->native->legs($result['operations'][0]['eventId']))->toBe([]);
})->group(INTAKE_V2);

test('M3 §G and §H a commissioning v2 pin denies by phase then basis until freshly reviewed live', function (): void {
    $f = new Intake;
    $f->nativeOpening(room(Intake::ROOM, [target(Intake::ROOM, '2')]));
    $basis = transactionBasis($f, [Intake::ROOM], [Intake::ROOM, Intake::SHELF]);
    $operation = operation(384, 'transfer', transfer(Intake::ROOM, Intake::SHELF, '1'), BAD_DIGEST);
    $plan = transactionPlan(383, $basis, [$operation], [change(Fixture::PLAIN)]);
    $f->denied('/apply', syntheticAttestation($plan), 8344, 409, 'ROOM_PHASE');
    $live = ok(request('POST', '/rooms/'.uid(Intake::ROOM).'/go-live', ['expectedRevision' => 1]), 200);
    expect($live['phase'])->toBe('live');
    $f->denied('/apply', syntheticAttestation($plan), 8344, 409, 'STALE_VERSION');
    $legacy = plan(385, [room(Intake::ROOM, [], $live['revision'], $f->basis([Intake::ROOM])['rooms'][0]['openingEventId'])]);
    $f->denied('/apply', attested($legacy), 8345, 409, 'ROOM_PHASE');

    $liveBasis = transactionBasis($f, [Intake::ROOM], [Intake::ROOM, Intake::SHELF]);
    $operation['basisDigest'] = null;
    $livePlan = transactionPlan(383, $liveBasis, [$operation], [change(Fixture::PLAIN)]);
    [, $approved] = reviewTransaction($f, $livePlan);
    $result = accept($f->call('POST', '/apply', $approved, 8344));
    expect(array_column($result['operations'], 'kind'))->toBe(['transfer']);
    expect(balance(Intake::ROOM)['fit'])->toBe('2')->and(balance(Intake::SHELF)['fit'])->toBe('1');
})->group(INTAKE_V2);

test('D-067 M3-05 rejects the v2 resolveReview flag without committing source or stock', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    $basis = transactionBasis($f, [Fixture::ROOM], [Fixture::ROOM, Fixture::SHELF]);
    $plan = transactionPlan(386, $basis, [
        operation(387, 'transfer', transfer(Fixture::ROOM, Fixture::SHELF, '1'), BAD_DIGEST),
    ], [change(Fixture::PLAIN)]);
    $plan['collections'] = [[
        'id' => uid(388), 'sourceRef' => 'synthetic-collection', 'name' => 'Synthetic collection',
        'placeId' => uid(Fixture::SHELF), 'sourceRevision' => 'revision-1', 'expectedRevision' => null, 'deferredReason' => null,
    ]];
    $plan['observations'] = [[
        'id' => uid(389), 'collectionId' => uid(388), 'sourceRef' => 'synthetic-observation', 'sourceRevision' => 'revision-1',
        'expectedRevision' => null, 'observedAt' => null, 'status' => 'imported', 'reason' => null, 'followUp' => null,
        'itemId' => uid(Fixture::PLAIN), 'placeId' => uid(Fixture::SHELF), 'resolveReview' => true,
        'sourceText' => array_fill_keys(['title', 'quantity', 'unit', 'countDetail', 'dimensions',
            'normalizedDimensions', 'notes', 'entryNotes', 'expiry'], 'synthetic fixture text'),
        'reviewedTargets' => [target(Fixture::SHELF, '1')['key']],
    ]];
    $f->denied('/apply', syntheticAttestation($plan), 8346, 422, 'INVALID_FIELD', '/plan/observations/0/resolveReview');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
})->group(INTAKE_V2);

test('M3 §H rechecks server-time lot expiry and lot revision independently of the approved digest', function (): void {
    $f = new Intake;
    ok(request('POST', '/lots', lot(390, '2026-10-15', '2026-10-15')));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '3', [allocation('3', 390)])));
    $basis = transactionBasis($f, [Fixture::ROOM], [Fixture::ROOM]);
    $input = issue(Fixture::ROOM, '1', Fixture::LOT, 390);
    $input['lines'][0]['confirmExpired'] = true;
    $plan = transactionPlan(391, $basis, [operation(392, 'lot_issue', $input)],
        [change(Fixture::LOT), change(390, 'lot')]);
    [, $body] = reviewTransaction($f, $plan);
    $later = clock('2026-10-16T16:00:00.000000Z');
    $f->denied('/apply', $body, 8347, 409, 'REVIEW_REQUIRED', '/plan/operations/0/basisDigest', headers: $later);
    $unconfirmed = $body;
    $unconfirmed['plan']['operations'][0]['input']['lines'][0]['confirmExpired'] = false;
    $f->denied('/apply', $unconfirmed, 8347, 409, 'EXPIRED_CONFIRMATION_REQUIRED',
        '/plan/operations/0/input/lines/0/confirmExpired', headers: $later);

    ok(request('PUT', '/lots/'.uid(390), ['expectedVersion' => 1, 'precision' => 'day',
        'first' => '2026-10-17', 'last' => '2026-10-17', 'manufacturedOn' => null, 'sourceNote' => 'Synthetic correction',
    ]), 200);
    $f->denied('/apply', $body, 8347, 409, 'STALE_VERSION');
    expect(balance(Fixture::ROOM, Fixture::LOT)['fit'])->toBe('3');
})->group(INTAKE_V2);

test('M3 §H a hidden historical tracked baseline makes a v2 recount opaque', function (): void {
    $f = new Intake;
    ok(request('POST', '/units/tracked', ['id' => uid(393), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'S0-SYNTHETIC-393']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 393)]) + ['effectiveAt' => BEFORE]));
    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 393)));
    $f->native->grant(Fixture::WEST, ['count', 'adjust', 'backdate'], Fixture::ROOM);
    $basis = transactionBasis($f, [Fixture::ROOM], [Fixture::ROOM], Fixture::WEST);
    $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '0')], BEFORE);
    $plan = transactionPlan(394, $basis, [operation(395, 'recount', $input, BAD_DIGEST)], [change(Fixture::PLAIN)]);
    $f->denied('/apply', syntheticAttestation($plan), 8348, 404, 'NOT_FOUND', actor: Fixture::WEST);
    reject($f->call('GET', statusPath($plan), actor: Fixture::WEST), 404, 'NOT_FOUND');
})->group(INTAKE_V2);
