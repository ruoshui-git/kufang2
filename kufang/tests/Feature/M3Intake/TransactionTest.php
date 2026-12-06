<?php

use App\Domain\Intake\IntakeInput;
use App\Domain\Shared\Wire;
use Tests\Feature\M5Backend\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;

require_once __DIR__.'/../M5Blackbox/Http.php';

const TX_SHELF = 504;
const TX_LOT_ITEM = 505;
const TX_LOT = 506;
const TX_SERIAL_ITEM = 507;
const TX_SERIAL = 508;

function transactionFixture(string $expiry = '2026-10-14'): Fixture
{
    $fixture = new Fixture;
    $fixture->run("INSERT INTO place (id, room_id, parent_id, kind, code, label, storable)
        VALUES (?,?,?,'shelf','SHELF','Synthetic shelf',true)", [uid(TX_SHELF), uid(Fixture::ROOM), uid(Fixture::ROOM)]);
    $earlier = ['X-P3A-Clock' => '2026-10-13T16:00:00.000000Z'];
    data(send('POST', '/openings/replace', ['roomId' => uid(Fixture::ROOM), 'expectedRevision' => 0, 'targets' => []],
        Fixture::ACTOR, $earlier));
    data(send('POST', '/rooms/'.uid(Fixture::ROOM).'/go-live', ['expectedRevision' => 1], Fixture::ACTOR, $earlier), 200);
    foreach (['receipt', 'issue', 'transfer', 'count', 'adjust', 'backdate', 'damage'] as $grant) {
        $fixture->run("INSERT INTO capability (account_id,name,mode) VALUES (?,?,'direct')", [uid(Fixture::ACTOR), $grant]);
    }
    foreach ([TX_LOT_ITEM => 'lot', TX_SERIAL_ITEM => 'serial'] as $id => $tracking) {
        $fixture->run("INSERT INTO item (id,name,base_unit,tracking) VALUES (?,'Synthetic tracked item','m5ea',?)", [uid($id), $tracking]);
        $fixture->run('INSERT INTO item_code (item_id,code,canonical) VALUES (?,?,true)', [uid($id), 'TRACKED-'.$id]);
    }
    $fixture->run("INSERT INTO lot VALUES (?,?,'LOT-A')", [uid(TX_LOT), uid(TX_LOT_ITEM)]);
    $fixture->run("INSERT INTO lot_revision (lot_id,revision,expiry_first,expiry_last,precision)
        VALUES (?,1,?,?,'day')", [uid(TX_LOT), $expiry, $expiry]);
    $fixture->run("INSERT INTO tracked_unit (id,item_id,asset_tag) VALUES (?,?,'SERIAL-A')", [uid(TX_SERIAL), uid(TX_SERIAL_ITEM)]);
    $lines = [];
    foreach ([transactionLine('6'), transactionLine('3', TX_LOT_ITEM, TX_LOT), transactionLine('1', TX_SERIAL_ITEM, null, TX_SERIAL)] as $line) {
        unset($line['condition'], $line['from']);
        $lines[] = $line + ['to' => uid(Fixture::ROOM)];
    }
    data(send('POST', '/receipts', ['effectiveAt' => Fixture::SOURCE, 'lines' => $lines], Fixture::ACTOR));

    return $fixture;
}

/** @return array<string,mixed> */
function transactionLine(string $qty, int $item = Fixture::ITEM, ?int $lot = null, ?int $unit = null): array
{
    return [
        'itemId' => uid($item), 'entryUnit' => 'm5ea', 'qty' => $qty, 'condition' => 'fit', 'from' => uid(Fixture::ROOM),
        'allocations' => [['lotId' => $lot === null ? null : uid($lot), 'unitId' => $unit === null ? null : uid($unit), 'qty' => $qty]],
    ];
}

/**
 * @param  array<string,mixed>  $input
 * @return array<string,mixed>
 */
function transactionOperation(int $id, string $kind, array $input): array
{
    return ['id' => uid($id), 'kind' => $kind, 'input' => $input, 'basisDigest' => null];
}

/**
 * @param  list<array<string,mixed>>  $operations
 * @param  list<int>  $places
 * @param  list<int>  $rooms
 * @return array<string,mixed>
 */
function transactionPlan(Fixture $fixture, array $operations, array $places = [Fixture::ROOM, TX_SHELF], array $rooms = [Fixture::ROOM]): array
{
    $plan = Fixture::plan(525);
    unset($plan['rooms']);
    $plan['schemaVersion'] = 2;
    $plan['mode'] = 'transaction';
    $plan['source']['partRef'] = 'live';
    $plan['catalog'] = [
        Fixture::change(), Fixture::change(TX_LOT_ITEM),
        array_replace(Fixture::change(TX_LOT), ['entity' => 'lot']),
    ];
    $basis = data($fixture->send('/basis', [
        'schemaVersion' => 2, 'roomIds' => array_map(uid(...), $rooms), 'placeIds' => array_map(uid(...), $places),
    ] + Fixture::basis()), 200);
    expect(array_keys($basis))->toEqualCanonicalizing(['roomBasis', 'placeBasis', 'catalog', 'observations', 'collections', 'covers']);
    $plan['roomBasis'] = array_map(static fn ($room) => array_diff_key($room, ['phase' => true]), $basis['roomBasis']);
    $plan['placeBasis'] = $basis['placeBasis'];
    $plan['operations'] = $operations;

    return $plan;
}

/**
 * @param  array<string,mixed>  $plan
 * @param  array<string,string>  $headers
 * @return array{array<string,mixed>,array<string,mixed>}
 */
function transactionApprove(Fixture $fixture, array $plan, array $headers = []): array
{
    $first = data($fixture->send('/preview', $plan, $headers), 200);
    expect($first['reviewDigest'])->toBeNull();
    foreach ($plan['operations'] as $index => &$row) {
        $row['basisDigest'] = $first['operations'][$index]['basisDigest'];
        expect($row['basisDigest'])->not->toBeNull('Preview findings '.json_encode($first['findings']));
    }
    unset($row);
    $second = data($fixture->send('/preview', $plan, $headers), 200);
    expect($second['reviewDigest'])->not->toBeNull()->and($second['operations'])->toBe($first['operations']);

    return [
        ['plan' => $plan, 'approval' => ['reviewDigest' => $second['reviewDigest'], 'approvedAt' => Fixture::CLOCK,
            'reference' => 'Synthetic signed review', 'artifactDigest' => str_repeat('b', 64)]],
        $second,
    ];
}

/** @return list<mixed> */
function transactionState(Fixture $fixture, bool $includeSequences = true): array
{
    $counts = [...$fixture->effects(), ...array_map(fn ($table) => $fixture->db->query("SELECT count(*) FROM $table")->fetchColumn(),
        ['count_session', 'intake_operation', 'intake_operation_observation', 'intake_evidence_link'])];
    $sequences = $includeSequences ? $fixture->db->query("SELECT relname, pg_sequence_last_value(oid) FROM pg_class
        WHERE relnamespace = 'kufang'::regnamespace AND relkind = 'S' ORDER BY relname")->fetchAll(PDO::FETCH_NUM) : [];

    return [...$counts, ...$sequences];
}

test('transaction previews the ordered three native operations and commits their exact reviewed effects', function (): void {
    $fixture = transactionFixture();
    $plan = transactionPlan($fixture, [
        transactionOperation(551, 'transfer', ['lines' => [transactionLine('2') + ['to' => uid(TX_SHELF)]]]),
        transactionOperation(552, 'recount', ['placeIds' => [uid(TX_SHELF), uid(Fixture::ROOM)], 'observations' => [Fixture::row(TX_SHELF, '3')]]),
        transactionOperation(553, 'lot_issue', ['purpose' => 'distribution',
            'lines' => [transactionLine('1', TX_LOT_ITEM, TX_LOT) + ['confirmExpired' => true]]]),
    ]);
    $before = transactionState($fixture);
    [$body, $preview] = transactionApprove($fixture, $plan);
    expect($preview['findings'])->toBe([])
        ->and($preview['operations'][1]['review']['before']['countRows'])->toHaveCount(4)
        ->and($preview['operations'][1]['review']['effects']['legs'][0]['delta'])->toBe('1')
        ->and($preview['operations'][2]['review']['effects']['expiredLotIds'])->toBe([uid(TX_LOT)])
        ->and(transactionState($fixture))->toBe($before);

    $result = data($fixture->send('/apply', $body, key: 710));
    expect(array_column($result['operations'], 'id'))->toBe(array_column($plan['operations'], 'id'))
        ->and(array_column($result['operations'], 'countId'))->toBe([null, uid(552), null])
        ->and($fixture->db->query("SELECT qty FROM holding WHERE place_id = '".uid(TX_SHELF)."'")->fetchColumn())->toBe('3')
        ->and($fixture->db->query('SELECT count(*) FROM intake_operation')->fetchColumn())->toBe(3)
        ->and($fixture->db->query("SELECT revision FROM place WHERE id = '".uid(Fixture::SECOND)."'")->fetchColumn())->toBe(0);

    $fixture->token = $fixture->issue();
    $fixture->run("DELETE FROM capability WHERE name IN ('transfer','count','adjust','issue')");
    $after = transactionState($fixture);
    $replay = $fixture->send('/apply', $body, key: 710);
    expect(data($replay))->toEqual($result)
        ->and(implode("\n", $replay[2]))->toContain('Idempotency-Replayed: true')
        ->and(data($fixture->send(Fixture::status($plan)), 200))->toEqual($result)
        ->and(transactionState($fixture))->toBe($after);
});

test('approval-only recount rolls back the entire plan and a transfer needs action only on its leaves', function (): void {
    $fixture = transactionFixture();
    $fixture->run("UPDATE capability SET mode = 'approval' WHERE name = 'adjust'");
    $fixture->run("DELETE FROM capability WHERE name = 'transfer'");
    foreach ([Fixture::ROOM, TX_SHELF] as $place) {
        $fixture->run("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'transfer',?,'direct')",
            [uid(Fixture::ACTOR), uid($place)]);
    }
    $plan = transactionPlan($fixture, [
        transactionOperation(551, 'transfer', ['lines' => [transactionLine('2') + ['to' => uid(TX_SHELF)]]]),
        transactionOperation(552, 'recount', ['placeIds' => [uid(TX_SHELF)], 'observations' => [Fixture::row(TX_SHELF, '3')]]),
    ]);
    [$body, $preview] = transactionApprove($fixture, $plan);
    expect($preview['findings'])->toContain(['severity' => 'blocker', 'code' => 'APPROVAL_REQUIRED', 'field' => null]);
    $before = transactionState($fixture);
    assertError($fixture->send('/apply', $body, key: 712), 409, 'APPROVAL_REQUIRED');
    expect(transactionState($fixture))->toBe($before);

    $fixture->run("UPDATE capability SET mode = 'direct' WHERE name = 'adjust'");
    data($fixture->send('/apply', $body, key: 712));
});

test('unsupported serial and current revision denials precede writes even alongside a valid transfer', function (): void {
    $fixture = transactionFixture();
    $plan = transactionPlan($fixture, [
        transactionOperation(551, 'transfer', ['lines' => [transactionLine('2') + ['to' => uid(TX_SHELF)]]]),
        transactionOperation(557, 'transfer', ['lines' => [transactionLine('1', TX_SERIAL_ITEM, null, TX_SERIAL) + ['to' => uid(TX_SHELF)]]]),
    ]);
    $preview = data($fixture->send('/preview', $plan), 200);
    expect($preview['operations'][0]['basisDigest'])->not->toBeNull()
        ->and($preview['operations'][1]['basisDigest'])->toBeNull()
        ->and($preview['findings'])->toContain(['severity' => 'blocker', 'code' => 'ALLOCATION_MISMATCH', 'field' => '/operations/1/input/lines/0/allocations/0']);
    $plan['operations'][0]['basisDigest'] = $preview['operations'][0]['basisDigest'];
    $plan['operations'][1]['basisDigest'] = str_repeat('b', 64);
    $normalized = IntakeInput::parse(Wire::parse(Wire::canonical($plan)), false);
    $body = ['plan' => $plan, 'approval' => ['reviewDigest' => $normalized->reviewDigest(), 'approvedAt' => Fixture::CLOCK,
        'reference' => 'Synthetic review', 'artifactDigest' => str_repeat('c', 64)]];
    $before = transactionState($fixture);
    assertError($fixture->send('/apply', $body, key: 713), 422, 'ALLOCATION_MISMATCH', '/plan/operations/1/input/lines/0/allocations/0');
    expect(transactionState($fixture))->toBe($before);
    $fixture->run('UPDATE place SET revision = revision + 1 WHERE id = ?', [uid(TX_SHELF)]);
    assertError($fixture->send('/apply', $body, key: 713), 409, 'STALE_VERSION');
});

test('observation flag resolution is rejected as v2 wire shape', function (): void {
    $fixture = transactionFixture();
    $plan = transactionPlan($fixture, [
        transactionOperation(551, 'transfer', ['lines' => [transactionLine('2') + ['to' => uid(TX_SHELF)]]]),
    ]);
    $plan['observations'] = [[
        'id' => uid(580), 'collectionId' => uid(581), 'sourceRef' => 'image', 'sourceRevision' => '2',
        'status' => 'imported', 'sourceText' => (object) [], 'itemId' => uid(Fixture::ITEM), 'placeId' => uid(TX_SHELF),
        'reviewedTargets' => [], 'resolveReview' => true,
    ]];
    assertError($fixture->send('/preview', $plan), 422, 'INVALID_FIELD', '/observations/0/resolveReview');
});

test('operation evidence is retained under its event, and a changed linked observation stays flagged', function (): void {
    $fixture = transactionFixture();
    $transfer = fn () => transactionOperation(551, 'transfer', ['lines' => [transactionLine('1') + ['to' => uid(TX_SHELF)]]]);
    $plan = transactionPlan($fixture, [$transfer()]);
    $raw = Fixture::png();
    $dig = hash('sha256', $raw);
    $plan['evidence'] = [['digest' => $dig, 'bytes' => strlen($raw), 'mediaType' => 'image/png']];
    $plan['evidenceLinks'] = [['operationId' => uid(551), 'digest' => $dig, 'filename' => 'synthetic.png']];
    $plan['collections'] = [['id' => uid(581), 'sourceRef' => 'collection', 'sourceRevision' => '1',
        'name' => 'Synthetic collection', 'placeId' => uid(TX_SHELF)]];
    $plan['observations'] = [[
        'id' => uid(580), 'collectionId' => uid(581), 'sourceRef' => 'image', 'sourceRevision' => '1',
        'status' => 'imported', 'sourceText' => ['title' => 'First label'], 'itemId' => uid(Fixture::ITEM), 'placeId' => uid(TX_SHELF),
        'reviewedTargets' => [Fixture::row(TX_SHELF)['key']],
    ]];
    [$body, $preview] = transactionApprove($fixture, $plan);
    expect($preview['findings'])->toContain(['severity' => 'blocker', 'code' => 'FILE_REQUIRED', 'field' => '/evidence/0/digest']);
    $before = transactionState($fixture);
    assertError($fixture->send('/apply', $body, key: 714), 409, 'FILE_REQUIRED', '/plan/evidence/0/digest');
    expect(transactionState($fixture))->toBe($before);
    expect($fixture->stage($raw, 'image/png'))->toBe($dig);
    $first = data($fixture->send('/apply', $body, key: 714));
    expect($first['observations'][0]['needsReview'])->toBeFalse()
        ->and($fixture->db->query('SELECT operation_id FROM intake_evidence_link')->fetchColumn())->toBe(uid(551))
        ->and($fixture->db->query('SELECT observation_revision FROM intake_operation_observation')->fetchColumn())->toBe(1);

    $next = transactionPlan($fixture, [$transfer()]);
    $next['version'] = 2;
    $next['observations'] = [array_replace($plan['observations'][0], [
        'expectedRevision' => 1, 'sourceRevision' => '2', 'sourceText' => ['title' => 'Edited label'],
        'status' => 'pending', 'reviewedTargets' => [],
    ])];
    $next['skips'] = [['rowId' => uid(580), 'reason' => 'Edited source needs review']];
    $next['evidence'] = $plan['evidence'];
    $next['evidenceLinks'] = $plan['evidenceLinks'];
    [$nextBody] = transactionApprove($fixture, $next);
    $second = data($fixture->send('/apply', $nextBody, ['X-P3A-Clock' => '2026-10-17T16:00:00.000000Z'], 715));
    expect($second['observations'][0])->toMatchArray(['revision' => 2, 'needsReview' => true])
        ->and($fixture->db->query('SELECT count(*) FROM intake_operation_observation')->fetchColumn())->toBe(1)
        ->and($fixture->db->query('SELECT count(*) FROM intake_evidence_link')->fetchColumn())->toBe(2)
        ->and(data($fixture->send(Fixture::status($plan)), 200))->toEqual($first);
});

test('exact basis and visibility precede review and request-key conflicts', function (): void {
    $fixture = transactionFixture();
    $transfer = transactionOperation(551, 'transfer', ['lines' => [transactionLine('1') + ['to' => uid(TX_SHELF)]]]);
    $plan = transactionPlan($fixture, [$transfer]);
    assertError($fixture->send('/preview', array_replace($plan, ['placeBasis' => [$plan['placeBasis'][0]]])), 422, 'INVALID_FIELD', '/placeBasis');
    assertError($fixture->send('/preview', array_replace($plan, ['roomBasis' => [$plan['roomBasis'][0], $plan['roomBasis'][0]]])),
        422, 'INVALID_FIELD', '/roomBasis/1');
    assertError($fixture->send('/basis', ['schemaVersion' => 2, 'roomIds' => [uid(Fixture::SECOND)],
        'placeIds' => [uid(TX_SHELF)]] + Fixture::basis()), 422, 'INVALID_FIELD', '/roomIds');
    [$body] = transactionApprove($fixture, $plan);
    data($fixture->send('/apply', $body, key: 716));
    $changed = $body;
    $changed['plan']['operations'][0]['input']['note'] = 'Different input';
    assertError($fixture->send('/apply', $changed, key: 716), 409, 'KEY_CONFLICT');
    $fixture->run("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Fixture::ACTOR), uid(TX_SHELF)]);
    assertError($fixture->send('/apply', $changed, key: 716), 404, 'NOT_FOUND');
    assertError($fixture->send('/apply', $body, key: 716), 404, 'NOT_FOUND');
    assertError($fixture->send(Fixture::status($plan)), 404, 'NOT_FOUND');
});

test('the expiry side of server time is reviewed and lot versions are checked first', function (): void {
    $fixture = transactionFixture('2026-10-15');
    $plan = transactionPlan($fixture, [
        transactionOperation(553, 'lot_issue', ['purpose' => 'distribution',
            'lines' => [transactionLine('1', TX_LOT_ITEM, TX_LOT) + ['confirmExpired' => true]]]),
    ], [Fixture::ROOM]);
    $nextDay = ['X-P3A-Clock' => '2026-10-16T16:00:00.000000Z'];
    [$body, $preview] = transactionApprove($fixture, $plan);
    expect($preview['operations'][0]['review']['effects']['expiredLotIds'])->toBe([]);
    $before = transactionState($fixture);
    assertError($fixture->send('/apply', $body, $nextDay, 717), 409, 'REVIEW_REQUIRED', '/plan/operations/0/basisDigest');
    expect(transactionState($fixture))->toBe($before);
    $unconfirmed = $body;
    $unconfirmed['plan']['operations'][0]['input']['lines'][0]['confirmExpired'] = false;
    $unconfirmed['approval']['reviewDigest'] = IntakeInput::parse(
        Wire::parse(Wire::canonical($unconfirmed['plan'])), false)->reviewDigest();
    assertError($fixture->send('/apply', $unconfirmed, $nextDay, 717), 409, 'EXPIRED_CONFIRMATION_REQUIRED',
        '/plan/operations/0/input/lines/0/confirmExpired');
    $fixture->run("INSERT INTO lot_revision (lot_id,revision,expiry_first,expiry_last,precision)
        VALUES (?,2,'2026-10-17','2026-10-17','day')", [uid(TX_LOT)]);
    assertError($fixture->send('/apply', $body, $nextDay, 717), 409, 'STALE_VERSION');
});

test('native damage decrement and numeric delta order remain exact without allocating preview IDs', function (): void {
    $fixture = transactionFixture();
    $fixture->db->query("SELECT setval('stock_delta_id_seq', 999999997)");
    foreach (['3', '1'] as $quantity) {
        $line = transactionLine($quantity);
        unset($line['condition']);
        data(send('POST', '/damage', ['lines' => [$line + ['to' => uid(Fixture::ROOM)]]], Fixture::ACTOR));
    }
    [$early, $later] = array_map(strval(...), $fixture->db->query("SELECT d.id FROM stock_delta d
        JOIN holding h ON h.id=d.holding_id WHERE h.condition='damaged' AND d.qty>0 ORDER BY d.id")->fetchAll(PDO::FETCH_COLUMN));
    $damaged = array_replace(transactionLine('1'), ['condition' => 'damaged']);
    $damaged['allocations'][0]['damageFrom'] = [['deltaId' => $early, 'qty' => '1']];
    $both = array_replace(transactionLine('2'), ['condition' => 'damaged']);
    $both['allocations'][0]['damageFrom'] = [['deltaId' => $later, 'qty' => '1'], ['deltaId' => $early, 'qty' => '1']];
    $plan = transactionPlan($fixture, [
        transactionOperation(551, 'transfer', ['lines' => [$damaged + ['to' => uid(TX_SHELF)]]]),
        transactionOperation(552, 'transfer', ['lines' => [$both + ['to' => uid(TX_SHELF)]]]),
    ]);
    [$body, $preview] = transactionApprove($fixture, $plan);
    expect($preview['operations'][0]['review']['before']['damageSources'])->toBe([['deltaId' => $early, 'remaining' => '3']])
        ->and($preview['operations'][1]['review']['before']['damageSources'])->toBe([
            ['deltaId' => $early, 'remaining' => '2'], ['deltaId' => $later, 'remaining' => '1'],
        ]);
    data($fixture->send('/apply', $body, key: 718));
    expect($fixture->run('SELECT sum(qty) FROM damage_use WHERE arrival_id = ?', [$early])->fetchColumn())->toBe('2');
    expect($fixture->run('SELECT sum(qty) FROM damage_use WHERE arrival_id = ?', [$later])->fetchColumn())->toBe('1');
});

test('business check class takes precedence across operations, and historical gross remains native', function (): void {
    $fixture = transactionFixture();
    $large = transactionOperation(551, 'transfer', ['lines' => [transactionLine('9') + ['to' => uid(TX_SHELF)]]]);
    $invalid = array_replace(transactionLine('1'), ['entryUnit' => 'unregistered']);
    $conversion = transactionOperation(552, 'transfer', ['lines' => [$invalid + ['to' => uid(TX_SHELF)]]]);
    $plan = transactionPlan($fixture, [$large, $conversion]);
    foreach ($plan['operations'] as &$row) {
        $row['basisDigest'] = str_repeat('c', 64);
    }
    unset($row);
    $approval = static fn ($plan) => [
        'plan' => $plan, 'approval' => ['reviewDigest' => IntakeInput::parse(Wire::parse(Wire::canonical($plan)), false)->reviewDigest(),
            'approvedAt' => Fixture::CLOCK, 'reference' => 'Synthetic review', 'artifactDigest' => str_repeat('a', 64)],
    ];
    $before = transactionState($fixture);
    assertError($fixture->send('/apply', $approval($plan), key: 721), 422, 'UNREPRESENTABLE_QTY', '/plan/operations/1/input/lines/0/entryUnit');
    $plan['operations'] = [array_replace($large, ['basisDigest' => str_repeat('a', 64), 'input' => [
        'effectiveAt' => '2026-10-13T17:00:00.000000Z', 'lines' => [transactionLine('1') + ['to' => uid(TX_SHELF)]],
    ]])];
    assertError($fixture->send('/apply', $approval($plan), key: 721), 409, 'NEGATIVE_PREFIX');
    expect(transactionState($fixture))->toBe($before);
});

test('a hidden historical serial in a selected count place keeps the entire preview and apply opaque', function (): void {
    $fixture = transactionFixture();
    $other = uid(Fixture::SECOND);
    data(send('POST', '/openings/replace', ['roomId' => $other, 'expectedRevision' => 0, 'targets' => []], Fixture::ACTOR));
    data(send('POST', '/rooms/'.$other.'/go-live', ['expectedRevision' => 1], Fixture::ACTOR), 200);
    data(send('POST', '/transfers', ['lines' => [transactionLine('1', TX_SERIAL_ITEM, null, TX_SERIAL) + ['to' => $other]]], Fixture::ACTOR));
    $plan = transactionPlan($fixture, [
        transactionOperation(552, 'recount', ['placeIds' => [uid(Fixture::ROOM)], 'observations' => [Fixture::row(Fixture::ROOM, '6')]]),
    ], [Fixture::ROOM]);
    [$body, $review] = transactionApprove($fixture, $plan);
    expect($review['operations'][0]['review']['before']['countRows'])->toHaveCount(3)
        ->and($review['operations'][0]['review']['effects']['legs'])->toBe([]);
    $fixture->run("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Fixture::ACTOR), $other]);
    assertError($fixture->send('/preview', $plan), 404, 'NOT_FOUND');
    assertError($fixture->send('/apply', $body, key: 722), 404, 'NOT_FOUND');
});

test('a live transaction apply and a native posting serialize in both lock orders', function (bool $intakeFirst): void {
    for ($trial = 0; $trial < 5; $trial++) {
        $fixture = transactionFixture();
        $input = ['lines' => [transactionLine('4') + ['to' => uid(TX_SHELF)]]];
        $plan = transactionPlan($fixture, [transactionOperation(551, 'transfer', $input)]);
        [$body] = transactionApprove($fixture, $plan);
        $apply = Http::native('POST', '/intake/apply', $body, Fixture::ACTOR, [
            'Cookie' => '', 'X-CSRF-Token' => '', 'Authorization' => 'Bearer '.$fixture->token['token'],
            'X-P3A-Source-IP' => '198.20.0.'.($trial + 1), 'Idempotency-Key' => uid(723),
        ]);
        $native = Http::native('POST', '/transfers', $input, Fixture::ACTOR);
        [$first, $second] = $intakeFirst ? [$apply, $native] : [$native, $apply];
        $before = transactionState($fixture, false);
        [$winner, $loser] = (new Barrier(8360))->compete($first, $second, function () use ($fixture, $before): void {
            expect(transactionState($fixture, false))->toBe($before);
        });
        expect($winner[0])->toBe(201);
        expect($loser[0])->toBe(409)
            ->and($loser[1]['error'])->toBe($intakeFirst
                ? ['code' => 'INSUFFICIENT_STOCK', 'field' => '/lines/0']
                : ['code' => 'STALE_VERSION', 'field' => null]);
        expect($fixture->db->query("SELECT qty FROM holding WHERE place_id = '".uid(TX_SHELF)."'")->fetchColumn())->toBe('4');
        expect($fixture->db->query('SELECT count(*) FROM intake_operation')->fetchColumn())->toBe($intakeFirst ? 1 : 0);
    }
})->with(['intake first' => [true], 'native first' => [false]]);
