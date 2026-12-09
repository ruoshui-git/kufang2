<?php

use App\Domain\Access\Access;
use App\Domain\Access\Session;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Posting;
use App\Testing\TestExecutionContext as Harness;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\Feature\M5Backend\Fixture as IntakeFixture;

/** @return array{placeId: string, itemId: string, lotId: ?string, unitId: ?string, condition: string} */
function holdingKey(int $place, int $item = 3, ?int $lot = null, ?int $unit = null, string $condition = 'fit'): array
{
    return [
        'placeId' => uid($place), 'itemId' => uid($item), 'lotId' => $lot === null ? null : uid($lot),
        'unitId' => $unit === null ? null : uid($unit), 'condition' => $condition,
    ];
}

/**
 * @param  array<string, mixed>  $endpoints
 * @param  list<array<string, mixed>>  $damage
 * @return array<string, mixed>
 */
function line(array $endpoints, string $qty = '1', int $item = 3, ?int $lot = null, ?int $unit = null, array $damage = [], string $entry = 'ea', ?string $base = null): array
{
    return $endpoints + [
        'itemId' => uid($item), 'entryUnit' => $entry, 'qty' => $qty,
        'allocations' => [[
            'lotId' => $lot === null ? null : uid($lot), 'unitId' => $unit === null ? null : uid($unit),
            'qty' => $base ?? $qty, 'damageFrom' => $damage,
        ]],
    ];
}

/**
 * @param  array<string, string>  $headers
 * @return array{int, array<string, mixed>, list<string>}
 */
function receive(int $place, string $qty = '1', int $item = 3, ?int $lot = null, ?int $unit = null, array $headers = []): array
{
    return send('POST', '/receipts', ['lines' => [line(['to' => uid($place)], $qty, $item, $lot, $unit)]], headers: $headers);
}

/** @return array{int, int, int, int} */
function counts(): array
{
    return fixtureDb()->query('SELECT (SELECT count(*) FROM kufang.event), (SELECT count(*) FROM kufang.stock_delta),
        (SELECT count(*) FROM kufang.audit), (SELECT count(*) FROM kufang.request_receipt)')->fetch(PDO::FETCH_NUM);
}

beforeAll(function (): void {
    $db = fixtureDb();
    $db->exec('SET search_path = kufang, public');
    $db->exec(<<<'SQL'
    TRUNCATE account, place, unit, item, member, donor, auth_limit, blob, event, holding, audit, outbox RESTART IDENTITY CASCADE;
    INSERT INTO unit VALUES ('ea','Each',0), ('lb','Pound',6), ('bag','Bag',3), ('pack','Pack',0);
    SQL);
    $insert = $db->prepare("INSERT INTO account (id,login,password_hash) VALUES (?,?,'unused fixture')");
    $session = $db->prepare("INSERT INTO auth_session VALUES (?,?,1,?,'2027-01-01Z')");
    $grant = $db->prepare('INSERT INTO capability VALUES (?,?,?,?)');
    foreach ([80, 82, 84, 86] as $actor) {
        $insert->execute([uid($actor), 'fixture-'.$actor]);
        [$token, $csrf] = tokens($actor);
        $session->execute([hash('sha256', $token), uid($actor), hash('sha256', $csrf)]);
    }
    foreach ([...Wire::GLOBAL_GRANTS, ...Wire::SCOPED_GRANTS] as $name) {
        $grant->execute([uid(80), $name, null, 'direct']);
    }
    $insert = $db->prepare('INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at) VALUES (?,?,?,?,?,?,?,?,?)');
    $insert->execute([uid(90), null, null, 'SYNTH', 'Fixture temple', 'temple', 'false', null, null]);
    foreach ([1, 2, ...range(20, 41), 57, 156, 157, 158, 159, 160, 161, 162] as $room) {
        $live = ! in_array($room, [30, 57, 162], true);
        $insert->execute([uid($room), uid(90), uid($room), "R$room", "Room $room", 'room', 'true', $live ? 'live' : 'commissioning', $live ? '2026-09-01Z' : null]);
    }
    $insert->execute([uid(42), uid(30), uid(30), 'S42', 'Fixture shelf', 'shelf', 'true', null, null]);
    $grant->execute([uid(82), 'read', uid(20), 'direct']);
    $grant->execute([uid(84), 'read', uid(22), 'direct']);
    $grant->execute([uid(84), 'receipt', uid(22), 'direct']);
    $grant->execute([uid(84), 'catalog_read', null, 'direct']);
    $grant->execute([uid(86), 'read', uid(20), 'direct']);
    $grant->execute([uid(86), 'catalog_read', null, 'direct']);
    $item = $db->prepare('INSERT INTO item (id,name,base_unit,tracking) VALUES (?,?,?,?)');
    $code = $db->prepare('INSERT INTO item_code VALUES (?,?,true)');
    foreach ([3 => ['ea', 'none'], 4 => ['ea', 'lot'], 5 => ['ea', 'serial'], 6 => ['lb', 'none'], 8 => ['ea', 'none'], 9 => ['ea', 'serial']] as $id => [$unit, $tracking]) {
        $item->execute([uid($id), 'Fixture '.$id.' %_', $unit, $tracking]);
        $code->execute(['FIXTURE-'.$id, uid($id)]);
    }
    $db->prepare("INSERT INTO conversion VALUES (?,'bag',1.005), (?,'pack',2)")->execute([uid(6), uid(3)]);
    $db->prepare("INSERT INTO lot VALUES (?,?,'LOT-A')")->execute([uid(44), uid(4)]);
    $db->prepare("INSERT INTO lot_revision (lot_id,revision,expiry_first,expiry_last,precision) VALUES (?,1,'2026-09-30','2026-09-30','day')")->execute([uid(44)]);
    foreach ([45 => 5, 46 => 9] as $id => $itemid) {
        $db->prepare('INSERT INTO tracked_unit (id,item_id,asset_tag) VALUES (?,?,?)')->execute([uid($id), uid($itemid), 'TAG-'.$id]);
    }
    foreach ([47, 48] as $member) {
        $db->prepare("INSERT INTO member VALUES (?,'Fixture member',true)")->execute([uid($member)]);
    }
    // The D-021 fixture deliberately seeds the baseline with leaf revisions at zero.
    $db->prepare("INSERT INTO event (kind,effective_at,recorded_at,actor_id) VALUES ('receipt','2026-09-01T12:00Z','2026-09-01T12:00Z',?)")->execute([uid(80)]);
    $db->prepare("INSERT INTO event_place VALUES (1,?,'[]')")->execute([uid(2)]);
    $db->prepare("INSERT INTO event_line VALUES (1,1,?,'ea',2,1,2,'receipt',false)")->execute([uid(3)]);
    $db->prepare('INSERT INTO allocation (event_id,line_no,allocation_no,item_id,qty) VALUES (1,1,1,?,2)')->execute([uid(3)]);
    $db->prepare("INSERT INTO holding (place_id,item_id,condition,qty) VALUES (?,?,'fit',2)")->execute([uid(2), uid(3)]);
    $db->exec("INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty) VALUES (1,1,1,'2026-09-01T12:00Z',1,2)");
});

test('D-021 count preview matches the HTTP golden and closes both selected places', function (): void {
    $input = ['id' => uid(7), 'observedAt' => '2026-10-15T12:00:00-04:00', 'placeIds' => [uid(2), uid(1)],
        'observations' => [
            ['key' => holdingKey(2), 'qty' => '2.00', 'reason' => 'Found'],
            ['key' => holdingKey(1), 'qty' => '-0.000'],
        ]];
    $key = ['Idempotency-Key' => uid(91)];
    $review = data(send('POST', '/counts', $input, headers: $key));
    expect($review['reviewDigest'])->toBe('30ca1e34774c376007778ec590efb48ba49a63b5a0e8774605e8193ecaf642ec')
        ->and($review['observedAt'])->toBe(Harness::CLOCK)
        ->and(array_column($review['rows'], 'baseline'))->toBe(['0', '2'])
        ->and(array_column($review['rows'], 'observed'))->toBe(['0', '2']);
    $digest = fixtureDb()->query("SELECT digest FROM kufang.request_receipt WHERE command = 'POST /counts'")->fetchColumn();
    expect($digest)->toBe('7ae7a83e657dbdbdf2b0baa4cd3eeda36b74b9e4f22b296bf60d8e8241ccf205');
    $posted = data(send('POST', '/counts/'.uid(7).'/confirm', ['reviewDigest' => $review['reviewDigest']]));
    expect($posted['placeIds'])->toBe([uid(1), uid(2)])->and($posted['lineCount'])->toBe(0);
    assertError(send('POST', '/receipts', [
        'effectiveAt' => '2026-10-15T15:59:59.999999Z', 'lines' => [line(['to' => uid(1)])],
    ]), 409, 'COUNT_BOUNDARY');
    expect(data(receive(1))['effectiveAt'])->toBe(Harness::CLOCK);
});

test('D-022 rejects decoded nulls and self transfer before visibility and keeps same-place damage', function (): void {
    $key = ['Idempotency-Key' => uid(92)];
    $receipt = ['lines' => [line(['to' => uid(23)], '2')]];
    $before = counts();
    assertError(send('POST', '/receipts', $receipt + ['note' => "note\0value"], headers: $key), 422, 'INVALID_FIELD', '/note');
    $nested = $receipt;
    $nested['lines'][0]['entryUnit'] = "ea\0";
    assertError(send('POST', '/receipts', $nested + ['note' => "\0"], headers: $key), 422, 'INVALID_FIELD', '/lines/0/entryUnit');
    assertError(send('POST', '/receipts', $receipt + ["\0~/" => 1], headers: $key), 422, 'INVALID_FIELD', "/\0~0~1");
    $transfer = ['lines' => [line(['from' => uid(89), 'to' => uid(89), 'condition' => 'fit'])]];
    assertError(send('POST', '/transfers', $transfer, headers: $key), 422, 'INVALID_FIELD', '/lines/0/to');
    assertError(send('GET', '/holdings?q=hello%00world'), 422, 'INVALID_FIELD', '/q');
    expect(counts())->toBe($before);
    $event = data(send('POST', '/receipts', $receipt + ['note' => " before\t\u{0001}\n "], headers: $key));
    $note = fixtureDb()->query('SELECT note FROM kufang.event WHERE id = '.(int) $event['eventId'])->fetchColumn();
    expect($note)->toBe(" before\t\u{0001}\n ");
    $damage = data(send('POST', '/damage', ['lines' => [line(['from' => uid(23), 'to' => uid(23)])]]));
    expect($damage['placeIds'])->toBe([uid(23)]);
    $rows = data(send('GET', '/holdings?placeId='.uid(23)), 200)['rows'];
    expect(array_column($rows, 'condition'))->toBe(['damaged', 'fit'])->and(array_column($rows, 'qty'))->toBe(['1', '1']);
});

test('transport order, exact time clamp, keyed replay and conflicts', function (): void {
    [$response] = send('GET', '/holdings', actor: 83);
    expect($response)->toBe(401);
    assertError(send('POST', '/receipts', '{"note":1,"\\u006eote":2}', actor: 83), 400, 'BAD_JSON');
    assertError(send('POST', '/receipts', '{}', headers: ['Content-Type' => 'text/plain']), 415, 'UNSUPPORTED_MEDIA');
    assertError(send('POST', '/receipts', '{}', headers: ['X-CSRF-Token' => '*']), 403, 'CSRF');
    $key = ['Idempotency-Key' => uid(93)];
    $input = ['effectiveAt' => '2026-10-15T12:05:00-04:00', 'lines' => [line(['to' => uid(24)], '2.000')]];
    $event = data(send('POST', '/receipts', $input, headers: $key));
    expect($event['effectiveAt'])->toBe(Harness::CLOCK);
    $result = send('POST', '/receipts', array_replace($input, ['effectiveAt' => '2026-10-15T16:05:00Z']), headers: $key);
    $replay = data($result);
    expect($replay == $event)->toBeTrue()->and($result[2])->toContain('Idempotency-Replayed: true');
    assertError(send('POST', '/receipts', $input + ['note' => 'changed'], headers: $key), 409, 'KEY_CONFLICT');
    assertError(send('POST', '/receipts', array_replace($input, ['effectiveAt' => '2026-10-15T16:05:00.000001Z'])), 422, 'INVALID_TIME');
    data(send('POST', '/receipts', [
        'effectiveAt' => '2026-11-01T01:30:00-04:00', 'lines' => [line(['to' => uid(24)])],
    ], headers: ['X-P3A-Clock' => '2026-11-01T06:30:00.000000Z']));
    $later = data(send('POST', '/receipts', [
        'effectiveAt' => '2026-11-01T01:30:00-05:00', 'lines' => [line(['to' => uid(24)])],
    ], headers: ['X-P3A-Clock' => '2026-11-01T06:30:00.000000Z']));
    expect($later['effectiveAt'])->toBe('2026-11-01T06:30:00.000000Z');
});

test('decimal conversions remain exact, expiry wins before stock, and FEFO excludes expired rows', function (): void {
    $line = line(['to' => uid(25)], '2', 6, entry: 'bag', base: '2.0100');
    $event = data(send('POST', '/receipts', ['lines' => [$line]]));
    $db = fixtureDb();
    $row = $db->query('SELECT factor,base_qty FROM kufang.event_line WHERE event_id = '.(int) $event['eventId'])->fetch(PDO::FETCH_ASSOC);
    expect(Wire::decimal($row['factor']))->toBe('1.005')->and(Wire::decimal($row['base_qty']))->toBe('2.01');
    assertError(send('POST', '/receipts', ['lines' => [array_replace($line, ['qty' => '2e0', 'itemId' => uid(88)])]]), 422, 'INVALID_FIELD', '/lines/0/qty');
    $lot = data(receive(25, '2', 4, 44));
    expect($lot['expiredLotIds'])->toBe([uid(44)]);
    $issue = ['purpose' => 'distribution', 'lines' => [line(['from' => uid(25), 'condition' => 'fit'], '3', 4, 44)]];
    assertError(send('POST', '/issues', $issue), 409, 'EXPIRED_CONFIRMATION_REQUIRED', '/lines/0/confirmExpired');
    $issue['lines'][0]['confirmExpired'] = true;
    assertError(send('POST', '/issues', $issue), 409, 'INSUFFICIENT_STOCK', '/lines/0');
    $query = '?itemId='.uid(4).'&placeId='.uid(25);
    expect(data(send('GET', '/fefo'.$query), 200)['rows'])->toBe([])
        ->and(data(send('GET', '/balances'.$query), 200)['onHand'])->toBe('2');
});

test('whole-document scope, stored receipt policy and scoped cursor', function (): void {
    data(receive(20, '4'));
    $key = ['Idempotency-Key' => uid(94)];
    $body = ['lines' => [line(['to' => uid(22)], '2', 8)]];
    $hidden = data(send('POST', '/receipts', $body, actor: 84, headers: $key));
    assertError(send('GET', '/events/'.$hidden['eventId'], actor: 82), 404, 'NOT_FOUND');
    assertError(send('GET', '/balances?itemId='.uid(3).'&placeId='.uid(22), actor: 82), 404, 'NOT_FOUND');
    $single = data(send('GET', '/holdings?q=%25_&limit=1', actor: 82), 200);
    expect(array_column($single['rows'], 'placeId'))->toBe([uid(20)])->and($single['nextCursor'])->toBeNull();
    $page = data(send('GET', '/holdings?itemId='.uid(3).'&limit=1'), 200);
    expect($page['nextCursor'])->toBeString();
    $next = data(send('GET', '/holdings?itemId='.uid(3).'&limit=2&cursor='.$page['nextCursor']), 200);
    expect($next['rows'][0]['holdingId'])->not->toBe($page['rows'][0]['holdingId']);
    assertError(send('GET', '/holdings?cursor='.$page['nextCursor']), 422, 'INVALID_FIELD', '/cursor');
    data(send('PUT', '/admin/grants', ['accountId' => uid(84), 'grants' => [
        ['name' => 'read', 'placeId' => uid(20), 'mode' => 'direct'],
        ['name' => 'receipt', 'placeId' => uid(20), 'mode' => 'direct'],
        ['name' => 'catalog_read', 'mode' => 'direct'],
    ]]), 200);
    assertError(send('POST', '/receipts', $body, actor: 84, headers: $key), 404, 'NOT_FOUND');
    $newPlace = ['lines' => [line(['to' => uid(20)], '2', 8)]];
    assertError(send('POST', '/receipts', $newPlace, actor: 84, headers: $key), 404, 'NOT_FOUND');
    expect(data(send('POST', '/receipts', $newPlace, actor: 84))['placeIds'])->toBe([uid(20)]);
});

test('settlement loss stays visible after recovery and later discovery names the reversal', function (): void {
    data(receive(26, '1', 5, null, 45));
    $loan = data(send('POST', '/loans', [
        'memberId' => uid(47), 'dueOn' => '2028-02-29',
        'lines' => [line(['from' => uid(26), 'loanAllocationIds' => [uid(49)]], '1', 5, null, 45)],
    ]));
    expect($loan['loanAllocationIds'])->toBe([uid(49)]);
    expect(data(send('GET', '/loans/'.$loan['eventId']), 200)['dueOn'])->toBe('2028-02-29');
    $settle = ['lines' => [[
        'loanAllocationId' => uid(49), 'memberId' => uid(47), 'unitId' => uid(45),
        'qty' => '1', 'outcome' => 'lost',
    ]]];
    $lost = data(send('POST', '/settlements', $settle));
    assertError(send('POST', '/settlements', $settle), 409, 'LOAN_REMAINDER', '/lines/0');
    assertError(send('POST', '/counts', [
        'id' => uid(119), 'placeIds' => [uid(27)],
        'observations' => [['key' => holdingKey(27, 5, unit: 45), 'qty' => '1']],
    ]), 409, 'DEPENDENCY', '/observations/0');
    $body = [
        'unitId' => uid(45), 'loanAllocationId' => uid(49), 'sourceEventId' => $lost['eventId'],
        'fromState' => 'lost', 'to' => uid(27), 'condition' => 'damaged', 'reason' => 'Synthetic discovery',
    ];
    $recovery = data(send('POST', '/custody-recoveries', $body));
    assertError(send('POST', '/custody-recoveries', $body), 409, 'DEPENDENCY');
    expect(data(send('GET', '/losses?placeId='.uid(26)), 200)['rows'][0]['eventId'])->toBe($lost['eventId']);
    $reverse = data(send('POST', '/events/'.$recovery['eventId'].'/corrections', ['mode' => 'reverse', 'reason' => 'Wrong place']));
    $body['sourceEventId'] = $reverse['eventId'];
    expect(data(send('POST', '/custody-recoveries', $body))['originalId'])->toBe($reverse['eventId']);
    $db = fixtureDb();
    $bad = $db->query(
        'SELECT count(*) FROM kufang.serial_presence s JOIN kufang.event e ON e.id = s.from_event_id
         WHERE lower(s.ord_span) <> extract(epoch FROM e.effective_at) * 1000000 * 10000000000000000000 + e.id',
    )->fetchColumn();
    expect((int) $bad)->toBe(0);
});

test('damage consumption and inverse remain linked to their exact arrival', function (): void {
    $receipt = data(receive(28, '4'));
    $event = data(send('POST', '/damage', ['lines' => [line(['from' => uid(28), 'to' => uid(28)], '3')]]));
    $db = fixtureDb();
    $arrival = (string) $db->query('SELECT id FROM kufang.stock_delta WHERE qty > 0 AND event_id = '.(int) $event['eventId'])->fetchColumn();
    $fit = (string) $db->query('SELECT id FROM kufang.stock_delta WHERE qty > 0 AND event_id = '.(int) $receipt['eventId'])->fetchColumn();
    $before = counts();
    $repairRequest = static fn (array $uses) => ['lines' => [line(['from' => uid(28), 'to' => uid(28)], '2', damage: $uses)]];
    assertError(send('POST', '/repairs', $repairRequest([['deltaId' => $arrival, 'qty' => '1']])),
        422, 'ALLOCATION_MISMATCH', '/lines/0/allocations/0/damageFrom');
    assertError(send('POST', '/repairs', $repairRequest([['deltaId' => '9223372036854775807', 'qty' => '2']])), 404, 'NOT_FOUND');
    assertError(send('POST', '/repairs', $repairRequest([['deltaId' => $arrival, 'qty' => '1'], ['deltaId' => $fit, 'qty' => '1']])),
        409, 'DEPENDENCY', '/lines/0/allocations/0/damageFrom/1');
    expect(counts())->toBe($before);
    $repair = data(send('POST', '/repairs', ['lines' => [line(
        ['from' => uid(28), 'to' => uid(28)], '2', damage: [['deltaId' => $arrival, 'qty' => '2']],
    )]]));
    assertError(send('POST', '/repairs', $repairRequest([['deltaId' => $arrival, 'qty' => '2']])),
        409, 'DEPENDENCY', '/lines/0/allocations/0/damageFrom/0');
    assertError(send('POST', '/events/'.$event['eventId'].'/corrections', ['mode' => 'reverse', 'reason' => 'Cannot remove consumed arrival']), 409, 'DEPENDENCY');
    data(send('POST', '/events/'.$repair['eventId'].'/corrections', ['mode' => 'reverse', 'reason' => 'Undo repair']));
    data(send('POST', '/events/'.$event['eventId'].'/corrections', ['mode' => 'reverse', 'reason' => 'Undo damage']));
    $uses = $db->query('SELECT qty FROM kufang.damage_use WHERE arrival_id = '.(int) $arrival.' ORDER BY effect_id')->fetchAll(PDO::FETCH_COLUMN);
    expect(array_map(Wire::decimal(...), $uses))->toBe(['2', '-2', '3']);
});

test('commissioning replacement is complete, supports shelf movement, and closes permanently', function (): void {
    $request = ['roomId' => uid(30), 'expectedRevision' => 0, 'targets' => [
        ['key' => holdingKey(42, 9, unit: 46), 'qty' => '1.000'],
        ['key' => holdingKey(42), 'qty' => '-0.000'],
        ['key' => holdingKey(30), 'qty' => '10.00'],
    ]];
    assertError(receive(30), 409, 'ROOM_PHASE');
    $first = data(send('POST', '/openings/replace', $request));
    expect($first['revision'])->toBe(1);
    $key = ['Idempotency-Key' => uid(97)];
    $replacement = ['roomId' => uid(30), 'expectedRevision' => 1, 'targets' => [
        ['key' => holdingKey(30, 9, unit: 46), 'qty' => '1'],
    ]];
    $second = data(send('POST', '/openings/replace', $replacement, headers: $key));
    expect($second['revision'])->toBe(2);
    $db = fixtureDb();
    $evidence = $db->prepare('SELECT before_rows, target_rows FROM kufang.opening_revision WHERE event_id = ?');
    $firstBefore = [
        ['key' => holdingKey(30), 'qty' => '10'],
        ['key' => holdingKey(42, 9, unit: 46), 'qty' => '1'],
    ];
    $evidence->execute([$first['eventId']]);
    [$before, $target] = $evidence->fetch(PDO::FETCH_NUM);
    expect(json_decode($before, true))->toBe([])
        ->and(Wire::canonical(json_decode($target)))->toBe(Wire::canonical($firstBefore));
    $evidence->execute([$second['eventId']]);
    [$before, $target] = $evidence->fetch(PDO::FETCH_NUM);
    expect(Wire::digest(json_decode($before)))->toBe(Wire::digest($firstBefore))
        ->and(Wire::canonical(json_decode($target)))->toBe(Wire::canonical($replacement['targets']));

    $rows = data(send('GET', '/holdings?placeId='.uid(30)), 200)['rows'];
    expect(array_column($rows, 'qty'))->toBe(['1'])->and($rows[0]['unitId'])->toBe(uid(46));
    expect(data(send('POST', '/rooms/'.uid(30).'/go-live', ['expectedRevision' => 2]), 200)['phase'])->toBe('live');
    expect(data(send('POST', '/openings/replace', $replacement, headers: $key)) == $second)->toBeTrue();
    assertError(send('POST', '/openings/replace', $replacement), 409, 'STALE_VERSION');
    assertError(send('POST', '/openings/replace', array_replace($replacement, ['expectedRevision' => 3])), 409, 'ROOM_PHASE');
    assertError(send('POST', '/places/'.uid(30).'/retire', ['expectedRevision' => 3]), 409, 'REFERENCE_IN_USE');
});

test('rollback and serialization retry keep each projection and receipt atomic', function (): void {
    $key = ['Idempotency-Key' => uid(98)];
    $before = counts();
    assertError(receive(31, '2', headers: $key + ['X-P3A-Fault' => 'rollback-before-commit']), 503, 'RETRYABLE');
    expect(counts())->toBe($before);
    data(receive(31, '2', headers: $key + ['X-P3A-Fault' => 'serialization-once-before-commit']));
    expect(counts())->toBe(array_map(static fn ($count) => $count + 1, $before));
    data(receive(31, '2', headers: $key));
    expect(counts())->toBe(array_map(static fn ($count) => $count + 1, $before));
});

test('backdated posting with enough current stock cannot make the historical fold negative', function (): void {
    data(receive(32, '2', headers: ['X-P3A-Clock' => '2026-10-10T01:00:00.000000Z']));
    $input = ['purpose' => 'distribution', 'effectiveAt' => '2026-10-09T01:00:00Z',
        'lines' => [line(['from' => uid(32), 'condition' => 'fit'])]];
    $before = counts();
    assertError(send('POST', '/issues', $input), 409, 'NEGATIVE_PREFIX');
    expect(counts())->toBe($before);
    $now = data(send('GET', '/balances?itemId='.uid(3).'&placeId='.uid(32)), 200);
    $past = data(send('GET', '/balances?itemId='.uid(3).'&placeId='.uid(32).'&asOf=2026-10-09T01:00:00Z'), 200);
    expect($now['fit'])->toBe('2')->and($past['fit'])->toBe('0');
});

test('opposing transfer legs keep a zero-net effective event and stale a count review', function (): void {
    data(receive(34, '2'));
    data(receive(35, '2'));
    $review = data(send('POST', '/counts', [
        'id' => uid(96), 'placeIds' => [uid(34), uid(35)], 'observations' => [['key' => holdingKey(34), 'qty' => '2']],
    ]));
    $result = data(send('POST', '/transfers', ['lines' => [
        line(['from' => uid(34), 'to' => uid(35), 'condition' => 'fit']),
        line(['from' => uid(35), 'to' => uid(34), 'condition' => 'fit']),
    ]]));
    expect((int) fixtureDb()->query('SELECT count(*) FROM kufang.stock_delta WHERE event_id = '.(int) $result['eventId'])->fetchColumn())->toBe(4);
    assertError(send('POST', '/counts/'.uid(96).'/confirm', ['reviewDigest' => $review['reviewDigest']]), 409, 'REVIEW_REQUIRED');
});

test('runtime role has no schema ownership and cannot modify posted ledger', function (): void {
    $db = new PDO(testDsn(), 'kufang_runtime', (string) getenv('DB_PASSWORD'));
    $db->exec('SET ROLE kufang_app; SET search_path TO kufang, public');
    expect($db->query('SELECT current_user')->fetchColumn())->toBe('kufang_app')
        ->and($db->query("SELECT pg_get_userbyid(relowner) FROM pg_class WHERE oid = 'event'::regclass")->fetchColumn())->toBe('kufang_migration');
    expect(fn () => $db->exec("UPDATE event SET note = 'denied'"))->toThrow(PDOException::class, '42501');
    $fold = $db->query('SELECT count(*) FROM holding h WHERE h.qty <> (SELECT COALESCE(sum(d.qty),0) FROM stock_delta d WHERE d.holding_id=h.id)')->fetchColumn();
    expect((int) $fold)->toBe(0);
});

/**
 * @param  array<string, mixed>|null  $body
 * @param  array<string, string>  $headers
 * @return resource
 */
function sendPending(string $path, ?array $body, array $headers, string $method = 'POST')
{
    $stream = stream_socket_client(testSocket());
    stream_set_timeout($stream, 15);
    $bytes = $body === null ? '' : Wire::canonical($body);
    $options = httpOptions($method, $bytes, 80, $headers)['http'];
    // A close-delimited response keeps this barrier client independent of chunk framing.
    fwrite($stream, "$method /api/v1$path HTTP/1.0\r\nHost: ".testHost()."\r\n".$options['header']
        ."\r\nContent-Length: ".strlen($bytes)."\r\n\r\n".$bytes);

    return $stream;
}

/**
 * @param  resource  $stream
 * @return array{int, array<string, mixed>, list<string>}
 */
function pendingResponse($stream): array
{
    $response = stream_get_contents($stream);
    fclose($stream);
    [$headers, $payload] = explode("\r\n\r\n", $response, 2);

    return [(int) explode(' ', $headers, 3)[1], json_decode($payload, true, 512, JSON_THROW_ON_ERROR), explode("\r\n", $headers)];
}

function observeWait(PDO $db, string $sql, int $value, int $timeoutSeconds = 3): int
{
    $query = $db->prepare($sql);
    $until = hrtime(true) + $timeoutSeconds * 1_000_000_000;
    do {
        $query->execute([$value]);
        $pid = $query->fetchColumn();
        if ($pid !== false) {
            return (int) $pid;
        }
        usleep(10000);
    } while (hrtime(true) < $until);
    throw new RuntimeException('Writer did not reach the PostgreSQL wait checkpoint');
}

function gatePid(PDO $db, int $gate, int $timeoutSeconds = 3): int
{
    return observeWait($db, "SELECT pid FROM pg_locks WHERE locktype='advisory' AND classid=1345536257 AND objid=? AND NOT granted", $gate, $timeoutSeconds);
}

function writerBlockedBy(PDO $db, int $pid): int
{
    return observeWait($db, 'SELECT pid FROM pg_stat_activity WHERE ?::integer = ANY(pg_blocking_pids(pid))', $pid);
}

test('business guards serialize two real writers while an independent reader sees no pending effects', function (): void {
    data(receive(36, '2'));
    $before = counts();
    $ctl = fixtureDb();
    $reader = fixtureDb();
    $gate = 4647;
    $ctl->exec("SELECT pg_advisory_lock(1345536257, $gate)");
    $body = ['purpose' => 'distribution', 'lines' => [line(['from' => uid(36), 'condition' => 'fit'], '2')]];
    try {
        $first = sendPending('/issues', $body, ['X-P3A-Gate-After-Guards' => (string) $gate]);
        $pid = gatePid($reader, $gate);
        $second = sendPending('/issues', $body, []);
        expect(writerBlockedBy($reader, $pid))->not->toBe($pid);
        expect(counts())->toBe($before);
    } finally {
        $ctl->exec("SELECT pg_advisory_unlock(1345536257, $gate)");
    }
    data(pendingResponse($first));
    assertError(pendingResponse($second), 409, 'INSUFFICIENT_STOCK', '/lines/0');
    expect(counts())->toBe(array_map(static fn ($v) => $v + 1, $before));
});

test('same key waits after claim and replays while the commit acknowledgement is held', function (): void {
    $before = counts();
    $ctl = fixtureDb();
    $reader = fixtureDb();
    $claim = 4648;
    $ack = 4649;
    $ctl->exec("SELECT pg_advisory_lock(1345536257, $claim), pg_advisory_lock(1345536257, $ack)");
    $body = ['lines' => [line(['to' => uid(37)], '2')]];
    $key = ['Idempotency-Key' => uid(99)];
    try {
        $first = sendPending('/receipts', $body, $key + [
            'X-P3A-Gate-After-Claim' => (string) $claim, 'X-P3A-Gate-After-Commit' => (string) $ack,
        ]);
        $pid = gatePid($reader, $claim);
        $second = sendPending('/receipts', $body, $key);
        expect(writerBlockedBy($reader, $pid))->not->toBe($pid);
        expect(counts())->toBe($before);
        $ctl->exec("SELECT pg_advisory_unlock(1345536257, $claim)");
        expect(gatePid($reader, $ack))->toBe($pid);
        expect(counts())->toBe(array_map(static fn ($v) => $v + 1, $before));
        $replayed = pendingResponse($second);
        expect($replayed[2])->toContain('Idempotency-Replayed: true');
    } finally {
        $ctl->exec('SELECT pg_advisory_unlock_all()');
    }
    expect(data($replayed) == data(pendingResponse($first)))->toBeTrue();
});

test('catalog aliases resolve to the original identity and retain tracked evidence', function (): void {
    $item = [
        'id' => uid(11), 'code' => 'NEW-CODE', 'aliases' => ['RESERVED', 'ALPHA'],
        'name' => 'Fixture catalog', 'description' => '', 'baseUnit' => 'ea', 'tracking' => 'none',
        'isSet' => false, 'conversions' => [],
    ];
    expect(data(send('POST', '/items', $item))['aliases'])->toBe(['ALPHA', 'RESERVED']);
    data(receive(38, '1', 11));
    $edit = array_diff_key($item, ['id' => 0, 'aliases' => 0]);
    $edit['code'] = 'REVISED';
    $edit['expectedVersion'] = 1;
    $edit['retired'] = false;
    expect(data(send('PUT', '/items/'.uid(11), $edit), 200)['aliases'])->toBe(['ALPHA', 'NEW-CODE', 'RESERVED']);
    expect(data(send('GET', '/scan?code=NEW-CODE'), 200)['itemId'])->toBe(uid(11));
    assertError(send('PUT', '/items/'.uid(11), $edit), 409, 'STALE_VERSION');
    $edit['expectedVersion'] = 2;
    $edit['tracking'] = 'serial';
    assertError(send('PUT', '/items/'.uid(11), $edit), 409, 'REFERENCE_IN_USE');
});

test('lot edits keep posting-time revision and project current evidence into historical reads', function (): void {
    $create = [
        'id' => uid(50), 'itemId' => uid(4), 'code' => 'KNOWN-LATER', 'precision' => 'unknown',
    ];
    expect(data(send('POST', '/lots', $create))['precision'])->toBe('unknown');
    $receipt = data(receive(39, '2', 4, 50));
    expect($receipt['expiredLotIds'])->toBe([]);
    $update = ['precision' => 'month', 'first' => '2028-02-01', 'last' => '2028-02-29', 'expectedVersion' => 1];
    expect(data(send('PUT', '/lots/'.uid(50), $update), 200)['version'])->toBe(2);
    assertError(send('PUT', '/lots/'.uid(50), $update), 409, 'STALE_VERSION');
    $lotRevision = fixtureDb()->query('SELECT lot_revision FROM kufang.allocation WHERE event_id='.(int) $receipt['eventId'])->fetchColumn();
    expect((int) $lotRevision)->toBe(1);
    $page = data(send('GET', '/holdings?lotId='.uid(50).'&asOf='.Harness::CLOCK), 200);
    expect($page['rows'][0]['expiry'])->toBe('valid');
});

test('signed count observes zero while a blank row preserves the reviewed quantity', function (): void {
    data(receive(40, '3'));
    data(receive(40, '2', 4, 44));
    $review = data(send('POST', '/counts', [
        'id' => uid(95), 'placeIds' => [uid(40)],
        'observations' => [['key' => holdingKey(40), 'qty' => '0']],
    ]));
    expect(array_column($review['rows'], 'observed'))->toBe(['0', null]);
    $confirmed = data(send('POST', '/counts/'.uid(95).'/confirm', ['reviewDigest' => $review['reviewDigest']]));
    expect($confirmed['lineCount'])->toBe(1);
    expect(array_column(data(send('GET', '/holdings?placeId='.uid(40)), 200)['rows'], 'qty'))->toBe(['2']);
    $nextReview = data(send('POST', '/counts', [
        'id' => uid(114), 'placeIds' => [uid(40)],
        'observations' => [['key' => holdingKey(40, 4, 44), 'qty' => '2']],
    ]));
    expect(array_column($nextReview['rows'], 'baseline'))->toBe(['0', '2'])
        ->and(array_column($nextReview['rows'], 'observed'))->toBe([null, '2']);
});

test('a 1000-line command remains atomic across a late line failure and before commit', function (): void {
    $line = line(['to' => uid(41)]);
    $input = ['lines' => array_fill(0, 1000, $line)];
    $tooLong = ['lines' => [...$input['lines'], $line]];
    $bad = $input;
    $bad['lines'][999]['allocations'][0]['qty'] = '2';
    $before = counts();
    assertError(send('POST', '/receipts', $tooLong), 413, 'LIMIT');
    assertError(send('POST', '/receipts', $bad), 422, 'ALLOCATION_MISMATCH', '/lines/999/allocations');
    expect(counts())->toBe($before);
    $ctl = fixtureDb();
    $reader = fixtureDb();
    $gate = 4650;
    $ctl->exec("SELECT pg_advisory_lock(1345536257, $gate)");
    $key = ['Idempotency-Key' => uid(110)];
    try {
        $pending = sendPending('/receipts', $input, $key + ['X-P3A-Gate-Before-Commit' => (string) $gate]);
        expect(gatePid($reader, $gate, timeoutSeconds: 12))->toBeGreaterThan(0);
        expect(counts())->toBe($before);
    } finally {
        $ctl->exec('SELECT pg_advisory_unlock_all()');
        if (isset($pending)) {
            $response = pendingResponse($pending);
        }
    }
    expect(data($response)['lineCount'])->toBe(1000);
    $posted = counts();
    expect($posted)->toBe([$before[0] + 1, $before[1] + 1000, $before[2] + 1, $before[3] + 1]);
    expect(data(send('POST', '/receipts', $input, headers: $key))['lineCount'])->toBe(1000);
    expect(counts())->toBe($posted);
});

test('revoked or expired session cannot post and approval mode denies a new disposal', function (): void {
    $db = fixtureDb();
    $db->prepare('UPDATE kufang.account SET enabled=false WHERE id=?')->execute([uid(84)]);
    assertError(send('GET', '/holdings', actor: 84), 401, 'UNAUTHENTICATED');
    assertError(send('GET', '/holdings', headers: ['X-P3A-Clock' => '2027-01-01T00:00:00.000000Z']), 401, 'UNAUTHENTICATED');
    $db->prepare("UPDATE kufang.capability SET mode='approval' WHERE name='dispose' AND account_id=?")->execute([uid(80)]);
    try {
        $before = counts();
        assertError(send('POST', '/issues', [
            'purpose' => 'dispose', 'lines' => [line(['from' => uid(41), 'condition' => 'fit'])],
        ]), 409, 'APPROVAL_REQUIRED');
        expect(counts())->toBe($before);
    } finally {
        $db->prepare("UPDATE kufang.capability SET mode='direct' WHERE name='dispose' AND account_id=?")->execute([uid(80)]);
    }
    data(send('POST', '/issues', [
        'purpose' => 'dispose', 'lines' => [line(['from' => uid(41), 'condition' => 'fit'])],
    ]));
});

test('multi-member settlement binds each allocation and respects each remainder independently', function (): void {
    data(receive(33, '5', 4, 44));
    foreach ([47 => 52, 48 => 53] as $member => $loan) {
        data(send('POST', '/loans', [
            'memberId' => uid($member),
            'lines' => [line(['from' => uid(33), 'loanAllocationIds' => [uid($loan)]], '2', 4, 44)],
        ]));
    }
    $entry = ['loanAllocationId' => uid(52), 'memberId' => uid(47), 'qty' => '1', 'lotId' => uid(44), 'outcome' => 'returned', 'to' => uid(21)];
    $other = ['loanAllocationId' => uid(53), 'memberId' => uid(48), 'qty' => '1', 'lotId' => uid(44), 'outcome' => 'damaged', 'to' => uid(21)];
    assertError(send('POST', '/settlements', ['lines' => [$entry, array_replace($other, ['memberId' => uid(47)])]]), 409, 'DEPENDENCY', '/lines/1');
    $result = data(send('POST', '/settlements', ['lines' => [$entry, $other, array_replace($other, ['outcome' => 'lost', 'to' => null])]]));
    expect($result['loanAllocationIds'])->toBe([uid(52), uid(53), uid(53)]);
    $at = '?placeId='.uid(33).'&itemId='.uid(4);
    expect(data(send('GET', '/balances'.$at), 200)['outstanding'])->toBe('1');
    expect(count(data(send('GET', '/losses?placeId='.uid(33)), 200)['rows']))->toBe(1);
});

test('on-loan recovery posts the staff outcome and physical-loss recovery preserves the loss', function (): void {
    data(send('POST', '/units/tracked', ['id' => uid(54), 'itemId' => uid(5), 'assetTag' => 'FOUND-ON-LOAN']));
    data(send('POST', '/units/tracked', ['id' => uid(55), 'itemId' => uid(5), 'assetTag' => 'FOUND-LOST']));
    data(receive(31, '1', 5, unit: 54));
    data(receive(31, '1', 5, unit: 55));
    $loan = data(send('POST', '/loans', [
        'memberId' => uid(47), 'lines' => [line(['from' => uid(31), 'loanAllocationIds' => [uid(56)]], '1', 5, unit: 54)],
    ]));
    $before = counts();
    assertError(send('POST', '/counts', [
        'id' => uid(115), 'placeIds' => [uid(32)],
        'observations' => [['key' => holdingKey(32, 5, unit: 54), 'qty' => '1']],
    ]), 409, 'DEPENDENCY', '/observations/0');
    expect(counts())->toBe($before);
    expect(fixtureDb()->query("SELECT count(*) FROM kufang.count_session WHERE id='".uid(115)."'")->fetchColumn())->toBe(0);
    $recovery = ['unitId' => uid(54), 'sourceEventId' => $loan['eventId'], 'loanAllocationId' => uid(56),
        'fromState' => 'on_loan', 'to' => uid(32), 'condition' => 'fit', 'reason' => 'Fixture discovery'];
    assertError(send('POST', '/settlements', [
        'effectiveAt' => '2026-10-15T15:59:59.999999Z',
        'lines' => [['loanAllocationId' => uid(56), 'memberId' => uid(47), 'unitId' => uid(54), 'qty' => '1', 'outcome' => 'lost']],
    ]), 409, 'LOAN_CHRONOLOGY', '/lines/0');
    assertError(send('POST', '/custody-recoveries', array_replace($recovery, ['unitId' => uid(55)])), 409, 'DEPENDENCY');
    assertError(send('POST', '/custody-recoveries', array_replace($recovery, ['sourceEventId' => '9223372036854775807'])), 404, 'NOT_FOUND');
    assertError(send('POST', '/custody-recoveries', array_replace($recovery, ['loanAllocationId' => uid(128)])), 404, 'NOT_FOUND');
    $posted = data(send('POST', '/custody-recoveries', $recovery));
    $outcome = fixtureDb()->query('SELECT outcome FROM kufang.loan_delta WHERE event_id='.(int) $posted['eventId'])->fetchColumn();
    expect($outcome)->toBe('recovered_by_staff')
        ->and(data(send('GET', '/loans/'.$loan['eventId']), 200)['allocations'][0]['remaining'])->toBe('0');
    $loss = data(send('POST', '/issues', [
        'purpose' => 'loss', 'lines' => [line(['from' => uid(31), 'condition' => 'fit'], '1', 5, unit: 55)],
    ]));
    $prior = data(send('GET', '/losses?placeId='.uid(31)), 200);
    expect($prior['rows'][0]['kind'])->toBe('physical');
    data(send('POST', '/custody-recoveries', array_replace($recovery, [
        'unitId' => uid(55), 'sourceEventId' => $loss['eventId'], 'loanAllocationId' => null, 'fromState' => 'lost',
    ])));
    expect(data(send('GET', '/losses?placeId='.uid(31)), 200))->toBe($prior);
});

test('rediscovery after reversal guards the physical loss origin and new destination', function (): void {
    $a = uid(156);
    $b = uid(157);
    $c = uid(158);
    $unit = uid(150);
    $item = uid(151);
    $db = fixtureDb();
    $db->exec('SET search_path = kufang, public');
    $db->prepare("INSERT INTO item (id,name,base_unit,tracking) VALUES (?,'Synthetic serial','ea','serial')")->execute([$item]);
    data(send('POST', '/units/tracked', ['id' => $unit, 'itemId' => $item, 'assetTag' => 'RECOVERY-REVERSED']));
    data(receive(156, '1', 151, unit: 150));
    $lost = data(send('POST', '/issues', [
        'purpose' => 'loss', 'lines' => [line(['from' => $a, 'condition' => 'fit'], '1', 151, unit: 150)],
    ]));
    $recovery = ['unitId' => $unit, 'sourceEventId' => $lost['eventId'], 'fromState' => 'lost',
        'to' => $b, 'condition' => 'fit', 'reason' => 'Synthetic finding'];
    $found = data(send('POST', '/custody-recoveries', $recovery));
    $reverse = data(send('POST', '/events/'.$found['eventId'].'/corrections', [
        'mode' => 'reverse', 'reason' => 'Synthetic reversal',
    ]));
    $db->prepare("INSERT INTO capability VALUES (?,'read',?,'direct')")->execute([uid(86), $a]);
    expect(data(send('GET', '/scan?code=RECOVERY-REVERSED', actor: 86), 200)['id'])->toBe($unit);

    foreach ([[156, uid(152), '16:01'], [157, uid(153), '16:03']] as [$room, $count, $clock]) {
        $headers = ['X-P3A-Clock' => '2026-10-15T'.$clock.':00.000000Z'];
        $review = data(send('POST', '/counts', [
            'id' => $count, 'placeIds' => [uid($room)],
            'observations' => [['key' => holdingKey($room, 151, unit: 150), 'qty' => '0']],
        ], headers: $headers));
        data(send('POST', '/counts/'.$count.'/confirm', ['reviewDigest' => $review['reviewDigest']], headers: $headers));
    }
    $recovery = array_replace($recovery, ['sourceEventId' => $reverse['eventId'], 'to' => $c]);
    $headers = ['Idempotency-Key' => uid(154)];
    assertError(send('POST', '/custody-recoveries', $recovery, headers: $headers), 409, 'COUNT_BOUNDARY');
    $db->prepare("INSERT INTO capability VALUES (?,'recover_custody',?,'deny')")->execute([uid(80), $b]);
    $db->prepare('UPDATE item SET retired = true WHERE id = ?')->execute([$item]);
    $db->beginTransaction();
    try {
        $db->prepare('SELECT id FROM place WHERE id = ? FOR UPDATE')->execute([$b]);
        $result = data(send('POST', '/custody-recoveries', $recovery, headers: $headers + [
            'X-P3A-Clock' => '2026-10-15T16:02:00.000000Z',
        ]));
    } finally {
        $db->rollBack();
    }
    expect($result['placeIds'])->toBe([$a, $c]);
    $places = $db->prepare('SELECT place_id FROM event_place WHERE event_id = ? ORDER BY place_id');
    $places->execute([$result['eventId']]);
    expect($places->fetchAll(PDO::FETCH_COLUMN))->toBe([$a, $c]);

    assertError(send('POST', '/receipts', ['lines' => [line(['to' => $c], '1', 151, unit: 150, entry: 'unknown')]]),
        422, 'UNREPRESENTABLE_QTY', '/lines/0/entryUnit');
    assertError(receive(158, '1', 151, unit: 150), 409, 'DEPENDENCY', '/lines/0/itemId');
});

test('D-023 site-date floor applies to effective time, observations and historical cutoffs', function (): void {
    $floor = '0001-01-01T04:56:02.000000Z';
    $early = '0001-01-01T04:56:01.999999Z';
    $offset = '0001-01-01T00:00:00-04:56';
    $key = ['Idempotency-Key' => uid(112)];
    $receipt = ['lines' => [line(['to' => uid(38)])]];
    $count = ['id' => uid(113), 'placeIds' => [uid(38)], 'observations' => [['key' => holdingKey(38), 'qty' => '1']]];
    $query = '?itemId='.uid(3).'&placeId='.uid(38).'&asOf=';
    $before = counts();
    assertError(send('POST', '/receipts', $receipt + ['effectiveAt' => $early], headers: $key), 422, 'INVALID_TIME', '/effectiveAt');
    assertError(send('POST', '/receipts', $receipt + ['effectiveAt' => $offset], headers: $key), 422, 'INVALID_TIME', '/effectiveAt');
    assertError(send('POST', '/receipts', $receipt + ['effectiveAt' => '0001-01-01T00:00:00+01:00'], headers: $key), 422, 'INVALID_FIELD', '/effectiveAt');
    assertError(send('POST', '/counts', $count + ['observedAt' => $early], headers: $key), 422, 'INVALID_TIME', '/observedAt');
    assertError(send('GET', '/balances'.$query.rawurlencode($early)), 422, 'INVALID_TIME', '/asOf');
    assertError(send('GET', '/holdings?asOf='.rawurlencode($early).'&q=%00'), 422, 'INVALID_TIME', '/asOf');
    expect(counts())->toBe($before);
    expect(fixtureDb()->query("SELECT count(*) FROM kufang.count_session WHERE id='".uid(113)."'")->fetchColumn())->toBe(0);

    $posted = data(send('POST', '/receipts', $receipt + ['effectiveAt' => $floor], headers: $key));
    expect($posted['effectiveAt'])->toBe($floor)->and($posted['businessDate'])->toBe('0001-01-01');
    $review = data(send('POST', '/counts', $count + ['observedAt' => $floor], headers: $key));
    expect($review['observedAt'])->toBe($floor)->and($review['rows'][0]['baseline'])->toBe('1');
    expect(data(send('GET', '/balances'.$query.rawurlencode($floor)), 200)['onHand'])->toBe('1');
    expect(data(send('GET', '/balances'.$query.'9999-12-31T23:59:59.999999Z'), 200)['onHand'])->toBe('1');
});

test('read-only reconciliation agrees with physical, borrower and serial projections', function (): void {
    $reader = new PDO(testDsn(), 'oracle_reader', (string) getenv('KUFANG_TEST_ORACLE_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    expect($reader->query('SHOW default_transaction_read_only')->fetchColumn())->toBe('on');
    $reader->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    try {
        $inconsistent = $reader->query(<<<'SQL'
            WITH h_delta AS (SELECT holding_id, sum(qty) AS qty FROM stock_delta GROUP BY holding_id),
                 l_delta AS (SELECT loan_allocation_id, sum(qty) AS qty FROM loan_delta GROUP BY loan_allocation_id),
                 bad_h AS (
                     SELECT 1 FROM holding h LEFT JOIN h_delta d ON d.holding_id=h.id WHERE h.qty<>COALESCE(d.qty,0)
                 ),
                 bad_l AS (
                     SELECT 1 FROM loan_allocation a LEFT JOIN l_delta d ON d.loan_allocation_id=a.id
                     WHERE a.remaining<>COALESCE(d.qty,0)
                 ),
                 required_active AS (
                     SELECT tracked_unit_id, id AS holding_id, NULL::uuid AS loan_id FROM holding
                     WHERE tracked_unit_id IS NOT NULL AND qty=1
                     UNION ALL
                     SELECT a.tracked_unit_id, NULL::bigint, la.id FROM loan_allocation la
                     JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no)=(la.checkout_id,la.line_no,la.allocation_no)
                     WHERE a.tracked_unit_id IS NOT NULL AND la.remaining=1
                 ),
                 actual_active AS (
                     SELECT tracked_unit_id, holding_id, loan_allocation_id AS loan_id FROM serial_presence WHERE to_event_id IS NULL
                 ),
                 missing_active AS (SELECT * FROM required_active EXCEPT ALL SELECT * FROM actual_active),
                 extra_active AS (SELECT * FROM actual_active EXCEPT ALL SELECT * FROM required_active),
                 bad_bounds AS (
                     SELECT 1 FROM serial_presence s JOIN event f ON f.id=s.from_event_id LEFT JOIN event t ON t.id=s.to_event_id
                     WHERE lower(ord_span) <> extract(epoch FROM f.effective_at) * 1000000 * 10000000000000000000 + f.id
                        OR upper(ord_span) IS DISTINCT FROM extract(epoch FROM t.effective_at) * 1000000 * 10000000000000000000 + t.id
                 )
            SELECT (SELECT count(*) FROM bad_h), (SELECT count(*) FROM bad_l), (SELECT count(*) FROM missing_active),
                   (SELECT count(*) FROM extra_active), (SELECT count(*) FROM bad_bounds)
            SQL)->fetch(PDO::FETCH_NUM);
        expect($inconsistent)->toBe([0, 0, 0, 0, 0]);
    } finally {
        $reader->rollBack();
    }
    expect(fn () => $reader->exec('DELETE FROM audit'))->toThrow(PDOException::class);
});

test('D-026 checks commissioning revision before live phase and keeps the completed receipt replayable', function (): void {
    $room = uid(57);
    $input = ['roomId' => $room, 'expectedRevision' => 0, 'targets' => []];
    $key = ['Idempotency-Key' => uid(116)];
    $opened = data(send('POST', '/openings/replace', $input, headers: $key));
    expect($opened['revision'])->toBe(1);
    $closed = data(send('POST', '/rooms/'.$room.'/go-live', ['expectedRevision' => 1]), 200);
    expect($closed['revision'])->toBe(2);
    $before = counts();
    assertError(send('POST', '/openings/replace', $input), 409, 'STALE_VERSION');
    assertError(send('POST', '/openings/replace', array_replace($input, ['expectedRevision' => 2])), 409, 'ROOM_PHASE');
    $replay = send('POST', '/openings/replace', $input, headers: $key);
    expect(data($replay) == $opened)->toBeTrue()->and($replay[2])->toContain('Idempotency-Replayed: true');
    expect(counts())->toBe($before);

    $command = 'POST /openings/replace';
    $wire = Wire::parse('{"expectedRevision":2,"roomId":"00000000-0000-4000-8000-000000000001","targets":[]}');
    $digest = Wire::digest([
        'command' => $command, 'contractVersion' => 1, 'input' => Wire::normalize($wire, Wire::schema($command)),
        'target' => (object) [],
    ]);
    expect($digest)->toBe('762e588e1b192895c39a8aad0a282632dc868a5d9c87d00eabba165fd4cef645');
});

test('D-027 chooses custody conflicts in holding order and reports the submitted index', function (): void {
    foreach ([59, 60, 61, 62] as $unit) {
        data(send('POST', '/units/tracked', ['id' => uid($unit), 'itemId' => uid(5), 'assetTag' => 'COUNT-TAG-'.$unit]));
    }
    data(receive(34, '1', 5, unit: 59));
    data(receive(35, '1', 5, unit: 60));
    $attempt = [
        'id' => uid(117), 'placeIds' => [uid(35), uid(34)], 'observations' => [
            ['key' => holdingKey(35, 5, unit: 59), 'qty' => '1'],
            ['key' => holdingKey(34, 5, unit: 59), 'qty' => '0'],
            ['key' => holdingKey(34, 5, unit: 60), 'qty' => '1'],
        ],
    ];
    $before = counts();
    $key = ['Idempotency-Key' => uid(118)];
    assertError(send('POST', '/counts', $attempt, headers: $key), 409, 'DEPENDENCY', '/observations/2');
    expect(counts())->toBe($before);
    expect(fixtureDb()->query("SELECT count(*) FROM kufang.count_session WHERE id='".uid(117)."'")->fetchColumn())->toBe(0);

    $review = data(send('POST', '/counts', [
        'id' => uid(117), 'placeIds' => [uid(34), uid(35)], 'observations' => [
            ['key' => holdingKey(34, 5, unit: 59), 'qty' => '0'],
            ['key' => holdingKey(35, 5, unit: 60), 'qty' => '1'],
            ['key' => holdingKey(35, 5, unit: 61), 'qty' => '1'],
        ],
    ], headers: $key));
    $event = data(send('POST', '/counts/'.uid(117).'/confirm', ['reviewDigest' => $review['reviewDigest']]));
    expect($event['lineCount'])->toBe(2);
    $rows = data(send('GET', '/holdings?itemId='.uid(5).'&placeId='.uid(35)), 200)['rows'];
    expect(array_column($rows, 'unitId'))->toBe([uid(60), uid(61)]);

    $pending = data(send('POST', '/counts', [
        'id' => uid(120), 'placeIds' => [uid(35)],
        'observations' => [['key' => holdingKey(35, 5, unit: 62), 'qty' => '1']],
    ]));
    data(receive(36, '1', 5, unit: 62));
    $beforeConfirm = counts();
    assertError(send('POST', '/counts/'.uid(120).'/confirm', ['reviewDigest' => $pending['reviewDigest']]), 409, 'DEPENDENCY');
    expect(counts())->toBe($beforeConfirm);
    expect(fixtureDb()->query("SELECT event_id FROM kufang.count_session WHERE id='".uid(120)."'")->fetchColumn())->toBeNull();
});

test('D-028 filters item and custody candidates before scan ambiguity', function (): void {
    data(send('POST', '/items', [
        'id' => uid(19), 'code' => 'SCAN-CONFLICT', 'aliases' => ['SCAN-ALIAS'],
        'name' => 'Fixture catalog lookup', 'description' => '', 'baseUnit' => 'ea', 'tracking' => 'none',
        'isSet' => false, 'conversions' => [],
    ]));
    data(receive(22, '2', 19));
    foreach ([63 => 'SCAN-CONFLICT', 64 => 'LOAN-AT-B', 65 => 'NEVER-STOCKED', 66 => 'LOST-AT-B'] as $id => $tag) {
        data(send('POST', '/units/tracked', [
            'id' => uid($id), 'itemId' => uid(5), 'assetTag' => $tag, 'manufacturerSerial' => 'SERIAL-'.$id,
        ]));
    }
    data(receive(22, '1', 5, unit: 63));
    data(receive(22, '1', 5, unit: 64));
    data(receive(22, '1', 5, unit: 66));
    data(send('POST', '/loans', [
        'memberId' => uid(47), 'lines' => [line(['from' => uid(22), 'loanAllocationIds' => [uid(67)]], '1', 5, unit: 64)],
    ]));
    data(send('POST', '/issues', [
        'purpose' => 'loss', 'lines' => [line(['from' => uid(22), 'condition' => 'fit'], '1', 5, unit: 66)],
    ]));
    foreach (['SCAN-CONFLICT', 'SCAN-ALIAS'] as $code) {
        $item = data(send('GET', '/scan?code='.$code, actor: 86), 200);
        expect($item)->toBe(['type' => 'item', 'id' => uid(19), 'itemId' => uid(19)]);
        assertError(send('GET', '/scan?code='.$code, actor: 82), 404, 'NOT_FOUND');
    }
    foreach (['SERIAL-63', 'LOAN-AT-B', 'LOST-AT-B'] as $code) {
        assertError(send('GET', '/scan?code='.$code, actor: 86), 404, 'NOT_FOUND');
        expect(data(send('GET', '/scan?code='.$code), 200)['type'])->toBe('unit');
    }
    expect(data(send('GET', '/scan?code=NEVER-STOCKED', actor: 86), 200)['id'])->toBe(uid(65));
    assertError(send('GET', '/scan?code=NEVER-STOCKED', actor: 82), 404, 'NOT_FOUND');
    assertError(send('GET', '/scan?code=SCAN-CONFLICT'), 409, 'IDENTITY_CONFLICT');

    data(send('POST', '/transfers', ['lines' => [line(
        ['from' => uid(22), 'to' => uid(20), 'condition' => 'fit'], '1', 5, unit: 63,
    )]]));
    expect(data(send('GET', '/scan?code=SCAN-CONFLICT', actor: 82), 200)['id'])->toBe(uid(63));
    assertError(send('GET', '/scan?code=SCAN-CONFLICT', actor: 86), 409, 'IDENTITY_CONFLICT');
});

test('D-029 validates active borrower and donor for intake without stranding an existing loan', function (): void {
    $db = fixtureDb();
    $db->prepare("INSERT INTO kufang.donor VALUES (?,'Fixture active donor',true), (?,'Fixture inactive donor',false)")
        ->execute([uid(68), uid(69)]);
    $receipt = ['lines' => [line(['to' => uid(21)], '4')]];
    $key = ['Idempotency-Key' => uid(123)];
    $before = counts();
    assertError(send('POST', '/receipts', $receipt + ['donorId' => uid(70)], headers: $key), 404, 'NOT_FOUND');
    assertError(send('POST', '/receipts', $receipt + ['donorId' => uid(69)], headers: $key), 409, 'DEPENDENCY', '/donorId');
    expect(counts())->toBe($before);
    data(send('POST', '/receipts', $receipt + ['donorId' => uid(68)], headers: $key));
    $loanKey = ['Idempotency-Key' => uid(124)];
    $loan = ['lines' => [line(['from' => uid(21), 'loanAllocationIds' => [uid(71)]])]];
    $before = counts();
    assertError(send('POST', '/loans', $loan + ['memberId' => uid(72)], headers: $loanKey), 404, 'NOT_FOUND');
    expect(counts())->toBe($before);
    $checkout = data(send('POST', '/loans', $loan + ['memberId' => uid(47)], headers: $loanKey));

    $db->prepare('UPDATE kufang.member SET active=false WHERE id=?')->execute([uid(47)]);
    $before = counts();
    assertError(send('POST', '/loans', [
        'memberId' => uid(47),
        'lines' => [line(['from' => uid(21), 'loanAllocationIds' => [uid(73)]], '4', base: '1')],
    ]), 409, 'DEPENDENCY', '/memberId');
    $entry = ['loanAllocationId' => uid(71), 'qty' => '1', 'outcome' => 'returned', 'to' => uid(21)];
    $settleKey = ['Idempotency-Key' => uid(125)];
    assertError(send('POST', '/settlements', ['lines' => [$entry + ['memberId' => uid(72)]]], headers: $settleKey), 404, 'NOT_FOUND');
    expect(counts())->toBe($before);

    data(send('POST', '/settlements', ['lines' => [$entry + ['memberId' => uid(47)]]], headers: $settleKey));
    expect(data(send('GET', '/loans/'.$checkout['eventId']), 200)['allocations'][0]['remaining'])->toBe('0');
});

test('D-030 checks selected places in submitted order before place visibility', function (): void {
    $request = ['id' => uid(126), 'placeIds' => [uid(20)], 'observations' => [
        ['key' => holdingKey(20), 'qty' => '1'],
        ['key' => holdingKey(22), 'qty' => '0'],
        ['key' => holdingKey(10), 'qty' => '0'],
    ]];
    $key = ['Idempotency-Key' => uid(127)];
    $before = counts();
    assertError(send('POST', '/counts', $request, actor: 86, headers: $key), 422, 'INVALID_FIELD', '/observations/1/key/placeId');
    $request['observations'][1]['key']['placeId'] = uid(10);
    $request['observations'][1]['qty'] = '01';
    assertError(send('POST', '/counts', $request, actor: 86, headers: $key), 422, 'INVALID_FIELD', '/observations/1/key/placeId');
    $request['observations'][1]['key']['condition'] = 'other';
    assertError(send('POST', '/counts', $request, actor: 86, headers: $key), 422, 'INVALID_FIELD', '/observations/1/key/condition');
    $request['placeIds'][] = uid(22);
    $request['observations'] = array_slice($request['observations'], 0, 1);
    assertError(send('POST', '/counts', $request, actor: 86, headers: $key), 404, 'NOT_FOUND');
    expect(counts())->toBe($before);
    expect(fixtureDb()->query("SELECT count(*) FROM kufang.count_session WHERE id='".uid(126)."'")->fetchColumn())->toBe(0);
});

test('whole entry units reject a fractional package even if the base quantity is exact', function (): void {
    $key = ['Idempotency-Key' => uid(150)];
    $before = counts();
    assertError(send('POST', '/receipts', [
        'lines' => [line(['to' => uid(25)], '1.5', entry: 'pack', base: '3')],
    ], headers: $key), 422, 'UNREPRESENTABLE_QTY', '/lines/0/qty');
    expect(counts())->toBe($before);
    $event = data(send('POST', '/receipts', [
        'lines' => [line(['to' => uid(25)], '2', entry: 'pack', base: '4')],
    ], headers: $key));
    $posted = fixtureDb()->query('SELECT qty FROM kufang.stock_delta WHERE event_id='.(int) $event['eventId'])->fetchColumn();
    expect(Wire::decimal($posted))->toBe('4');
});

test('empty opening corrections use the room for visibility and capability', function (): void {
    $room = uid(58);
    $db = fixtureDb();
    $db->prepare("INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase)
        VALUES (?,?,?,'R58','Empty fixture room','room',false,'commissioning')")->execute([$room, uid(90), $room]);
    $opening = data(send('POST', '/openings/replace', ['roomId' => $room, 'expectedRevision' => 0, 'targets' => []]));
    data(send('POST', '/rooms/'.$room.'/go-live', ['expectedRevision' => 1]), 200);
    $path = '/events/'.$opening['eventId'].'/corrections';
    $input = ['mode' => 'provenance', 'reason' => 'Fixture provenance'];
    $key = ['Idempotency-Key' => uid(151)];
    $grant = $db->prepare('INSERT INTO kufang.capability VALUES (?,?,?,?)');
    $grant->execute([uid(82), 'correct', null, 'direct']);
    $before = counts();
    assertError(send('POST', $path, $input, actor: 82, headers: $key), 404, 'NOT_FOUND');
    $grant->execute([uid(82), 'read', $room, 'direct']);
    $grant->execute([uid(82), 'correct', $room, 'deny']);
    assertError(send('POST', $path, $input, actor: 82, headers: $key), 403, 'FORBIDDEN');
    expect(counts())->toBe($before);
    $db->prepare("UPDATE kufang.capability SET mode='direct' WHERE account_id=? AND name='correct' AND place_id=?")
        ->execute([uid(82), $room]);
    $posted = data(send('POST', $path, $input, actor: 82, headers: $key));
    expect($posted['placeIds'])->toBe([$room])->and($posted['lineCount'])->toBe(0);
    assertError(send('GET', '/events/'.$posted['eventId'], actor: 86), 404, 'NOT_FOUND');
});

test('deadlock retry and serialization exhaustion preserve a single business effect', function (): void {
    $key = ['Idempotency-Key' => uid(152)];
    $before = counts();
    assertError(receive(31, '2', headers: $key + ['X-P3A-Fault' => 'serialization-always-before-commit']), 503, 'RETRYABLE');
    expect(counts())->toBe($before);
    data(receive(31, '2', headers: $key + ['X-P3A-Fault' => 'deadlock-once-before-commit']));
    $after = array_map(static fn ($count) => $count + 1, $before);
    expect(counts())->toBe($after);
    data(receive(31, '2', headers: $key));
    expect(counts())->toBe($after);
});

test('a terminated writer and three PostgreSQL deadlocks leave the same key unclaimed', function (): void {
    $db = fixtureDb();
    $db->exec("SET search_path = kufang, public; SET deadlock_timeout = '4s'; SET statement_timeout = '6s'");
    $place = uid(159);
    $gate = 341038;
    $headers = ['Idempotency-Key' => uid(155)];
    $body = ['lines' => [line(['to' => $place])]];
    $before = counts();
    $db->query("SELECT pg_advisory_lock(1345536257, $gate)");
    try {
        $hook = $headers + ['X-P3A-Gate-Before-Commit' => (string) $gate];
        $pending = sendPending('/receipts', $body, $hook);
        $pid = gatePid($db, $gate);
        expect($db->query("SELECT pg_terminate_backend($pid, 3000)")->fetchColumn())->toBeTrue();
        assertError(pendingResponse($pending), 503, 'RETRYABLE');
        expect(counts())->toBe($before);

        $sequence = $db->prepare('SELECT last_value FROM event_id_seq');
        $sequence->execute();
        $start = (int) $sequence->fetchColumn();
        $pending = sendPending('/receipts', $body, $hook);
        $lock = $db->prepare('SELECT id FROM place WHERE id = ? FOR UPDATE');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            observeWait($db, "
                SELECT pid FROM pg_locks WHERE locktype = 'advisory' AND classid = 1345536257
                    AND objid = ? AND NOT granted AND (SELECT last_value FROM event_id_seq) >= ".($start + $attempt),
                $gate,
            );
            // The writer owns this row and waits on our advisory lock, creating a database deadlock.
            $lock->execute([$place]);
        }
        assertError(pendingResponse($pending), 503, 'RETRYABLE');
        $sequence->execute();
        expect((int) $sequence->fetchColumn())->toBe($start + 3);
        expect(counts())->toBe($before);
    } finally {
        $db->query("SELECT pg_advisory_unlock(1345536257, $gate)");
    }
    $posted = data(send('POST', '/receipts', $body, headers: $headers));
    expect(counts())->toBe(array_map(static fn ($count) => $count + 1, $before));
    $replay = send('POST', '/receipts', $body, headers: $headers);
    expect(data($replay) == $posted)->toBeTrue()->and($replay[2])->toContain('Idempotency-Replayed: true');
});

test('holdings keeps its read snapshot across a concurrent receipt commit', function (): void {
    $path = '/holdings?placeId='.uid(39).'&itemId='.uid(8);
    $before = data(send('GET', $path), 200)['rows'];
    expect($before)->toBe([]);
    $ctl = fixtureDb();
    $reader = fixtureDb();
    $writeGate = 4651;
    $readGate = 4652;
    $ctl->exec("SELECT pg_advisory_lock(1345536257, $writeGate), pg_advisory_lock(1345536257, $readGate)");
    try {
        $write = sendPending('/receipts', ['lines' => [line(['to' => uid(39)], '2', 8)]], [
            'X-P3A-Gate-Before-Commit' => (string) $writeGate,
        ]);
        expect(gatePid($reader, $writeGate))->toBeGreaterThan(0);
        $read = sendPending($path, null, ['X-P3A-Gate-Read-Snapshot' => (string) $readGate], method: 'GET');
        expect(gatePid($reader, $readGate))->toBeGreaterThan(0);
        $ctl->exec("SELECT pg_advisory_unlock(1345536257, $writeGate)");
        data(pendingResponse($write));
    } finally {
        $ctl->exec('SELECT pg_advisory_unlock_all()');
    }
    expect(data(pendingResponse($read), 200)['rows'])->toBe($before)
        ->and(array_column(data(send('GET', $path), 200)['rows'], 'qty'))->toBe(['2']);
});

test('current stock, FEFO, loans and loss history use the server effective cutoff', function (): void {
    $place = uid(160);
    $lot = uid(162);
    $loan = uid(163);
    $member = uid(165);
    $db = fixtureDb();
    $db->prepare("INSERT INTO kufang.member VALUES (?,'Synthetic cutoff member',true)")->execute([$member]);
    $db->prepare("INSERT INTO kufang.lot VALUES (?,?,'CUTOFF-LOT')")->execute([$lot, uid(4)]);
    $db->prepare("INSERT INTO kufang.lot_revision (lot_id,revision,precision) VALUES (?,1,'unknown')")->execute([$lot]);
    data(receive(160, '3', 4, lot: 162));
    $checkout = data(send('POST', '/loans', [
        'memberId' => $member, 'lines' => [line(['from' => $place, 'loanAllocationIds' => [$loan]], '1', 4, lot: 162)],
    ]));
    $loanPath = '/loans/'.$checkout['eventId'];
    assertError(send('GET', $loanPath, headers: ['X-P3A-Clock' => '2026-10-15T15:59:00.000000Z']), 404, 'NOT_FOUND');

    $later = ['X-P3A-Clock' => '2026-10-15T16:02:00.000000Z'];
    data(receive(160, '1', 4, lot: 162, headers: $later));
    $loss = data(send('POST', '/settlements', ['lines' => [[
        'loanAllocationId' => $loan, 'memberId' => $member, 'lotId' => $lot, 'qty' => '1', 'outcome' => 'lost',
    ]]], headers: $later));

    $query = '?placeId='.$place.'&itemId='.uid(4);
    foreach (['/holdings', '/fefo'] as $route) {
        $path = $route.$query;
        expect(data(send('GET', $path), 200)['rows'][0]['qty'])->toBe('2')
            ->and(data(send('GET', $path, headers: $later), 200)['rows'][0]['qty'])->toBe('3');
    }
    $balance = data(send('GET', '/balances'.$query), 200);
    expect([$balance['fit'], $balance['outstanding']])->toBe(['2', '1'])
        ->and($balance)->toBe(data(send('GET', '/balances'.$query.'&asOf='.urlencode(Harness::CLOCK)), 200));
    expect(data(send('GET', $loanPath), 200)['allocations'][0]['remaining'])->toBe('1')
        ->and(data(send('GET', $loanPath, headers: $later), 200)['allocations'][0]['remaining'])->toBe('0');
    $lossPath = '/losses?placeId='.$place;
    expect(data(send('GET', $lossPath), 200)['rows'])->toBe([])
        ->and(array_column(data(send('GET', $lossPath, headers: $later), 200)['rows'], 'eventId'))->toBe([$loss['eventId']]);
});

test('all correction modes on a confirmed count honor visibility and action before dependency', function (): void {
    $place = uid(161);
    $count = uid(164);
    $key = holdingKey(161);
    $review = data(send('POST', '/counts', [
        'id' => $count, 'placeIds' => [$place], 'observations' => [['key' => $key, 'qty' => '0']],
    ]));
    $confirmed = data(send('POST', '/counts/'.$count.'/confirm', ['reviewDigest' => $review['reviewDigest']]));
    expect($confirmed['lineCount'])->toBe(0);
    $path = '/events/'.$confirmed['eventId'].'/corrections';
    $before = counts();
    $db = fixtureDb();
    $deny = $db->prepare("INSERT INTO kufang.capability VALUES (?,?,?,'deny')");
    $restore = $db->prepare('DELETE FROM kufang.capability WHERE account_id=? AND name=? AND place_id=?');
    foreach (['reverse', 'adjust', 'provenance'] as $mode) {
        $body = ['mode' => $mode, 'reason' => 'Synthetic count correction'];
        if ($mode === 'adjust') {
            $body['adjustments'] = [['key' => $key, 'delta' => '1']];
        }
        foreach (['read' => [404, 'NOT_FOUND'], 'correct' => [403, 'FORBIDDEN'], 'count' => [403, 'FORBIDDEN'],
            'adjust' => [409, 'DEPENDENCY']] as $grant => [$status, $error]) {
            $parameters = [uid(80), $grant, $place];
            $deny->execute($parameters);
            try {
                assertError(send('POST', $path, $body), $status, $error);
            } finally {
                $restore->execute($parameters);
            }
        }
        assertError(send('POST', $path, $body + ['effectiveAt' => '2026-10-15T16:06:00.000000Z']), 422, 'INVALID_TIME');
    }
    expect(counts())->toBe($before);
});

test('P3b login rotates and logout revokes tokens; login failures share a source window', function (): void {
    $db = fixtureDb();
    $password = 'synthetic fixture '.bin2hex(random_bytes(8));
    $hash = Session::hash($password);
    expect(password_get_info($hash)['options'])->toBe(['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]);
    $db->prepare('INSERT INTO kufang.account (id,login,password_hash) VALUES (?,?,?)')->execute([uid(480), 'p3b-login', $hash]);
    $attempt = ['login' => 'P3B-LOGIN', 'password' => $password];
    $origin = ['Origin' => testOrigin()];
    assertError(send('POST', '/session', $attempt, 180, ['Origin' => 'https://synthetic.invalid']), 403, 'CSRF');
    $first = send('POST', '/session', $attempt, 180, $origin);
    $cookie = static function (array $response): string {
        $header = current(array_filter($response[2], static fn ($value) => str_starts_with(strtolower($value), 'set-cookie: ')));
        expect($header)->toContain('secure')->toContain('httponly')->toContain('samesite=lax');

        return explode(';', substr($header, strlen('set-cookie: ')), 2)[0];
    };
    $firstData = data($first, 200);
    expect($firstData['expiresAt'])->toBe('2026-10-16T00:00:00.000000Z');
    $firstToken = ['Cookie' => $cookie($first)];
    $second = send('POST', '/session', $attempt, 180, $firstToken + $origin);
    $secondData = data($second, 200);
    $secondToken = ['Cookie' => $cookie($second)];
    expect($secondToken)->not->toBe($firstToken);
    assertError(send('GET', '/session', headers: $firstToken), 401, 'UNAUTHENTICATED');
    expect(data(send('GET', '/session', headers: $secondToken), 200)['accountId'])->toBe(uid(480));
    assertError(send('DELETE', '/session', headers: $secondToken + ['X-CSRF-Token' => $firstData['csrfToken']]), 403, 'CSRF');
    expect(data(send('DELETE', '/session', headers: $secondToken + ['X-CSRF-Token' => $secondData['csrfToken']]), 200))
        ->toBe(['signedOut' => true]);
    assertError(send('GET', '/session', headers: $secondToken), 401, 'UNAUTHENTICATED');

    for ($i = 0; $i < 10; $i++) {
        assertError(send('POST', '/session', ['login' => 'missing-'.$i, 'password' => $password], 180, $origin), 401, 'UNAUTHENTICATED');
    }
    $blocked = send('POST', '/session', $attempt, 180, $origin);
    assertError($blocked, 429, 'THROTTLED');
    expect(array_map('strtolower', $blocked[2]))->toContain('retry-after: 60');
    data(send('POST', '/session', $attempt, 180, $origin + ['X-P3A-Clock' => '2026-10-15T16:01:00.000000Z']), 200);
});

/** @param array<string, string> $env */
function workerOnce(string $id, array $env = []): string
{
    $process = proc_open(workerCommand($id), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
        env_vars: workerEnvironment($env));
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $output);

    return $output;
}

test('P3b current grant replacement preserves the session and controls draft visibility and posting', function (): void {
    $db = fixtureDb();
    $actor = 86;
    $place = uid(20);
    $grants = [
        ['name' => 'read', 'placeId' => $place, 'mode' => 'direct'],
        ['name' => 'receipt', 'placeId' => $place, 'mode' => 'direct'],
        ['name' => 'catalog_read', 'mode' => 'direct'],
    ];
    data(send('PUT', '/admin/grants', ['accountId' => uid($actor), 'grants' => $grants]), 200);
    expect((int) $db->query("SELECT auth_rev FROM kufang.account WHERE id = '".uid($actor)."'")->fetchColumn())->toBeGreaterThan(1);
    $draft = '/drafts/'.uid(481);
    $body = ['lines' => [line(['to' => $place])]];
    $new = data(send('POST', '/drafts', ['id' => uid(481), 'kind' => 'receipt', 'input' => $body], $actor));
    expect($new['status'])->toBe('draft')->and($new['version'])->toBe(1);
    assertError(send('GET', $draft), 404, 'NOT_FOUND');
    $changed = data(send('PUT', $draft, ['expectedVersion' => 1, 'input' => $body], $actor), 200);
    expect($changed['version'])->toBe(2);
    assertError(send('POST', $draft.'/confirm', ['expectedVersion' => 1], $actor), 409, 'STALE_VERSION');
    $queueKey = ['Idempotency-Key' => uid(486)];
    $queued = data(send('POST', $draft.'/queue', ['expectedVersion' => 2], $actor, $queueKey), 202);
    expect($queued['status'])->toBe('queued');
    workerOnce($queued['jobId']);
    $posted = data(send('GET', $draft, actor: $actor), 200);
    expect($posted['status'])->toBe('posted');
    $statement = $db->prepare("SELECT command, request_key FROM kufang.request_receipt WHERE actor_id = ? AND command IN ('POST /drafts/{id}/queue', 'draft_post')");
    $statement->execute([uid($actor)]);
    $keys = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
    expect($keys['POST /drafts/{id}/queue'])->toBe(uid(486))->and($keys['draft_post'])->not->toBe(uid(486));
    expect(data(send('GET', '/jobs/'.$queued['jobId'], actor: $actor), 200)['eventId'])->toBe($posted['eventId']);
    assertError(send('DELETE', $draft, ['expectedVersion' => 2], $actor), 409, 'STALE_VERSION');
    data(send('PUT', '/admin/grants', ['accountId' => uid($actor), 'grants' => []]), 200);
    expect(data(send('GET', '/session', actor: $actor), 200)['accountId'])->toBe(uid($actor));
    assertError(send('GET', $draft, actor: $actor), 404, 'NOT_FOUND');
});

test('P3b disposal binds the reviewed signed effect and the independent reviewer', function (): void {
    $db = fixtureDb();
    $place = uid(158);
    data(receive(158, '5'));
    $db->prepare("INSERT INTO kufang.capability VALUES (?,'dispose',?,'approval')")->execute([uid(80), $place]);
    foreach (['read', 'approve'] as $name) {
        $db->prepare("INSERT INTO kufang.capability VALUES (?,?,?,'direct')")->execute([uid(82), $name, $place]);
    }
    $body = ['purpose' => 'dispose', 'lines' => [line(['from' => $place, 'condition' => 'fit'], '2')]];
    assertError(send('POST', '/issues', $body), 409, 'APPROVAL_REQUIRED');
    $proposal = data(send('POST', '/approvals', ['id' => uid(482), 'command' => 'dispose', 'input' => $body]));
    $approve = '/approvals/'.uid(482).'/approve';
    $digest = ['basisDigest' => $proposal['basisDigest']];
    assertError(send('POST', $approve, $digest), 403, 'FORBIDDEN');
    assertError(send('POST', $approve, $digest, 86), 404, 'NOT_FOUND');
    assertError(send('POST', $approve, ['basisDigest' => str_repeat('0', 64)], 82), 409, 'REVIEW_REQUIRED', '/basisDigest');
    $posted = data(send('POST', $approve, $digest, 82));
    $event = $db->query('SELECT actor_id,approver_id FROM kufang.event WHERE id = '.(int) $posted['eventId'])->fetch(PDO::FETCH_ASSOC);
    expect($event)->toBe(['actor_id' => uid(80), 'approver_id' => uid(82)]);
    assertError(send('POST', $approve, $digest, 82), 409, 'STALE_VERSION');
});

test('P3b required evidence is durable, actor-bound and retried without duplicating the receipt', function (): void {
    $image = imagecreatetruecolor(320, 160);
    ob_start();
    imagepng($image);
    $bytes = ob_get_clean();
    $digest = hash('sha256', $bytes);
    $headers = ['Content-Type' => 'image/png', 'X-Content-Sha256' => $digest, 'Idempotency-Key' => uid(483)];
    $invalid = send('POST', '/uploads', 'invalid png', headers: $headers);
    assertError($invalid, 415, 'UNSUPPORTED_MEDIA');
    $upload = data(send('POST', '/uploads', $bytes, headers: $headers));
    expect(data(send('POST', '/uploads', $bytes, headers: $headers)))->toEqual($upload);
    expect(Media::read($digest))->toBe($bytes);
    $body = [
        'lines' => [line(['to' => uid(159)])],
        'evidence' => [['uploadId' => $upload['uploadId'], 'filename' => 'synthetic.png', 'required' => true]],
    ];
    $db = fixtureDb();
    $db->prepare("UPDATE kufang.staged_upload SET expires_at = '2026-10-15Z' WHERE id = ?")->execute([$upload['uploadId']]);
    $key = ['Idempotency-Key' => uid(484)];
    assertError(send('POST', '/receipts', $body, headers: $key), 409, 'FILE_REQUIRED', '/evidence/0/uploadId');
    $db->prepare("UPDATE kufang.staged_upload SET expires_at = '2026-10-16Z' WHERE id = ?")->execute([$upload['uploadId']]);
    $posted = data(send('POST', '/receipts', $body, headers: $key));
    $path = '/api/v1/attachments/'.$posted['attachmentIds'][0];
    expect(sendRaw('GET', $path.'/original')[1])->toBe($bytes);
    expect(sendRaw('GET', $path.'/original', actor: 82)[0])->toBe(404);
    expect(sendRaw('GET', $path.'/thumbnail')[0])->toBe(409);
    $lookup = $db->prepare("SELECT id FROM kufang.outbox WHERE topic = 'thumbnail' AND effect_key = ?");
    $lookup->execute([$digest.':'.Media::PROFILE]);
    $job = (string) $lookup->fetchColumn();
    workerOnce($job);
    [$status, $thumbnail] = sendRaw('GET', $path.'/thumbnail');
    $dimensions = getimagesizefromstring($thumbnail);
    expect($status)->toBe(200)->and($dimensions === false ? false : array_slice($dimensions, 0, 2))->toBe([256, 128]);
    $db->prepare("UPDATE kufang.staged_upload SET expires_at = '2026-10-15Z' WHERE id = ?")->execute([$upload['uploadId']]);
    expect(data(send('POST', '/receipts', $body, headers: $key)))->toEqual($posted);
});

test('P3b a permanently failed thumbnail retains only the authorized original', function (): void {
    $image = imagecreatetruecolor(12, 6);
    ob_start();
    imagepng($image);
    $bytes = ob_get_clean();
    $digest = hash('sha256', $bytes);
    $headers = ['Content-Type' => 'image/png', 'X-Content-Sha256' => $digest];
    $upload = data(send('POST', '/uploads', $bytes, headers: $headers));
    $posted = data(send('POST', '/receipts', [
        'lines' => [line(['to' => uid(161)])],
        'evidence' => [['uploadId' => $upload['uploadId'], 'filename' => 'synthetic.png', 'required' => true]],
    ]));
    $path = '/attachments/'.$posted['attachmentIds'][0];
    $db = fixtureDb();
    $statement = $db->prepare("SELECT id FROM kufang.outbox WHERE topic = 'thumbnail' AND effect_key = ?");
    $statement->execute([$digest.':'.Media::PROFILE]);
    $id = (string) $statement->fetchColumn();
    foreach (['00', '01', '03', '07', '15'] as $second) {
        workerOnce($id, [
            'P3B_WORKER_CLOCK' => '2026-10-15T16:00:'.$second.'.000000Z',
            'P3B_WORKER_FAULT' => 'transient-before-publish',
        ]);
    }
    expect(data(send('GET', '/jobs/'.$id), 200))->toBe(['id' => $id, 'status' => 'failed', 'eventId' => null, 'errorCode' => 'RETRYABLE']);
    assertError(send('GET', $path.'/thumbnail'), 404, 'NOT_FOUND');
    assertError(send('GET', $path.'/thumbnail', actor: 82), 404, 'NOT_FOUND');
    expect(sendRaw('GET', '/api/v1'.$path.'/original')[1])->toBe($bytes);
});

test('P3b report worker makes a frozen manifest, repairs a transient attempt and restricts delivery', function (): void {
    $place = uid(160);
    data(receive(160, item: 8));
    $db = fixtureDb();
    $db->prepare("UPDATE kufang.item SET name = ' =synthetic' WHERE id = ?")->execute([uid(8)]);
    $report = data(send('POST', '/reports', ['filters' => ['placeId' => $place, 'itemId' => uid(8)]]), 202);
    $path = '/reports/'.$report['id'];
    assertError(send('GET', $path, actor: 82), 404, 'NOT_FOUND');
    $lookup = $db->prepare('SELECT id FROM kufang.outbox WHERE report_id = ?');
    $lookup->execute([$report['id']]);
    $job = (string) $lookup->fetchColumn();
    workerOnce($job, ['P3B_WORKER_FAULT' => 'transient-before-publish']);
    expect(data(send('GET', '/jobs/'.$job), 200)['status'])->toBe('ready');
    workerOnce($job, ['P3B_WORKER_CLOCK' => '2026-10-15T16:00:01.000000Z']);
    $ready = data(send('GET', $path), 200);
    expect($ready['status'])->toBe('ready')->and($ready['manifest']['rowCount'])->toBe('1');
    [$status, $csv] = sendRaw('GET', '/api/v1/attachments/'.$ready['attachmentId'].'/original');
    expect($status)->toBe(200)->and(hash('sha256', $csv))->toBe($ready['manifest']['digest'])
        ->and($csv)->toContain('"\' =synthetic"');
    expect(sendRaw('GET', '/api/v1/attachments/'.$ready['attachmentId'].'/thumbnail')[0])->toBe(404);
    $db->prepare("INSERT INTO kufang.capability VALUES (?,'report',?,'deny')")->execute([uid(80), $place]);
    assertError(send('GET', $path), 404, 'NOT_FOUND');
    expect(sendRaw('GET', '/api/v1/attachments/'.$ready['attachmentId'].'/original')[0])->toBe(404);
});

test('P3b Inertia authorizes the underlying read before version or partial handling', function (): void {
    $lens = '/browse/stock?profile=operator';
    [$status, $guest, $guestHeaders] = sendRaw('GET', $lens, headers: ['Cookie' => '']);
    expect($status)->toBe(302)->and($guestHeaders)->toContain('Location: /login');
    expect($guest)->not->toContain('data-page=');
    [$status, $guest, $guestHeaders] = sendRaw('GET', $lens, headers: ['Cookie' => '', 'X-Inertia' => 'true']);
    expect($status)->toBe(409)->and($guestHeaders)->toContain('X-Inertia-Location: /login');
    expect($guest)->not->toContain('"props"');
    assertError(send('GET', $lens, headers: ['Cookie' => '']), 401, 'UNAUTHENTICATED');
    [$status, $html, $headers] = sendRaw('GET', $lens);
    expect($status)->toBe(200)->and($html)->toContain('data-page=')->toContain('/build/assets/')
        ->and(array_map('strtolower', $headers))->toContain('cache-control: no-store, private');
    $headers = ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'OperatorBrowse', 'X-Inertia-Partial-Data' => 'session'];
    [$status, $partial] = sendRaw('GET', $lens, headers: $headers);
    expect($status)->toBe(200)->and(array_keys(json_decode($partial, true)['props']))->toBe(['session']);
    expect(sendRaw('GET', $lens, headers: $headers + ['X-Inertia-Version' => 'stale'])[0])->toBe(409);
    expect(sendRaw('GET', $lens.'&placeId='.uid(160), actor: 82, headers: $headers + ['X-Inertia-Version' => 'stale'])[0])->toBe(404);
});

function fixturePng(int $width, int $height): string
{
    ob_start();
    imagepng(imagecreatetruecolor($width, $height));

    return (string) ob_get_clean();
}

/** @return array{int, array<string, mixed>, list<string>} */
function sendUpload(string $bytes, int $actor = 80): array
{
    return send('POST', '/uploads', $bytes, $actor, [
        'Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $bytes),
    ]);
}

/** @return array{uploadId: string, filename: string, required: bool} */
function evidence(string $upload, bool $required = true): array
{
    return ['uploadId' => $upload, 'filename' => 'fixture.png', 'required' => $required];
}

function grantFixture(int $actor, string $name, ?string $place = null, string $mode = 'direct'): void
{
    fixtureDb()->prepare('INSERT INTO kufang.capability VALUES (?, ?, ?, ?)')->execute([uid($actor), $name, $place, $mode]);
}

/** @return array{int, string} */
function operatorCommand(string $command, int $actor, string $reason = 'Synthetic operator request'): array
{
    $password = (string) getenv('KUFANG_TEST_OPERATOR_DB_PASSWORD');
    $launcher = getenv('KUFANG_TEST_ENGINE_RUN');
    $argv = $launcher ? [$launcher, $command] : [PHP_BINARY, 'artisan', 'kufang:'.$command];
    $env = $launcher ? getenv() : ['DB_USERNAME' => 'kufang_operator', 'DB_PASSWORD' => $password] + getenv();
    $process = proc_open([...$argv, '--account', uid($actor), '--reason', $reason],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: $env);
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    return [proc_close($process), trim($error)];
}

test('R1-01 gates the test clock, fault and login source headers', function (): void {
    $future = '2026-10-15T16:03:04.000000Z';
    $headers = ['X-P3A-Clock' => $future, 'X-P3A-Fault' => 'rollback-before-commit'];
    assertError(receive(156, headers: $headers), 503, 'RETRYABLE');
    expect(data(receive(156, headers: ['X-P3A-Clock' => $future]))['effectiveAt'])->toBe($future);

    $db = fixtureDb();
    $db->exec('TRUNCATE kufang.auth_limit');
    $origin = ['Origin' => testOrigin()];
    $request = ['login' => 'source-fixture', 'password' => 'synthetic fixture passphrase'];
    foreach (['198.51.100.79', '2001:db8:1234:5678::9', '2001:db8::/64'] as $source) {
        assertError(send('POST', '/session', $request, headers: $origin + ['X-P3A-Source-IP' => $source]), 401, 'UNAUTHENTICATED');
    }
    expect($db->query("SELECT bucket,attempts FROM kufang.auth_limit WHERE bucket LIKE 'network:%' ORDER BY bucket")->fetchAll(PDO::FETCH_KEY_PAIR))
        ->toBe(['network:20010db812345678' => 1, 'network:7f0000' => 1, 'network:c63364' => 1]);
});

function seedSessionActor(int $actor): void
{
    $db = fixtureDb();
    $db->prepare("INSERT INTO kufang.account (id, login, password_hash) VALUES (?, ?, 'unused fixture')")->execute([uid($actor), 'fixture-'.$actor]);
    [$token, $csrf] = tokens($actor);
    $db->prepare("INSERT INTO kufang.auth_session VALUES (?, ?, 1, ?, '2027-01-01Z')")
        ->execute([hash('sha256', $token), uid($actor), hash('sha256', $csrf)]);
}

test('R1-02 requires direct attach at every receipt destination in HTTP and queued posting', function (): void {
    $actor = 87;
    seedSessionActor($actor);
    foreach (['catalog_read', 'read', 'receipt'] as $grant) {
        grantFixture($actor, $grant);
    }
    grantFixture($actor, 'attach', uid(40));
    $upload = data(sendUpload(fixturePng(11, 8), $actor));
    $body = [
        'lines' => [line(['to' => uid(40)]), line(['to' => uid(41)])],
        'evidence' => [evidence($upload['uploadId'])],
    ];
    grantFixture($actor, 'attach', uid(41), 'approval');
    $draft = '/drafts/'.uid(540);
    data(send('POST', '/drafts', ['id' => uid(540), 'kind' => 'receipt', 'input' => $body], $actor));
    $before = counts();
    assertError(send('POST', '/receipts', $body, $actor), 403, 'FORBIDDEN');
    assertError(send('POST', $draft.'/confirm', ['expectedVersion' => 1], $actor), 403, 'FORBIDDEN');
    assertError(send('POST', $draft.'/queue', ['expectedVersion' => 1], $actor), 403, 'FORBIDDEN');
    expect(counts())->toBe($before);
    $db = fixtureDb();
    $change = $db->prepare("UPDATE kufang.capability SET mode = ? WHERE account_id = ? AND name = 'attach' AND place_id = ?");
    $change->execute(['direct', uid($actor), uid(41)]);
    expect(data(send('POST', '/receipts', $body, $actor))['attachmentIds'])->toHaveCount(1);
    $job = data(send('POST', $draft.'/queue', ['expectedVersion' => 1], $actor), 202)['jobId'];
    $change->execute(['deny', uid($actor), uid(41)]);
    workerOnce($job);
    expect(data(send('GET', '/jobs/'.$job, actor: $actor), 200))
        ->toMatchArray(['status' => 'failed', 'errorCode' => 'FORBIDDEN', 'eventId' => null]);
    $change->execute(['direct', uid($actor), uid(41)]);
    expect(data(send('POST', $draft.'/confirm', ['expectedVersion' => 1], $actor))['attachmentIds'])->toHaveCount(1);
    $ready = '/drafts/'.uid(541);
    data(send('POST', '/drafts', ['id' => uid(541), 'kind' => 'receipt', 'input' => $body], $actor));
    $allowed = data(send('POST', $ready.'/queue', ['expectedVersion' => 1], $actor), 202)['jobId'];
    workerOnce($allowed);
    expect(data(send('GET', '/jobs/'.$allowed, actor: $actor), 200)['status'])->toBe('done');
});

test('R2-02 checks draft headers and visibility and replays against the original scope after deletion', function (): void {
    $actor = 89;
    seedSessionActor($actor);
    foreach (['catalog_read', 'read', 'receipt'] as $grant) {
        grantFixture($actor, $grant);
    }
    $id = uid(542);
    $path = '/drafts/'.$id;
    $valid = ['lines' => [line(['to' => uid(41)])]];
    $bad = ['expectedVersion' => 1, 'input' => (object) ['wrong' => true]];
    data(send('POST', '/drafts', ['id' => $id, 'kind' => 'receipt', 'input' => $valid], $actor));
    assertError(send('PUT', $path, ['expectedVersion' => 1, 'input' => []]), 422, 'INVALID_FIELD', '/input');
    assertError(send('PUT', $path, $bad, headers: ['Idempotency-Key' => 'invalid']), 422, 'INVALID_FIELD');
    $opaque = send('PUT', '/drafts/'.uid(549), $bad);
    assertError($opaque, 404, 'NOT_FOUND');
    expect(array_slice(send('PUT', $path, $bad), 0, 2))->toBe(array_slice($opaque, 0, 2));
    assertError(send('PUT', $path, $bad, $actor), 422, 'INVALID_FIELD', '/input/lines');
    $key = ['Idempotency-Key' => uid(546)];
    $update = ['expectedVersion' => 1, 'input' => $valid];
    $updated = data(send('PUT', $path, $update, $actor, $key), 200);
    expect($updated['version'])->toBe(2);
    expect(data(send('PUT', $path, $update, $actor, $key), 200))->toEqual($updated);
    grantFixture($actor, 'read', uid(41), 'deny');
    expect(array_slice(send('PUT', $path, $bad, $actor), 0, 2))->toBe(array_slice($opaque, 0, 2));
    assertError(send('PUT', $path, $update, $actor, $key), 404, 'NOT_FOUND');
    fixtureDb()->prepare("DELETE FROM kufang.capability WHERE account_id=? AND name='read' AND place_id=?")->execute([uid($actor), uid(41)]);
    assertError(send('PUT', $path, ['expectedVersion' => 1, 'input' => ['lines' => [line(['to' => uid(549)])]]], $actor), 404, 'NOT_FOUND');
    data(send('PUT', $path, ['expectedVersion' => 2, 'input' => ['lines' => [line(['to' => uid(40)])]]], $actor), 200);
    data(send('DELETE', $path, ['expectedVersion' => 3], $actor), 200);
    grantFixture($actor, 'read', uid(40), 'deny');
    expect(array_slice(send('PUT', $path, $bad, $actor), 0, 2))->toBe(array_slice($opaque, 0, 2));
    $replay = send('PUT', $path, $update, $actor, $key);
    expect(data($replay, 200))->toEqual($updated);
    expect(array_map('strtolower', $replay[2]))->toContain('idempotency-replayed: true');
    assertError(send('PUT', $path, $update, 80, $key), 404, 'NOT_FOUND');
    grantFixture($actor, 'read', uid(41), 'deny');
    assertError(send('PUT', $path, $update, $actor, $key), 404, 'NOT_FOUND');
});

test('R1-04 checks image headers before decoding and admits one decoder across requests', function (): void {
    $png = fixturePng(8, 3);
    $tooManyPixels = substr_replace($png, pack('NN', 10_000, 5_001), 16, 8);
    $permit = fopen(Media::ROOT.'/.decode-lock', 'c');
    expect(flock($permit, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        assertError(sendUpload($tooManyPixels), 413, 'LIMIT');
        assertError(sendUpload($png), 503, 'RETRYABLE');
    } finally {
        fclose($permit);
    }
    assertError(sendUpload(substr($png, 0, -1)), 415, 'UNSUPPORTED_MEDIA');
    expect(data(sendUpload($png))['bytes'])->toBe(strlen($png));
});

/** @return resource */
function uploadSocket(int $length, string $type = 'image/png', bool $chunked = false)
{
    $socket = stream_socket_client(testSocket(), timeout: 3);
    stream_set_timeout($socket, 18);
    $framing = $chunked ? 'Transfer-Encoding: chunked' : "Content-Length: $length";
    fwrite($socket, "POST /api/v1/uploads HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\nContent-Type: $type\r\n$framing\r\n\r\n");

    return $socket;
}

test('CI-B checks case-insensitive bare media type before size, image headers and decoding', function (): void {
    foreach (['image/png; charset=utf-8' => 415, 'image/jpeg; profile=fixture' => 415, 'Image/PNG' => 413] as $type => $status) {
        $oversized = uploadSocket(16 * 1024 * 1024 + 1, $type);
        try {
            expect(fgets($oversized))->toContain(" $status ");
        } finally {
            fclose($oversized);
        }
    }
    $png = fixturePng(9, 3);
    $headers = ['Content-Type' => 'ImAgE/PnG', 'X-Content-Sha256' => hash('sha256', $png)];
    expect(data(send('POST', '/uploads', $png, headers: $headers))['bytes'])->toBe(strlen($png));
    assertError(send('POST', '/uploads', $png, headers: ['Content-Type' => 'image/png; x=1']), 415, 'UNSUPPORTED_MEDIA');
    assertError(sendUpload(str_repeat('SYNTHETIC', 8)), 415, 'UNSUPPORTED_MEDIA');
});

test('R2-01 slow fixed and chunked bodies time out while another address can upload', function (): void {
    $slow = uploadSocket(1024);
    // These 127/8 addresses stand in for different observed clients in the
    // same isolated network namespace. nginx does not trust a request header.
    $alternate = stream_context_create(['socket' => ['bindto' => '127.0.0.2:0']]);
    $chunked = stream_socket_client(testSocket(), timeout: 3, context: $alternate);
    fwrite($chunked, "POST /api/v1/uploads HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\nContent-Type: image/png\r\nTransfer-Encoding: chunked\r\n\r\n");
    $started = hrtime(true);
    try {
        fwrite($slow, 'a');
        fwrite($chunked, "1\r\na\r\n");
        usleep(100_000);
        assertError(sendUpload(fixturePng(9, 3), 180), 503, 'RETRYABLE');
        $png = fixturePng(9, 3);
        [$status] = sendRaw('POST', '/api/v1/uploads', $png, headers: [
            'Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $png),
        ], source: '127.0.0.3');
        expect($status)->toBe(201);

        stream_set_blocking($slow, false);
        stream_set_blocking($chunked, false);
        do {
            $read = [];
            foreach ([$slow, $chunked] as $socket) {
                if (! feof($socket)) {
                    $read[] = $socket;
                }
            }
            if ($read === []) {
                break;
            }
            $write = $except = null;
            stream_select($read, $write, $except, 1);
            foreach ($read as $socket) {
                fread($socket, 1024);
            }
            if (! feof($slow)) {
                fwrite($slow, 'b');
            }
            if (! feof($chunked)) {
                fwrite($chunked, "1\r\nb\r\n");
            }
        } while ((hrtime(true) - $started) < 16_000_000_000);
        expect(feof($slow))->toBeTrue()->and(feof($chunked))->toBeTrue();
        expect((hrtime(true) - $started) / 1_000_000_000)->toBeGreaterThan(10)->toBeLessThan(16);
    } finally {
        fclose($slow);
        fclose($chunked);
    }
    data(sendUpload(fixturePng(9, 3)));
});

test('R1-05 account commands revoke sessions, stale jobs fail, and only a new login works', function (): void {
    $db = fixtureDb();
    $actor = 88;
    $account = uid($actor);
    $password = bin2hex(random_bytes(16));
    $db->exec('TRUNCATE kufang.auth_limit');
    $db->prepare('INSERT INTO kufang.account (id,login,password_hash) VALUES (?,?,?)')->execute([$account, 'operator-control', Session::hash($password)]);
    foreach (['read', 'receipt', 'catalog_read'] as $grant) {
        grantFixture($actor, $grant);
    }
    [$session, $csrf] = tokens($actor);
    $insert = $db->prepare("INSERT INTO kufang.auth_session VALUES (?,?,1,?,'2027-01-01Z')");
    $insert->execute([hash('sha256', $session), $account, hash('sha256', $csrf)]);
    $insert->execute([hash('sha256', 'other old session'), $account, hash('sha256', 'other csrf')]);
    $id = uid(543);
    data(send('POST', '/drafts', ['id' => $id, 'kind' => 'receipt', 'input' => ['lines' => [line(['to' => uid(40)])]]], $actor));
    $job = data(send('POST', '/drafts/'.$id.'/queue', ['expectedVersion' => 1], $actor), 202)['jobId'];
    $login = ['login' => 'operator-control', 'password' => $password];
    $origin = ['Origin' => testOrigin(), 'Cookie' => ''];
    expect(operatorCommand('account-disable', 93))->toBe([1, 'NOT_FOUND']);
    expect(operatorCommand('account-disable', $actor, ' '))->toBe([1, 'INVALID_FIELD']);
    expect(operatorCommand('account-disable', $actor))->toBe([0, '']);
    assertError(send('GET', '/session', actor: $actor), 401, 'UNAUTHENTICATED');
    assertError(send('POST', '/session', $login, headers: $origin), 401, 'UNAUTHENTICATED');
    expect(operatorCommand('account-enable', $actor))->toBe([0, '']);
    assertError(send('GET', '/session', actor: $actor), 401, 'UNAUTHENTICATED');
    $lookup = $db->prepare('SELECT enabled, auth_rev, (SELECT count(*) FROM kufang.auth_session WHERE account_id=account.id) AS sessions FROM kufang.account WHERE id=?');
    $lookup->execute([$account]);
    expect($lookup->fetch(PDO::FETCH_ASSOC))->toBe(['enabled' => true, 'auth_rev' => 3, 'sessions' => 0]);
    workerOnce($job);
    $state = $db->query('SELECT state, error_code FROM kufang.outbox WHERE id='.(int) $job)->fetch(PDO::FETCH_ASSOC);
    expect($state)->toBe(['state' => 'failed', 'error_code' => 'UNAUTHENTICATED']);
    expect($db->query('SELECT count(*) FROM kufang.outbox_effect WHERE outbox_id='.(int) $job)->fetchColumn())->toBe(0);
    $audit = $db->prepare("SELECT action, evidence->>'reason' AS reason, evidence->>'operator' AS operator FROM kufang.audit WHERE object_type='account' AND object_key=? AND actor_id IS NULL ORDER BY id");
    $audit->execute([$account]);
    expect($audit->fetchAll(PDO::FETCH_ASSOC))->toBe([
        ['action' => 'account_disable', 'reason' => 'Synthetic operator request', 'operator' => 'kufang_operator'],
        ['action' => 'account_enable', 'reason' => 'Synthetic operator request', 'operator' => 'kufang_operator'],
    ]);
    expect(data(send('POST', '/session', $login, headers: $origin), 200)['accountId'])->toBe($account);
});

test('R1-07 detects the earliest repeated digest before expired bytes and commits distinct evidence', function (): void {
    $imageA = fixturePng(13, 4);
    $imageB = fixturePng(14, 4);
    $uploads = [];
    foreach ([$imageA, $imageB, $imageA, $imageB] as $bytes) {
        $uploads[] = data(sendUpload($bytes))['uploadId'];
    }
    $body = [
        'lines' => [line(['to' => uid(40)])],
        'evidence' => [evidence($uploads[0], false), evidence($uploads[1]), evidence($uploads[2]), evidence($uploads[3])],
    ];
    $db = fixtureDb();
    $expiry = $db->prepare('UPDATE kufang.staged_upload SET expires_at=? WHERE id=?');
    $expiry->execute(['2026-10-15Z', $uploads[0]]);
    $before = counts();
    assertError(send('POST', '/receipts', $body), 409, 'IDENTITY_CONFLICT', '/evidence/2/uploadId');
    expect(counts())->toBe($before);
    $draft = uid(544);
    data(send('POST', '/drafts', ['id' => $draft, 'kind' => 'receipt', 'input' => $body]));
    assertError(send('POST', '/drafts/'.$draft.'/confirm', ['expectedVersion' => 1]), 409, 'IDENTITY_CONFLICT', '/evidence/2/uploadId');
    $body['evidence'] = array_slice($body['evidence'], 0, 2);
    assertError(send('POST', '/receipts', $body), 409, 'FILE_REQUIRED', '/evidence/0/uploadId');
    $expiry->execute(['2026-10-16Z', $uploads[0]]);
    expect(data(send('POST', '/receipts', $body))['attachmentIds'])->toHaveCount(2);
});

test('R1-08 validates nested proposal input before visibility and room phase before time', function (): void {
    $id = uid(545);
    $provenance = ['id' => $id, 'command' => 'correction', 'input' => [
        'originalId' => '999999', 'correction' => ['mode' => 'provenance', 'reason' => 'Synthetic note'],
    ]];
    assertError(send('POST', '/approvals', $provenance), 422, 'INVALID_FIELD', '/input/correction/mode');
    $body = ['id' => $id, 'command' => 'dispose', 'input' => [
        'purpose' => 'dispose', 'effectiveAt' => '2026-10-15T17:00:00Z',
        'lines' => [line(['from' => uid(162), 'condition' => 'fit'])],
    ]];
    assertError(send('POST', '/approvals', $body), 409, 'ROOM_PHASE');
    $body['input']['lines'][0]['from'] = uid(40);
    assertError(send('POST', '/approvals', $body), 422, 'INVALID_TIME');
    $body['input']['effectiveAt'] = '2026-10-15T16:04:00Z';
    expect(data(send('POST', '/approvals', $body))['status'])->toBe('pending');
});

test('CI-2 stale conversion takes precedence over lost proposer authority and rebuilds after restoration', function (): void {
    $actor = 91;
    seedSessionActor($actor);
    foreach (['read', 'approve', 'catalog_read'] as $grant) {
        grantFixture($actor, $grant);
    }
    data(receive(41, '5'));
    $id = uid(547);
    $body = ['id' => $id, 'command' => 'dispose', 'input' => [
        'purpose' => 'dispose',
        'lines' => [line(['from' => uid(41), 'condition' => 'fit'], '1', entry: 'pack', base: '2')],
    ]];
    $digest = data(send('POST', '/approvals', $body))['basisDigest'];
    $path = '/approvals/'.$id.'/approve';
    $db = fixtureDb();
    $conversion = $db->prepare("UPDATE kufang.conversion SET factor=? WHERE item_id=? AND entry_unit='pack'");
    grantFixture(80, 'dispose', uid(41), 'deny');
    $conversion->execute(['3', uid(3)]);
    $before = counts();
    try {
        assertError(send('POST', $path, ['basisDigest' => $digest], $actor), 409, 'REVIEW_REQUIRED');
        expect(counts())->toBe($before);
        $conversion->execute(['2', uid(3)]);
        assertError(send('POST', $path, ['basisDigest' => $digest], $actor), 403, 'FORBIDDEN');
    } finally {
        $conversion->execute(['2', uid(3)]);
        $db->prepare("DELETE FROM kufang.capability WHERE account_id=? AND name='dispose' AND place_id=?")->execute([uid(80), uid(41)]);
    }
    data(send('POST', $path, ['basisDigest' => $digest], $actor));
});

test('CI-2 approves a pending count and returns stale version on confirmed and superseded counts', function (): void {
    $reviewer = 92;
    seedSessionActor($reviewer);
    foreach (['read', 'approve', 'catalog_read'] as $grant) {
        grantFixture($reviewer, $grant);
    }
    $preview = static function (int $id, int $place): array {
        return data(send('POST', '/counts', [
            'id' => uid($id), 'placeIds' => [uid($place)],
            'observations' => [['key' => holdingKey($place, 8), 'qty' => '0']],
        ]));
    };
    $proposal = static function (int $id, array $count): array {
        $value = data(send('POST', '/approvals', ['id' => uid($id), 'command' => 'count_confirm', 'input' => [
            'countId' => $count['id'], 'reviewDigest' => $count['reviewDigest'],
        ]]));

        return ['/approvals/'.uid($id).'/approve', ['basisDigest' => $value['basisDigest']]];
    };
    $confirm = static fn (array $count) => data(send('POST', '/counts/'.$count['id'].'/confirm', ['reviewDigest' => $count['reviewDigest']]));

    [$approve, $digest] = $proposal(550, $preview(551, 40));
    data(send('POST', $approve, $digest, $reviewer));

    $count = $preview(552, 41);
    [$approve, $digest] = $proposal(553, $count);
    $confirm($count);
    assertError(send('POST', $approve, $digest, $reviewer), 409, 'STALE_VERSION');

    [$approve, $digest] = $proposal(554, $preview(555, 41));
    $confirm($preview(556, 41));
    assertError(send('POST', $approve, $digest, $reviewer), 409, 'STALE_VERSION');
});

test('R1-10 renews during preparation and never renews or publishes under a replaced token', function (string $topic, bool $replace): void {
    $db = fixtureDb();
    if ($topic === 'holdings_csv') {
        $report = data(send('POST', '/reports', ['filters' => ['placeId' => uid(41)]]), 202);
        $lookup = $db->prepare('SELECT id FROM kufang.outbox WHERE report_id = ?');
        $lookup->execute([$report['id']]);
    } else {
        $upload = data(sendUpload(fixturePng(37, 12)));
        data(send('POST', '/receipts', ['lines' => [line(['to' => uid(41)])], 'evidence' => [evidence($upload['uploadId'])]]));
        $lookup = $db->prepare("SELECT id FROM kufang.outbox WHERE topic = 'thumbnail' AND effect_key = ?");
        $lookup->execute([$upload['digest'].':'.Media::PROFILE]);
    }
    $job = (string) $lookup->fetchColumn();
    $gate = $replace ? 92141 : ($topic === 'holdings_csv' ? 92142 : 92143);
    $db->exec("SELECT pg_advisory_lock(1345536257, $gate)");
    $process = proc_open(workerCommand($job), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: workerEnvironment([
        'P3B_WORKER_CLOCK' => 'real',
        'P3B_WORKER_LEASE_SECONDS' => $replace ? '3' : '9',
        'P3B_WORKER_GATE_DURING_PREPARE' => (string) $gate,
    ]));
    $sql = 'SELECT state, tries, lease_token, lease_until FROM kufang.outbox WHERE id='.(int) $job;
    try {
        gatePid($db, $gate);
        $initial = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
        expect($initial['state'])->toBe('leased');
        if ($replace) {
            $token = uid(557);
            $statement = $db->prepare("UPDATE kufang.outbox SET lease_token=?, lease_until=clock_timestamp()+'60 seconds'::interval WHERE id=?");
            $statement->execute([$token, $job]);
            $lease = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
            $db->query('SELECT pg_sleep(1.5)');
            expect($db->query($sql)->fetch(PDO::FETCH_ASSOC))->toBe($lease);
        } else {
            $wait = $db->prepare('SELECT pg_sleep_until(?::timestamptz)');
            $wait->execute([$initial['lease_until']]);
            $renewed = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
            expect($renewed['lease_until'])->toBeGreaterThan($initial['lease_until'])
                ->and($renewed['lease_token'])->toBe($initial['lease_token']);
            workerOnce($job, ['P3B_WORKER_CLOCK' => 'real']);
            expect($db->query($sql)->fetch(PDO::FETCH_ASSOC)['tries'])->toBe(1);
        }
    } finally {
        $db->exec("SELECT pg_advisory_unlock(1345536257, $gate)");
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error);
    }
    $final = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    expect($final['state'])->toBe($replace ? 'leased' : 'done')->and($final['tries'])->toBe(1);
    expect($db->query('SELECT count(*) FROM kufang.outbox_effect WHERE outbox_id='.(int) $job)->fetchColumn())->toBe($replace ? 0 : 1);
})->with([
    'report' => ['holdings_csv', false],
    'thumbnail' => ['thumbnail', false],
    'replaced token' => ['holdings_csv', true],
]);

test('D-041 count review, confirmation and replay belong to the creating account', function (): void {
    $owner = 94;
    $place = uid(41);
    seedSessionActor($owner);
    grantFixture($owner, 'read', $place);
    grantFixture($owner, 'count', $place);
    grantFixture($owner, 'catalog_read');
    $id = uid(570);
    $path = '/counts/'.$id;
    $preview = ['id' => $id, 'placeIds' => [$place], 'observations' => [['key' => holdingKey(41, 8), 'qty' => '0']]];
    $previewKey = ['Idempotency-Key' => uid(571)];
    $confirmKey = ['Idempotency-Key' => uid(572)];
    $count = data(send('POST', '/counts', $preview, $owner, $previewKey));
    expect(data(send('GET', $path, actor: $owner), 200))->toEqual($count);
    assertError(send('GET', $path), 404, 'NOT_FOUND');
    $body = ['reviewDigest' => $count['reviewDigest']];
    assertError(send('POST', $path.'/confirm', $body, headers: $confirmKey), 404, 'NOT_FOUND');
    $posted = data(send('POST', $path.'/confirm', $body, $owner, $confirmKey));
    expect(data(send('POST', $path.'/confirm', $body, $owner, $confirmKey)))->toEqual($posted);
    assertError(send('POST', $path.'/confirm', $body, headers: $confirmKey), 404, 'NOT_FOUND');
    $db = fixtureDb();
    $receipt = $db->prepare("SELECT targets->'resources' FROM kufang.request_receipt WHERE actor_id=? AND request_key IN (?, ?) ORDER BY command");
    $receipt->execute([uid($owner), uid(571), uid(572)]);
    $resource = [['type' => 'count', 'id' => $id, 'ownerId' => uid($owner)]];
    expect(array_map(static fn ($row) => json_decode($row, true), $receipt->fetchAll(PDO::FETCH_COLUMN)))->toEqual([$resource, $resource]);
    $db->prepare("DELETE FROM kufang.capability WHERE account_id=? AND name='read' AND place_id=?")->execute([uid($owner), $place]);
    assertError(send('GET', $path, actor: $owner), 404, 'NOT_FOUND');
    assertError(send('POST', $path.'/confirm', $body, $owner, $confirmKey), 404, 'NOT_FOUND');
    assertError(send('POST', '/counts', $preview, $owner, $previewKey), 404, 'NOT_FOUND');
});

test('R2-02 the receipt guard precedes the draft guard during an update', function (): void {
    $id = uid(580);
    $draft = ['lines' => [line(['to' => uid(41)])]];
    data(send('POST', '/drafts', ['id' => $id, 'kind' => 'receipt', 'input' => $draft]));
    $gate = 92220;
    $db = fixtureDb();
    $db->exec("SELECT pg_advisory_lock(1345536257, $gate)");
    $stream = sendPending('/drafts/'.$id, ['expectedVersion' => 1, 'input' => $draft],
        ['X-P3A-Gate-After-Claim' => (string) $gate], method: 'PUT');
    try {
        gatePid($db, $gate);
        $db->beginTransaction();
        $query = $db->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))');
        $query->execute(['draft:'.$id]);
        expect($query->fetchColumn())->toBeTrue();
        $db->rollBack();
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $db->exec("SELECT pg_advisory_unlock(1345536257, $gate)");
    }
    expect(data(pendingResponse($stream), 200)['version'])->toBe(2);
});

test('R2-03 the web role cannot alter enablement or password material or become an operator', function (): void {
    $actor = 95;
    seedSessionActor($actor);
    $dsn = testDsn();
    $web = new PDO($dsn, 'kufang_runtime', (string) getenv('DB_PASSWORD'));
    $web->exec('SET ROLE kufang_app');
    $id = uid($actor);
    foreach ([
        "UPDATE kufang.account SET enabled=false WHERE id='$id'",
        "UPDATE kufang.account SET enabled=true WHERE id='$id'",
        "UPDATE kufang.account SET password_hash='synthetic hash' WHERE id='$id'",
        'SET ROLE kufang_operator',
        'SET ROLE fixture_owner',
    ] as $sql) {
        try {
            $web->exec($sql);
            Assert::fail('The web role performed an operator operation');
        } catch (PDOException $error) {
            expect($error->getCode())->toBe('42501');
        }
    }
    foreach (['fixture_owner', 'kufang_operator'] as $role) {
        expect(fn () => new PDO($dsn, $role, ''))->toThrow(PDOException::class, 'no password supplied');
    }
    foreach (['account-disable', 'account-enable', 'password-reset'] as $command) {
        $process = proc_open([PHP_BINARY, 'artisan',
            'kufang:'.$command, '--account', $id, '--reason', 'Synthetic operator check'], [2 => ['pipe', 'w']], $pipes);
        expect(trim(stream_get_contents($pipes[2])))->toBe('FORBIDDEN');
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(1);
    }

    expect(operatorCommand('account-disable', $actor))->toBe([0, '']);
    assertError(send('GET', '/session', actor: $actor), 401, 'UNAUTHENTICATED');
    expect(operatorCommand('account-enable', $actor))->toBe([0, '']);
    $password = (string) getenv('KUFANG_TEST_OPERATOR_DB_PASSWORD');
    $operator = new PDO($dsn, 'kufang_operator', $password);
    expect($operator->prepare("UPDATE kufang.account SET password_hash='synthetic hash' WHERE id=?")->execute([$id]))->toBeTrue();
    expect(fn () => $operator->query('SELECT * FROM kufang.event'))->toThrow(PDOException::class, 'permission denied');
});

test('R2-04 report replay checks the saved serial independently from the frozen leaf and new filter', function (): void {
    $actor = 96;
    seedSessionActor($actor);
    grantFixture($actor, 'catalog_read');
    grantFixture($actor, 'read', uid(40));
    grantFixture($actor, 'read', uid(41));
    grantFixture($actor, 'report', uid(40));
    $db = fixtureDb();
    $unit = $db->prepare('INSERT INTO kufang.tracked_unit (id,item_id,asset_tag) VALUES (?,?,?)');
    $unit->execute([uid(581), uid(5), 'R2-FIXTURE-SERIAL']);
    $unit->execute([uid(589), uid(5), 'R2-FIXTURE-VISIBLE-SERIAL']);
    data(receive(41, item: 5, unit: 581));
    data(receive(40, item: 5, unit: 589));
    $key = ['Idempotency-Key' => uid(582)];
    $changed = ['filters' => ['placeId' => uid(40), 'itemId' => uid(5)]];
    $original = ['filters' => $changed['filters'] + ['unitId' => uid(581)]];
    $report = data(send('POST', '/reports', $original, $actor, $key), 202);
    assertError(send('POST', '/reports', $changed, $actor, $key), 409, 'KEY_CONFLICT');
    $db->prepare("DELETE FROM kufang.capability WHERE account_id=? AND name='read' AND place_id=?")->execute([uid($actor), uid(41)]);
    data(send('GET', '/reports/'.$report['id'], actor: $actor), 200);
    data(send('GET', '/items/'.uid(5), actor: $actor), 200);
    data(send('POST', '/reports', $changed, $actor), 202);
    assertError(send('POST', '/reports', $changed, $actor, $key), 404, 'NOT_FOUND');
    assertError(send('POST', '/reports', $original, $actor, $key), 404, 'NOT_FOUND');
    grantFixture($actor, 'read', uid(41));
    expect(data(send('POST', '/reports', $original, $actor, $key), 202))->toEqual($report);
});

test('CI-C distinguishes wrong digests, changed scope and completed or superseded counts', function (): void {
    $preview = static fn (int $id): array => data(send('POST', '/counts', [
        'id' => uid($id), 'placeIds' => [uid(40)], 'observations' => [['key' => holdingKey(40, 8), 'qty' => '0']],
    ]));
    $confirm = static fn (array $count, array $headers = []): array => send('POST', '/counts/'.$count['id'].'/confirm',
        ['reviewDigest' => $count['reviewDigest']], headers: $headers);
    $pending = $preview(583);
    $key = ['Idempotency-Key' => uid(587)];
    assertError($confirm(array_replace($pending, ['reviewDigest' => str_repeat('0', 64)]), $key),
        409, 'REVIEW_REQUIRED', '/reviewDigest');
    $stale = $preview(584);
    data(receive(40));
    assertError($confirm($stale), 409, 'REVIEW_REQUIRED');

    $pending = $preview(585);
    $older = $preview(586);
    $posted = data($confirm($pending, $key));
    expect(data($confirm($pending, $key)))->toEqual($posted);
    assertError($confirm($pending), 409, 'STALE_VERSION');
    assertError($confirm($older), 409, 'STALE_VERSION');
});

test('CI-D deletion retains the queued owner scope and makes the job terminal without posting', function (): void {
    $actor = 97;
    seedSessionActor($actor);
    grantFixture($actor, 'catalog_read');
    foreach ([uid(40), uid(41)] as $place) {
        grantFixture($actor, 'read', $place);
        grantFixture($actor, 'receipt', $place);
    }
    $path = '/drafts/'.uid(588);
    data(send('POST', '/drafts', ['id' => uid(588), 'kind' => 'receipt', 'input' => ['lines' => [line(['to' => uid(41)])]]], $actor));
    $id = data(send('POST', $path.'/queue', ['expectedVersion' => 1], $actor), 202)['jobId'];
    data(send('PUT', $path, ['expectedVersion' => 1, 'input' => ['lines' => [line(['to' => uid(40)])]]], $actor), 200);
    data(send('DELETE', $path, ['expectedVersion' => 2], $actor), 200);
    $db = fixtureDb();
    $revoke = $db->prepare("DELETE FROM kufang.capability WHERE account_id=? AND name='read' AND place_id=?");
    $revoke->execute([uid($actor), uid(40)]);
    $job = '/jobs/'.$id;
    expect(data(send('GET', $job, actor: $actor), 200)['status'])->toBe('ready');
    assertError(send('GET', $job), 404, 'NOT_FOUND');
    $before = counts();
    workerOnce($id);
    expect(data(send('GET', $job, actor: $actor), 200))->toBe([
        'id' => $id, 'status' => 'failed', 'eventId' => null, 'errorCode' => 'STALE_VERSION',
    ]);
    expect(counts())->toBe($before);
    $revoke->execute([uid($actor), uid(41)]);
    assertError(send('GET', $job, actor: $actor), 404, 'NOT_FOUND');
});

test('CI-D expired and handled failures share the same five-attempt budget', function (): void {
    $report = data(send('POST', '/reports', ['filters' => ['placeId' => uid(41)]]), 202);
    $db = fixtureDb();
    $lookup = $db->prepare('SELECT id FROM kufang.outbox WHERE report_id = ?');
    $lookup->execute([$report['id']]);
    $id = (string) $lookup->fetchColumn();
    $state = static fn () => $db->query('SELECT state, tries, error_code FROM kufang.outbox WHERE id='.(int) $id)->fetch(PDO::FETCH_ASSOC);
    $clock = static fn (int $seconds): string => '2026-10-15T16:00:'.sprintf('%02d', $seconds).'.000000Z';
    workerOnce($id, ['P3B_WORKER_FAULT' => 'transient-before-publish']);
    expect($state())->toBe(['state' => 'ready', 'tries' => 1, 'error_code' => null]);
    $gate = 92221;
    foreach ([1, 3, 7, 15] as $index => $second) {
        $db->exec("SELECT pg_advisory_lock(1345536257, $gate)");
        $process = proc_open(workerCommand($id), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: workerEnvironment([
            'P3B_WORKER_CLOCK' => $clock($second), 'P3B_WORKER_LEASE_SECONDS' => '1',
            'P3B_WORKER_GATE_BEFORE_PUBLISH' => (string) $gate,
        ]));
        try {
            $pid = gatePid($db, $gate);
            expect($state())->toBe(['state' => 'leased', 'tries' => $index + 2, 'error_code' => null]);
            $db->query('SELECT pg_terminate_backend('.$pid.')');
        } finally {
            $db->exec("SELECT pg_advisory_unlock(1345536257, $gate)");
            stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            expect(proc_close($process))->toBe(0, $error);
        }
    }
    workerOnce($id, ['P3B_WORKER_CLOCK' => $clock(15)]);
    expect($state()['state'])->toBe('leased');
    workerOnce($id, ['P3B_WORKER_CLOCK' => $clock(16)]);
    workerOnce($id, ['P3B_WORKER_CLOCK' => $clock(30)]);
    expect($state())->toBe(['state' => 'failed', 'tries' => 5, 'error_code' => 'RETRYABLE']);
    $status = data(send('GET', '/reports/'.$report['id']), 200);
    expect($status)->toMatchArray(['status' => 'failed', 'attachmentId' => null, 'manifest' => null]);
    expect($db->query('SELECT count(*) FROM kufang.outbox_effect WHERE outbox_id='.(int) $id)->fetchColumn())->toBe(0);
});

test('D-043 catalog read, current holdings and open loan origins grant item metadata visibility', function (): void {
    $actor = 98;
    $item = uid(590);
    $a = uid(40);
    $b = uid(41);
    $db = fixtureDb();
    $db->prepare("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES (?,'D-043 synthetic item','ea','none')")->execute([$item]);
    $db->prepare("INSERT INTO kufang.item_code VALUES ('R2-D043-ITEM',?,true)")->execute([$item]);
    data(receive(41, item: 590));
    seedSessionActor($actor);
    grantFixture($actor, 'read', $a);
    grantFixture($actor, 'report', $a);
    grantFixture($actor, 'catalog_read');
    $path = '/items/'.$item;
    $holdings = '/holdings?placeId='.$a.'&itemId='.$item;
    $report = ['filters' => ['placeId' => $a, 'itemId' => $item]];
    expect(data(send('GET', $path, actor: $actor), 200)['id'])->toBe($item);
    expect(data(send('GET', $holdings, actor: $actor), 200)['rows'])->toBe([]);
    data(send('POST', '/reports', $report, $actor), 202);

    $db->prepare("UPDATE kufang.capability SET mode='deny' WHERE account_id=? AND name='catalog_read'")->execute([uid($actor)]);
    assertError(send('GET', $path, actor: $actor), 404, 'NOT_FOUND');
    assertError(send('GET', $holdings, actor: $actor), 404, 'NOT_FOUND');
    assertError(send('POST', '/reports', $report, $actor), 404, 'NOT_FOUND');
    grantFixture($actor, 'read', $b);
    data(send('GET', $path, actor: $actor), 200);

    $loan = uid(591);
    $member = uid(592);
    $db->prepare("INSERT INTO kufang.member VALUES (?,'D-043 synthetic borrower',true)")->execute([$member]);
    data(send('POST', '/loans', ['memberId' => $member, 'lines' => [
        line(['from' => $b, 'loanAllocationIds' => [$loan]], item: 590),
    ]]));
    $stock = $db->prepare('SELECT qty FROM kufang.holding WHERE place_id=? AND item_id=?');
    $stock->execute([$b, $item]);
    expect(Wire::decimal($stock->fetchColumn()))->toBe('0');
    data(send('GET', $path, actor: $actor), 200);
    data(send('GET', $holdings, actor: $actor), 200);
    data(send('POST', '/reports', $report, $actor), 202);

    data(send('POST', '/settlements', ['lines' => [[
        'loanAllocationId' => $loan, 'memberId' => $member, 'qty' => '1', 'outcome' => 'lost',
    ]]]));
    assertError(send('GET', $path, actor: $actor), 404, 'NOT_FOUND');
    assertError(send('GET', $holdings, actor: $actor), 404, 'NOT_FOUND');
    assertError(send('POST', '/reports', $report, $actor), 404, 'NOT_FOUND');
});

function liveFixtureRoom(int $id): string
{
    fixtureDb()->prepare("INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase,live_at)
        VALUES (?, ?, ?, ?, ?, 'room', true, 'live', '2026-09-01Z')")
        ->execute([uid($id), uid(90), uid($id), 'M1-'.$id, 'Synthetic M1 room '.$id]);

    return uid($id);
}

test('R3-04 replays draft create and queue only through their retained scope', function (): void {
    $actor = 110;
    seedSessionActor($actor);
    $a = liveFixtureRoom(701);
    $b = liveFixtureRoom(702);
    foreach ([$a, $b] as $place) {
        grantFixture($actor, 'read', $place);
        grantFixture($actor, 'receipt', $place);
    }
    $id = uid(703);
    $original = ['lines' => [line(['to' => $a])]];
    $replacement = ['lines' => [line(['to' => $b])]];
    $create = ['id' => $id, 'kind' => 'receipt', 'input' => $original];
    $createKey = ['Idempotency-Key' => uid(704)];
    $queueKey = ['Idempotency-Key' => uid(705)];
    $created = data(send('POST', '/drafts', $create, $actor, $createKey));
    $queue = "/drafts/$id/queue";
    $queued = data(send('POST', $queue, ['expectedVersion' => 1], $actor, $queueKey), 202);
    data(send('PUT', "/drafts/$id", ['expectedVersion' => 1, 'input' => $replacement], $actor), 200);
    $revoke = fixtureDb()->prepare("DELETE FROM kufang.capability WHERE account_id = ? AND name = 'read' AND place_id = ?");
    $revoke->execute([uid($actor), $b]);
    $before = counts();

    assertError(send('GET', "/drafts/$id", actor: $actor), 404, 'NOT_FOUND');
    $createReplay = send('POST', '/drafts', $create, $actor, $createKey);
    $queueReplay = send('POST', $queue, ['expectedVersion' => 1], $actor, $queueKey);
    expect(data($createReplay))->toEqual($created)
        ->and(data($queueReplay, 202))->toEqual($queued)
        ->and(array_map('strtolower', $createReplay[2]))->toContain('idempotency-replayed: true')
        ->and(array_map('strtolower', $queueReplay[2]))->toContain('idempotency-replayed: true');
    assertError(send('POST', '/drafts', array_replace($create, ['input' => $replacement]), $actor, $createKey), 409, 'IDEMPOTENCY_CONFLICT');
    assertError(send('POST', '/drafts/'.uid(706).'/queue', ['expectedVersion' => 1], $actor, $queueKey), 409, 'IDEMPOTENCY_CONFLICT');
    grantFixture($actor, 'read', $b);
    $revoke->execute([uid($actor), $a]);
    data(send('GET', "/drafts/$id", actor: $actor), 200);
    assertError(send('POST', '/drafts', $create, $actor, $createKey), 404, 'NOT_FOUND');
    assertError(send('POST', $queue, ['expectedVersion' => 1], $actor, $queueKey), 404, 'NOT_FOUND');
    expect(counts())->toBe($before);
});

test('R3-05 enforces the JSON media-type grammar before authentication', function (): void {
    $path = '/receipts';
    $body = ['lines' => [line(['to' => uid(41)])]];
    foreach (['Application/JSON', 'application/json; charset=utf-8', 'application/JSON'."\t;\t".'Charset="UTF-8"'] as $type) {
        assertError(send('POST', $path, '{}', headers: ['Content-Type' => $type, 'Cookie' => '']), 401, 'UNAUTHENTICATED');
        data(send('POST', $path, $body, headers: ['Content-Type' => $type]));
    }
    $before = counts();
    foreach ([
        'application/json; other=utf-8', 'application/json; charset=ascii', 'application/json; charset=utf-8; charset=utf-8',
        'application/json; charset="UTF-8', 'application/json;', 'application/problem+json',
    ] as $type) {
        assertError(send('POST', $path, $body, headers: ['Content-Type' => $type]), 415, 'UNSUPPORTED_MEDIA');
        assertError(send('POST', $path, '{', headers: ['Content-Type' => $type, 'Cookie' => '']), 415, 'UNSUPPORTED_MEDIA');
    }
    expect(counts())->toBe($before);
});

test('D-049 orders all count confirmation stage-5 failures', function (bool $approval, bool $complete, bool $revisionChanged, bool $badDigest): void {
    // Each variant gets its own room, so neither an earlier count boundary nor
    // another fixture can introduce an unintended stage-5 condition.
    $number = 720 + 8 * (int) $approval + 4 * (int) $complete + 2 * (int) $revisionChanged + (int) $badDigest;
    $place = liveFixtureRoom($number);
    $id = uid($number + 100);
    $review = data(send('POST', '/counts', [
        'id' => $id, 'placeIds' => [$place], 'observations' => [['key' => holdingKey($number), 'qty' => '1']],
    ]));
    $digest = $badDigest ? str_repeat('a', 64) : $review['reviewDigest'];
    $db = fixtureDb();
    $actor = 80;
    $path = "/counts/$id/confirm";
    $body = ['reviewDigest' => $digest];
    if ($approval) {
        $actor = 82;
        grantFixture($actor, 'read', $place);
        grantFixture($actor, 'approve', $place);
        $proposal = data(send('POST', '/approvals', [
            'id' => uid($number + 200), 'command' => 'count_confirm',
            'input' => ['countId' => $id, 'reviewDigest' => $review['reviewDigest']],
        ]));
        $approvalId = $proposal['id'];
        $basisDigest = $proposal['basisDigest'];
        if ($badDigest) {
            // A normally proposed approval validates the review digest at
            // creation. Seed a second pending proposal with a mismatched
            // review digest but internally consistent input and basis digests.
            $select = $db->prepare('SELECT basis FROM kufang.approval WHERE id = ?');
            $select->execute([$approvalId]);
            $basis = json_decode($select->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
            $input = ['countId' => $id, 'reviewDigest' => $digest];
            $inputDigest = Wire::digest(['command' => 'count_confirm', 'input' => $input]);
            $basis['inputDigest'] = $inputDigest;
            $basisDigest = Wire::digest($basis);
            $approvalId = uid($number + 300);
            $db->prepare("INSERT INTO kufang.approval (id, proposer_id, command, input, input_digest, basis, basis_digest)
                VALUES (?, ?, 'count_confirm', ?, ?, ?, ?)")
                ->execute([$approvalId, uid(80), Wire::canonical($input), $inputDigest, Wire::canonical($basis), $basisDigest]);
        }
        $check = $db->prepare('SELECT input, input_digest, basis, basis_digest, event_id FROM kufang.approval WHERE id = ?');
        $check->execute([$approvalId]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        $input = json_decode($row['input'], true, 512, JSON_THROW_ON_ERROR);
        expect($row['event_id'])->toBeNull()
            ->and($row['input_digest'])->toBe(Wire::digest(['command' => 'count_confirm', 'input' => $input]))
            ->and($row['basis_digest'])->toBe($basisDigest)
            ->and(Wire::digest(json_decode($row['basis'], true, 512, JSON_THROW_ON_ERROR)))->toBe($basisDigest);
        $path = "/approvals/$approvalId/approve";
        $body = ['basisDigest' => $basisDigest];
        $digest = $input['reviewDigest'];
    }
    if ($complete) {
        // Confirmation normally advances the revision. Insert a completed
        // session without moving its place revision to isolate condition 1.
        $event = $db->prepare("INSERT INTO kufang.event (kind, effective_at, recorded_at, actor_id)
            VALUES ('count', ?, ?, ?) RETURNING id");
        $event->execute([Harness::CLOCK, Harness::CLOCK, uid(80)]);
        $db->prepare('UPDATE kufang.count_session SET event_id = ? WHERE id = ?')->execute([$event->fetchColumn(), $id]);
    }
    if ($revisionChanged) {
        $db->prepare('UPDATE kufang.place SET revision = revision + 1 WHERE id = ?')->execute([$place]);
    }
    $check = $db->prepare('SELECT c.event_id IS NOT NULL AS complete, p.revision <> s.place_revision AS revision_changed,
        c.review_digest <> ? AS digest_changed
        FROM kufang.count_session c JOIN kufang.count_scope s ON s.count_id = c.id
        JOIN kufang.place p ON p.id = s.place_id WHERE c.id = ?');
    $check->execute([$digest, $id]);
    expect($check->fetch(PDO::FETCH_ASSOC))->toBe([
        'complete' => $complete, 'revision_changed' => $revisionChanged, 'digest_changed' => $badDigest,
    ]);

    if (! ($complete || $revisionChanged || $badDigest)) {
        expect(data(send('POST', $path, $body, $actor))['kind'])->toBe('count');

        return;
    }

    $before = counts();
    assertError(send('POST', $path, $body, $actor), 409, $complete ? 'STALE_VERSION' : 'REVIEW_REQUIRED',
        ! $complete && ! $revisionChanged ? '/reviewDigest' : null);
    expect(counts())->toBe($before);
})->with([false, true])->with([
    'current review' => [false, false, false],
    'completed only' => [true, false, false],
    'revision only' => [false, true, false],
    'digest only' => [false, false, true],
    'completed and revision' => [true, true, false],
    'completed and digest' => [true, false, true],
    'revision and digest' => [false, true, true],
]);

test('R3-09 depleted item references follow receipt and draft scope while read filters hide them', function (): void {
    $actor = 112;
    seedSessionActor($actor);
    $readable = liveFixtureRoom(750);
    $hidden = liveFixtureRoom(751);
    grantFixture($actor, 'read', $readable);
    grantFixture($actor, 'receipt', $readable);
    grantFixture($actor, 'report', $readable);
    foreach ([752, 753] as $item) {
        $db = fixtureDb();
        $db->prepare("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES (?, 'Synthetic depleted item','ea','none')")
            ->execute([uid($item)]);
        $db->prepare('INSERT INTO kufang.item_code VALUES (?,?,true)')->execute(['DEPLETED-'.$item, uid($item)]);
        data(receive(751, item: $item));
        data(send('POST', '/issues', [
            'purpose' => 'distribution',
            'lines' => [line(['from' => $hidden, 'condition' => 'fit'], item: $item)],
        ]));
        assertError(send('GET', '/items/'.uid($item), actor: $actor), 404, 'NOT_FOUND');
        assertError(send('GET', '/holdings?itemId='.uid($item), actor: $actor), 404, 'NOT_FOUND');
        assertError(send('POST', '/reports', ['filters' => ['itemId' => uid($item)]], $actor), 404, 'NOT_FOUND');
    }
    $receipt = static fn (string $place, int $item): array => ['lines' => [line(['to' => $place], item: $item)]];
    assertError(send('POST', '/receipts', $receipt($hidden, 752), $actor), 404, 'NOT_FOUND');
    data(send('POST', '/receipts', $receipt($readable, 752), $actor));
    data(send('GET', '/items/'.uid(752), actor: $actor), 200);
    $draft = ['id' => uid(754), 'kind' => 'receipt', 'input' => $receipt($hidden, 753)];
    assertError(send('POST', '/drafts', $draft, $actor), 404, 'NOT_FOUND');
    data(send('POST', '/drafts', array_replace($draft, ['input' => $receipt($readable, 753)]), $actor));
    assertError(send('GET', '/holdings?itemId='.uid(753), actor: $actor), 404, 'NOT_FOUND');
});

test('D-051 uses the same custody predicate for scan, holdings and report filters', function (): void {
    $actor = 114;
    seedSessionActor($actor);
    $a = liveFixtureRoom(760);
    $b = liveFixtureRoom(761);
    grantFixture($actor, 'read', $a);
    grantFixture($actor, 'report', $a);
    grantFixture($actor, 'catalog_read');
    $db = fixtureDb();
    $insert = $db->prepare('INSERT INTO kufang.tracked_unit (id,item_id,asset_tag) VALUES (?,?,?)');
    foreach ([762, 763, 764] as $unit) {
        $insert->execute([uid($unit), uid(5), 'M1-UNIT-'.$unit]);
    }
    $state = static function (int $unit, bool $allowed, ?string $filterPlace = null) use ($actor, $a): void {
        $checks = [
            send('GET', '/scan?code=M1-UNIT-'.$unit, actor: $actor),
            send('GET', '/holdings?unitId='.uid($unit), actor: $actor),
            send('POST', '/reports', ['filters' => ['placeId' => $filterPlace ?? $a, 'unitId' => uid($unit)]], $actor),
        ];
        if ($allowed) {
            expect(array_column($checks, 0))->toBe([200, 200, 202]);
        } else {
            foreach ($checks as $result) {
                assertError($result, 404, 'NOT_FOUND');
            }
        }
    };
    $state(762, true); // Never stocked and catalog_read.
    data(receive(760, item: 5, unit: 763));
    $state(763, true); // Current, readable custody.
    $history = '/holdings?placeId='.$a.'&asOf='.rawurlencode(Harness::CLOCK);
    $historicalUnits = static fn () => array_column(data(send('GET', $history, actor: $actor), 200)['rows'], 'unitId');
    expect($historicalUnits())->toContain(uid(763));
    expect(array_column(data(send('GET', '/holdings?unitId='.uid(763), actor: $actor), 200)['rows'], 'unitId'))->toBe([uid(763)]);
    $key = ['Idempotency-Key' => uid(765)];
    $reportBody = ['filters' => ['placeId' => $a, 'unitId' => uid(763)]];
    $report = data(send('POST', '/reports', $reportBody, $actor, $key), 202);
    data(send('POST', '/transfers', ['lines' => [
        line(['from' => $a, 'to' => $b, 'condition' => 'fit'], item: 5, unit: 763),
    ]], headers: ['X-P3A-Clock' => '2026-10-15T16:00:01.000000Z']));
    $zero = $db->prepare('SELECT qty::text FROM kufang.holding WHERE place_id = ? AND tracked_unit_id = ?');
    $zero->execute([$a, uid(763)]);
    expect($zero->fetchColumn())->toBe('0');
    $state(763, false); // Current custody hidden despite the old zero row and catalog_read.
    expect($historicalUnits())->not->toContain(uid(763));
    assertError(send('POST', '/reports', $reportBody, $actor, $key), 404, 'NOT_FOUND');
    assertError(send('POST', '/reports', ['filters' => ['placeId' => $a]], $actor, $key), 404, 'NOT_FOUND');
    grantFixture($actor, 'read', $b);
    grantFixture($actor, 'report', $b);
    expect($historicalUnits())->toContain(uid(763));
    expect(array_column(data(send('GET', '/holdings?unitId='.uid(763), actor: $actor), 200)['rows'], 'unitId'))->toBe([uid(763)]);
    $read = $db->prepare("UPDATE kufang.capability SET mode = ? WHERE name = 'read' AND account_id = ? AND place_id = ?");
    $read->execute(['deny', uid($actor), $b]);
    expect($historicalUnits())->not->toContain(uid(763));
    $read->execute(['direct', uid($actor), $b]);
    expect($historicalUnits())->toContain(uid(763));
    expect(data(send('POST', '/reports', $reportBody, $actor, $key), 202))->toEqual($report);

    $member = uid(767);
    $db->prepare("INSERT INTO kufang.member VALUES (?, 'Synthetic D-051 borrower', true)")->execute([$member]);
    data(receive(760, item: 5, unit: 764));
    data(send('POST', '/loans', ['memberId' => $member, 'lines' => [
        line(['from' => $a], item: 5, unit: 764) + ['loanAllocationIds' => [uid(766)]],
    ]]));
    $state(764, true); // Open loan origin is readable.
    $read->execute(['deny', uid($actor), $a]);
    $state(764, false, $b);
    $read->execute(['direct', uid($actor), $a]);
    data(send('POST', '/settlements', ['lines' => [[
        'loanAllocationId' => uid(766), 'memberId' => $member, 'qty' => '1',
        'lotId' => null, 'unitId' => uid(764), 'outcome' => 'lost', 'to' => null,
    ]]]));
    $state(764, true); // Terminal custody resolves to the last physical place.
    $read->execute(['deny', uid($actor), $a]);
    $state(764, false, $b);
    $db->prepare("DELETE FROM kufang.capability WHERE name = 'catalog_read' AND account_id = ?")->execute([uid($actor)]);
    $state(762, false, $b);
});

test('M2R-04 a ready report no longer displays the label of a unit in hidden custody', function (): void {
    $actor = 116;
    seedSessionActor($actor);
    $source = liveFixtureRoom(768);
    $destination = liveFixtureRoom(769);
    grantFixture($actor, 'read', $source);
    grantFixture($actor, 'report', $source);
    $unit = uid(770);
    $tag = 'SYNTHETIC-REPORT-UNIT';
    $db = fixtureDb();
    $db->prepare('INSERT INTO kufang.tracked_unit (id,item_id,asset_tag) VALUES (?,?,?)')->execute([$unit, uid(5), $tag]);
    data(receive(768, item: 5, unit: 770));
    $report = data(send('POST', '/reports', ['filters' => ['placeId' => $source, 'unitId' => $unit]], $actor), 202);
    $job = $db->prepare('SELECT id FROM kufang.outbox WHERE report_id = ?');
    $job->execute([$report['id']]);
    workerOnce((string) $job->fetchColumn());
    $path = '/reports/'.$report['id'];
    $ready = inertiaProps($path, $actor);
    expect($ready['data']['status'])->toBe('ready')->and($ready['display']['units'])->toBe([$unit => $tag]);
    $artifact = '/api/v1/attachments/'.$ready['data']['attachmentId'].'/original';
    [$status, $bytes] = sendRaw('GET', $artifact, actor: $actor);
    expect($status)->toBe(200);

    data(send('POST', '/transfers', ['lines' => [
        line(['from' => $source, 'to' => $destination, 'condition' => 'fit'], item: 5, unit: 770),
    ]], headers: ['X-P3A-Clock' => '2026-10-15T16:00:01.000000Z']));
    $hidden = inertiaProps($path, $actor);
    expect($hidden['data'])->toBe($ready['data'])->and($hidden['display']['units'])->toBe([]);
    expect(array_slice(sendRaw('GET', $artifact, actor: $actor), 0, 2))->toBe([200, $bytes]);
});

test('R3-07 rechecks draft source and authorization before retrying a transient failure', function (bool $stale, bool $denied, bool $exhausted): void {
    $variant = 4 * (int) $stale + 2 * (int) $denied + (int) $exhausted;
    $actor = 120 + $variant;
    seedSessionActor($actor);
    $place = liveFixtureRoom(780 + $variant);
    $draft = uid(790 + $variant);
    grantFixture($actor, 'read', $place);
    grantFixture($actor, 'receipt', $place);
    data(send('POST', '/drafts', [
        'id' => $draft, 'kind' => 'receipt', 'input' => ['lines' => [line(['to' => $place])]],
    ], $actor));
    $job = data(send('POST', "/drafts/$draft/queue", ['expectedVersion' => 1], $actor), 202)['jobId'];
    if ($stale) {
        data(send('DELETE', "/drafts/$draft", ['expectedVersion' => 1], $actor), 200);
    }
    $db = fixtureDb();
    if ($denied) {
        $db->prepare("UPDATE kufang.capability SET mode = 'deny' WHERE account_id = ? AND name = 'read' AND place_id = ?")
            ->execute([uid($actor), $place]);
    }
    if ($exhausted) {
        // Model four prior failed attempts with a recoverable fourth lease.
        $db->prepare("UPDATE kufang.outbox SET state = 'leased', tries = 4, lease_token = ?, lease_until = ? WHERE id = ?")
            ->execute([uid(799), Harness::CLOCK, $job]);
    }
    $before = counts();
    workerOnce($job, ['P3B_WORKER_FAULT' => 'transient-before-publish']);
    $query = $db->prepare('SELECT state, tries, error_code,
        (SELECT count(*) FROM kufang.outbox_effect WHERE outbox_id = o.id) AS effects
        FROM kufang.outbox o WHERE id = ?');
    $query->execute([$job]);
    $terminal = $stale || $denied || $exhausted;
    expect($query->fetch(PDO::FETCH_ASSOC))->toBe([
        'state' => $terminal ? 'failed' : 'ready',
        'tries' => $exhausted ? 5 : 1,
        'error_code' => match (true) {
            $stale => 'STALE_VERSION',
            $denied => 'FORBIDDEN',
            $exhausted => 'RETRYABLE',
            default => null,
        },
        'effects' => 0,
    ])->and(counts())->toBe($before);
})->with([
    'transient only' => [false, false, false],
    'stale before authorization and exhaustion' => [true, true, true],
    'hidden scope before exhaustion' => [false, true, true],
    'exhausted before retry' => [false, false, true],
]);

test('R3-07 a queued draft cannot use a grant that now requires approval', function (): void {
    $actor = 131;
    seedSessionActor($actor);
    $place = liveFixtureRoom(813);
    grantFixture($actor, 'read', $place);
    grantFixture($actor, 'adjust', $place);
    data(receive(813));
    $id = uid(814);
    data(send('POST', '/drafts', [
        'id' => $id, 'kind' => 'issue',
        'input' => ['purpose' => 'loss', 'lines' => [line(['from' => $place, 'condition' => 'fit'])]],
    ], $actor));
    $job = data(send('POST', "/drafts/$id/queue", ['expectedVersion' => 1], $actor), 202)['jobId'];
    fixtureDb()->prepare("UPDATE kufang.capability SET mode = 'approval' WHERE name = 'adjust' AND account_id = ? AND place_id = ?")
        ->execute([uid($actor), $place]);
    $before = counts();
    workerOnce($job);
    expect(data(send('GET', '/jobs/'.$job, actor: $actor), 200))->toMatchArray([
        'status' => 'failed', 'errorCode' => 'FORBIDDEN', 'eventId' => null,
    ])->and(counts())->toBe($before);
});

test('M1R2 database failures protect private values and correlate the exact API error envelope', function (): void {
    $place = liveFixtureRoom(979);
    $private = 'synthetic-private-receipt-note';
    $input = ['note' => $private, 'lines' => [line(['to' => $place])]];
    $draft = uid(989);
    data(send('POST', '/drafts', ['id' => $draft, 'kind' => 'receipt', 'input' => $input]));
    $job = data(send('POST', "/drafts/$draft/queue", ['expectedVersion' => 1]), 202)['jobId'];
    $before = counts();
    $db = fixtureDb();
    expect($db->query('SHOW log_error_verbosity')->fetchColumn())->toBe('terse')
        ->and($db->query('SHOW log_min_error_statement')->fetchColumn())->toBe('panic')
        ->and($db->query('SHOW log_min_messages')->fetchColumn())->toBe('log');
    $db->exec(<<<'SQL'
        CREATE FUNCTION kufang.fixture_private_failure() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.note = 'synthetic-private-receipt-note' THEN
                RAISE check_violation USING MESSAGE = 'Synthetic rejected note: ' || NEW.note, DETAIL = NEW.note;
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER fixture_private_failure BEFORE INSERT ON kufang.event
            FOR EACH ROW EXECUTE FUNCTION kufang.fixture_private_failure();
        SQL);
    $logPath = tempnam(sys_get_temp_dir(), 'kufang-db-log-');
    try {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->useEnvironmentPath('/dev')->loadEnvironmentFrom('null');
        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();
        // Keep PHPUnit's handlers installed for in-process requests.
        restore_error_handler();
        restore_exception_handler();
        foreach (['pgsql', 'draft_worker'] as $connection) {
            expect(config("database.connections.$connection.mask_bindings_in_exception_messages"))->toBeTrue();
        }
        config(['logging.default' => 'single', 'logging.channels.single.path' => $logPath]);
        [$session, $csrf] = tokens(80);
        $request = Request::create(testBaseUrl().'/api/v1/receipts', 'POST',
            cookies: ['kufang_session' => Wire::base64url($session)],
            server: [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => Wire::base64url($csrf), 'HTTP_IDEMPOTENCY_KEY' => uid(978),
                'HTTP_X_P3A_CLOCK' => Harness::CLOCK,
            ],
            content: Wire::canonical($input));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        expect($response->getStatusCode())->toBe(500)
            ->and($response->getContent())->toBe('{"error":{"code":"INTERNAL","field":null}}')
            ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
        $correlationId = $response->headers->get('X-Request-Id');
        Assert::assertNotNull($correlationId);
        $apiLog = file_get_contents($logPath);
        $workerLog = workerOnce($job);
        foreach ([
            [$apiLog, 'POST /receipts', $correlationId],
            [$workerLog, 'draft_post', $job],
        ] as [$log, $operation, $id]) {
            $context = json_encode(['sqlstate' => '23514', 'operation' => $operation, 'correlation_id' => $id], JSON_UNESCAPED_SLASHES);
            expect($log)->toContain('Database operation failed '.$context);
            foreach ([$private, 'Synthetic rejected note', 'insert into', 'PDOException'] as $detail) {
                Assert::assertStringNotContainsString($detail, (string) $log);
            }
        }
        Route::get('/api/v1/fixture-unmapped', static function () use ($private): never {
            throw new LogicException($private);
        });
        $request = Request::create(testBaseUrl().'/api/v1/fixture-unmapped', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        expect($response->getStatusCode())->toBe(500)
            ->and($response->getContent())->toBe('{"error":{"code":"INTERNAL","field":null}}')
            ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
        $correlationId = $response->headers->get('X-Request-Id');
        Assert::assertNotNull($correlationId);
        $context = json_encode(['operation' => 'api/v1/fixture-unmapped', 'correlation_id' => $correlationId], JSON_UNESCAPED_SLASHES);
        $apiLog = file_get_contents($logPath);
        expect($apiLog)->toContain('API operation failed '.$context);
        Assert::assertStringNotContainsString($private, (string) $apiLog);
        expect(counts())->toBe($before);
    } finally {
        $db->exec('DROP TRIGGER fixture_private_failure ON kufang.event; DROP FUNCTION kufang.fixture_private_failure()');
        unlink($logPath);
    }
});

test('D-057 a captured session must remain current after the worker checks source freshness', function (string $sessionState, bool $stale): void {
    $actor = match ($sessionState) {
        'expired' => 132,
        'missing' => $stale ? 134 : 133,
        default => throw new LogicException('Unexpected session fixture'),
    };
    seedSessionActor($actor);
    $place = liveFixtureRoom(820 + $actor);
    grantFixture($actor, 'read', $place);
    grantFixture($actor, 'receipt', $place);
    $draft = uid(830 + $actor);
    data(send('POST', '/drafts', [
        'id' => $draft, 'kind' => 'receipt', 'input' => ['lines' => [line(['to' => $place])]],
    ], $actor));
    $job = data(send('POST', "/drafts/$draft/queue", ['expectedVersion' => 1], $actor), 202)['jobId'];
    if ($stale) {
        data(send('DELETE', "/drafts/$draft", ['expectedVersion' => 1], $actor), 200);
    }
    $db = fixtureDb();
    $db->prepare($sessionState === 'expired'
        ? "UPDATE kufang.auth_session SET expires_at = '2026-10-15T16:00:00Z' WHERE account_id = ?"
        : 'DELETE FROM kufang.auth_session WHERE account_id = ?')->execute([uid($actor)]);
    $before = counts();
    workerOnce($job);
    $state = $db->prepare('SELECT state, error_code, (SELECT count(*) FROM kufang.outbox_effect WHERE outbox_id = o.id) AS effects
        FROM kufang.outbox o WHERE id = ?');
    $state->execute([$job]);
    expect($state->fetch(PDO::FETCH_ASSOC))->toBe([
        'state' => 'failed', 'error_code' => $stale ? 'STALE_VERSION' : 'UNAUTHENTICATED', 'effects' => 0,
    ])->and(counts())->toBe($before);
})->with([
    'expired session' => ['expired', false],
    'missing session' => ['missing', false],
    'stale source and missing session' => ['missing', true],
]);

test('M1R-05 a transient draft attempt honors a backdate revocation before retry or exhaustion', function (int $attempt): void {
    $actor = 135 + $attempt;
    seedSessionActor($actor);
    $place = liveFixtureRoom(980 + $attempt);
    foreach (['read', 'receipt', 'backdate'] as $grant) {
        grantFixture($actor, $grant, $place);
    }
    $draft = uid(990 + $attempt);
    data(send('POST', '/drafts', [
        'id' => $draft, 'kind' => 'receipt',
        'input' => ['effectiveAt' => '2026-10-15T15:59:00Z', 'lines' => [line(['to' => $place])]],
    ], $actor));
    $job = data(send('POST', "/drafts/$draft/queue", ['expectedVersion' => 1], $actor), 202)['jobId'];
    $db = fixtureDb();
    $lookup = $db->prepare('SELECT state, tries, error_code, (SELECT count(*) FROM kufang.outbox_effect WHERE outbox_id = o.id) AS effects
        FROM kufang.outbox o WHERE id = ?');
    $clock = static fn (int $second) => sprintf('2026-10-15T16:00:%02d.000000Z', $second);
    $before = counts();
    $seconds = [0, 1, 3, 7, 15];
    foreach (array_slice($seconds, 0, $attempt - 1) as $index => $second) {
        workerOnce($job, ['P3B_WORKER_CLOCK' => $clock($second), 'P3B_WORKER_FAULT' => 'transient-before-publish']);
        $lookup->execute([$job]);
        expect($lookup->fetch(PDO::FETCH_ASSOC))->toBe(['state' => 'ready', 'tries' => $index + 1, 'error_code' => null, 'effects' => 0]);
    }
    $gate = 92230 + $attempt;
    $db->exec("SELECT pg_advisory_lock(1345536257, $gate)");
    $process = proc_open(workerCommand($job), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: workerEnvironment([
        'P3B_WORKER_CLOCK' => $clock($seconds[$attempt - 1]),
        'P3B_WORKER_FAULT' => 'transient-before-publish',
        'P3B_WORKER_GATE_BEFORE_PUBLISH' => (string) $gate,
    ]));
    try {
        gatePid($db, $gate, 8);
        $lookup->execute([$job]);
        expect($lookup->fetch(PDO::FETCH_ASSOC))->toBe(['state' => 'leased', 'tries' => $attempt, 'error_code' => null, 'effects' => 0]);
        $db->prepare("UPDATE kufang.capability SET mode = 'deny' WHERE account_id = ? AND name = 'backdate' AND place_id = ?")
            ->execute([uid($actor), $place]);
    } finally {
        $db->exec("SELECT pg_advisory_unlock(1345536257, $gate)");
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $output);
    }
    $lookup->execute([$job]);
    expect($lookup->fetch(PDO::FETCH_ASSOC))->toBe(['state' => 'failed', 'tries' => $attempt, 'error_code' => 'FORBIDDEN', 'effects' => 0])
        ->and(counts())->toBe($before);
})->with(['first attempt' => 1, 'fifth attempt' => 5]);

test('R3-07 report revocation after a transient attempt takes priority over continued retries', function (): void {
    $actor = 128;
    seedSessionActor($actor);
    $place = liveFixtureRoom(800);
    grantFixture($actor, 'read', $place);
    grantFixture($actor, 'report', $place);
    $report = data(send('POST', '/reports', ['filters' => ['placeId' => $place]], $actor), 202);
    $db = fixtureDb();
    $lookup = $db->prepare('SELECT id FROM kufang.outbox WHERE report_id = ?');
    $lookup->execute([$report['id']]);
    $job = (string) $lookup->fetchColumn();
    $before = counts();
    workerOnce($job, ['P3B_WORKER_FAULT' => 'transient-before-publish']);
    expect(data(send('GET', '/jobs/'.$job, actor: $actor), 200)['status'])->toBe('ready');
    $change = $db->prepare("UPDATE kufang.capability SET mode = ? WHERE account_id = ? AND name = 'report' AND place_id = ?");
    $change->execute(['deny', uid($actor), $place]);
    workerOnce($job, [
        'P3B_WORKER_FAULT' => 'transient-before-publish', 'P3B_WORKER_CLOCK' => '2026-10-15T16:00:01.000000Z',
    ]);
    $change->execute(['direct', uid($actor), $place]);
    expect(data(send('GET', '/jobs/'.$job, actor: $actor), 200))->toMatchArray([
        'status' => 'failed', 'errorCode' => 'FORBIDDEN', 'eventId' => null,
    ])->and(data(send('GET', '/reports/'.$report['id'], actor: $actor), 200))->toMatchArray([
        'status' => 'failed', 'attachmentId' => null, 'manifest' => null,
    ])->and(counts())->toBe($before);
    $query = $db->prepare('SELECT count(*) FROM kufang.outbox_effect WHERE outbox_id = ?');
    $query->execute([$job]);
    expect($query->fetchColumn())->toBe(0);
});

/**
 * @param  array<string, string>  $headers
 * @return array<string, mixed>
 */
function inertiaProps(string $path, int $actor = 80, array $headers = []): array
{
    [$status, $json, $responseHeaders] = sendRaw('GET', $path, actor: $actor, headers: ['X-Inertia' => 'true'] + $headers);
    expect($status)->toBe(200)
        ->and(array_map('strtolower', $responseHeaders))->toContain('cache-control: no-store, private', 'vary: x-inertia');
    $page = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    expect($page['encryptHistory'])->toBeTrue();

    return $page['props'];
}

test('M1 holdings sorts authorized rows numerically with stable ties and binds page cursors to order', function (): void {
    $place = liveFixtureRoom(810);
    fixtureDb()->prepare("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES (?, 'Synthetic numeric sort item', 'ea', 'none')")->execute([uid(7)]);
    fixtureDb()->prepare("INSERT INTO kufang.item_code VALUES ('FIXTURE-7',?,true)")->execute([uid(7)]);
    foreach ([3 => '10', 7 => '2', 8 => '2'] as $item => $quantity) {
        data(send('POST', '/receipts', ['lines' => [line(['to' => $place], $quantity, $item)]]));
    }
    $path = '/browse/stock?profile=operator&placeId='.$place.'&locationDetail=true&baseUnits=ea&limit=1&sort=available&direction=asc';
    $first = inertiaProps($path)['data'];
    $second = inertiaProps($path.'&cursor='.urlencode($first['nextCursor']))['data'];
    $third = inertiaProps($path.'&cursor='.urlencode($second['nextCursor']))['data'];
    expect(array_map(static fn ($page) => $page['rows'][0]['id'][1], [$first, $second, $third]))
        ->toBe([uid(7), uid(8), uid(3)])
        ->and($third['nextCursor'])->toBeNull();
    $desc = inertiaProps(str_replace('asc', 'desc', $path))['data'];
    expect($desc['rows'][0]['id'][1])->toBe(uid(3));
    assertError(send('GET', str_replace('asc', 'desc', $path).'&cursor='.urlencode($first['nextCursor'])), 422, 'INVALID_FIELD', '/cursor');
    assertError(send('GET', '/holdings?sort=qty'), 422, 'INVALID_FIELD', '/sort');
});

test('M1 receipt lookup partial props keep the draft and omit unreadable ancestors', function (): void {
    $actor = 130;
    seedSessionActor($actor);
    $place = liveFixtureRoom(811);
    grantFixture($actor, 'read', $place);
    grantFixture($actor, 'receipt', $place);
    grantFixture($actor, 'catalog_read');
    $id = uid(812);
    $draft = data(send('POST', '/drafts', [
        'id' => $id, 'kind' => 'receipt', 'input' => ['lines' => [line(['to' => $place])]],
    ], $actor));
    $props = inertiaProps("/drafts/$id?itemQ=FIXTURE-3", $actor, [
        'X-Inertia-Partial-Component' => 'DraftReview', 'X-Inertia-Partial-Data' => 'data,itemOptions,placeOptions',
    ]);
    expect($props['data']['input'])->toEqual($draft['input'])
        ->and($props['itemOptions'])->toHaveCount(1)
        ->and($props['itemOptions'][0])->toMatchArray([
            'id' => uid(3), 'code' => 'FIXTURE-3', 'baseUnit' => 'ea', 'entryUnits' => ['ea', 'pack'],
        ])->and($props['placeOptions'])->toEqual([
            [
                'id' => $place, 'parentId' => null, 'code' => 'M1-811', 'codePath' => 'M1-811',
                'label' => 'Synthetic M1 room 811', 'selectable' => true,
            ],
        ]);
});

test('M2R3-06 receipt partial reloads replace unit scales using the current catalog grant', function (): void {
    $actor = 138;
    seedSessionActor($actor);
    $place = liveFixtureRoom(815);
    grantFixture($actor, 'read', $place);
    grantFixture($actor, 'receipt', $place);
    grantFixture($actor, 'catalog_read');
    $id = uid(816);
    data(send('POST', '/drafts', [
        'id' => $id, 'kind' => 'receipt', 'input' => ['lines' => [line(['to' => $place])]],
    ], $actor));
    $path = "/drafts/$id";
    $scales = inertiaProps($path, $actor)['unitScales'];
    expect($scales)->toHaveKey('ea');
    $partial = ['X-Inertia-Partial-Component' => 'DraftReview', 'X-Inertia-Partial-Data' => 'session'];

    fixtureDb()->prepare("DELETE FROM kufang.capability WHERE account_id = ? AND name = 'catalog_read'")->execute([uid($actor)]);
    $revoked = inertiaProps($path, $actor, $partial);
    expect($revoked)->toHaveKey('unitScales')
        ->and($revoked['unitScales'])->toBeNull()
        ->and($revoked['session']['accountId'])->toBe(uid($actor));
    expect(inertiaProps($path, $actor))->toHaveKey('unitScales', null);

    grantFixture($actor, 'catalog_read');
    expect(inertiaProps($path, $actor, $partial))->toHaveKey('unitScales', $scales);
});

test('TIME-01 keeps site dates stable across the daylight-saving gap and overlap', function (): void {
    expect(Wire::siteDate('2026-03-08T04:59:59.999999Z'))->toBe('2026-03-07')
        ->and(Wire::siteDate('2026-03-08T05:00:00.000000Z'))->toBe('2026-03-08')
        ->and(Wire::siteDate('2026-03-08T06:59:59.999999Z'))->toBe('2026-03-08')
        ->and(Wire::siteDate('2026-03-08T07:00:00.000000Z'))->toBe('2026-03-08')
        ->and(Wire::instant('2026-11-01T01:30:00-04:00'))->toBe('2026-11-01T05:30:00.000000Z')
        ->and(Wire::instant('2026-11-01T01:30:00-05:00'))->toBe('2026-11-01T06:30:00.000000Z')
        ->and(Wire::siteDate('2026-11-01T05:30:00.000000Z'))->toBe('2026-11-01')
        ->and(Wire::siteDate('2026-11-01T06:30:00.000000Z'))->toBe('2026-11-01');
});

test('a receipt with distinct holdings rolls back on a later projection batch and replays once', function (): void {
    $room = liveFixtureRoom(9000);
    $db = fixtureDb();
    $db->exec("WITH items AS (
        INSERT INTO kufang.item (id,name,base_unit,tracking)
        SELECT ('00000000-0000-4000-8000-' || lpad(n::text, 12, '0'))::uuid,
               'Synthetic batch item ' || n, 'ea', 'none'
        FROM generate_series(10000,10250) AS series(n) RETURNING id
    )
    INSERT INTO kufang.item_code (code,item_id,canonical)
    SELECT 'BATCH-' || right(id::text, 12), id, true FROM items");
    data(receive(9000, '999999999999998', 10250));
    $input = ['lines' => array_map(static fn (int $item) => line(['to' => $room], item: $item), range(10000, 10250))];
    $bad = $input;
    $bad['lines'][250] = line(['to' => $room], '2', 10250);
    $key = ['Idempotency-Key' => uid(9001)];
    $projected = $db->prepare('SELECT qty::text FROM kufang.holding WHERE place_id = ? ORDER BY item_id');
    $before = counts();
    assertError(send('POST', '/receipts', $bad, headers: $key), 422, 'UNREPRESENTABLE_QTY');
    $projected->execute([$room]);
    expect(counts())->toBe($before)
        ->and($projected->fetchAll(PDO::FETCH_COLUMN))->toBe(['999999999999998']);

    $posted = data(send('POST', '/receipts', $input, headers: $key));
    $legs = $db->prepare('SELECT l.item_id, h.item_id AS holding_item, d.qty::text
        FROM kufang.event_line l JOIN kufang.stock_delta d USING (event_id, line_no)
        JOIN kufang.holding h ON h.id = d.holding_id
        WHERE l.event_id = ? ORDER BY l.line_no');
    $legs->execute([$posted['eventId']]);
    $expected = array_map(static fn (int $item) => [
        'item_id' => uid($item), 'holding_item' => uid($item), 'qty' => '1',
    ], range(10000, 10250));
    $projected->execute([$room]);
    $after = counts();
    expect($posted['lineCount'])->toBe(251)
        ->and($legs->fetchAll(PDO::FETCH_ASSOC))->toBe($expected)
        ->and($projected->fetchAll(PDO::FETCH_COLUMN))->toBe([...array_fill(0, 250, '1'), '999999999999999'])
        ->and($after)->toBe([$before[0] + 1, $before[1] + 251, $before[2] + 1, $before[3] + 1]);
    $replay = send('POST', '/receipts', $input, headers: $key);
    expect(Wire::canonical(data($replay)))->toBe(Wire::canonical($posted))
        ->and($replay[2])->toContain('Idempotency-Replayed: true')
        ->and(counts())->toBe($after);
});

test('a second conversion chunk reports missing items and units in input order', function (): void {
    $room = liveFixtureRoom(9002);
    $valid = line(['to' => $room]);
    $missingItem = line(['to' => $room], item: 9002);
    $missingConversion = line(['to' => $room], entry: 'bag');
    $prefix = array_fill(0, 250, $valid);
    assertError(send('POST', '/receipts', ['lines' => [...$prefix, $missingConversion]]), 422, 'UNREPRESENTABLE_QTY', '/lines/250/entryUnit');
    assertError(send('POST', '/receipts', ['lines' => [...$prefix, $missingItem]]), 404, 'NOT_FOUND');

    // The API checks item visibility first. Exercise the posting conversion path directly for error ordering.
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->useEnvironmentPath('/dev')->loadEnvironmentFrom('null');
    $app->make(Kernel::class)->bootstrap();
    restore_error_handler();
    restore_exception_handler();
    $store = new Store;
    $store->db->transaction(function () use ($store, $prefix, $valid, $missingItem, $missingConversion): void {
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $now = '2026-10-15T16:00:00.000000Z';
        $posting = new Posting($store, Access::principal($store, uid(80)), [], $now);
        foreach ([
            [[$missingConversion, $missingItem], 'UNREPRESENTABLE_QTY', '/lines/250/entryUnit'],
            [[$missingItem, $missingConversion], 'NOT_FOUND', null],
            [[$valid, $missingConversion], 'UNREPRESENTABLE_QTY', '/lines/251/entryUnit'],
        ] as [$suffix, $code, $field]) {
            expect(fn () => $posting->basicLines('receipt', ['lines' => [...$prefix, ...$suffix]], $now))
                ->toThrow(fn (ApiError $error) => expect([$error->error, $error->field])->toBe([$code, $field]));
        }
    });
});

test('one holding chunk updates existing rows and inserts missing rows', function (): void {
    $room = liveFixtureRoom(9003);
    data(receive(9003, '4', 8));
    $posted = data(send('POST', '/receipts', ['lines' => [
        line(['to' => $room], '2', 8),
        line(['to' => $room], '3', 3),
    ]]));
    $rows = fixtureDb()->prepare('SELECT d.line_no, h.item_id, d.qty::text AS leg, h.qty::text AS balance
        FROM kufang.stock_delta d JOIN kufang.holding h ON h.id = d.holding_id
        WHERE d.event_id = ? ORDER BY d.line_no');
    $rows->execute([$posted['eventId']]);
    expect($rows->fetchAll(PDO::FETCH_ASSOC))->toBe([
        ['line_no' => 1, 'item_id' => uid(8), 'leg' => '2', 'balance' => '6'],
        ['line_no' => 2, 'item_id' => uid(3), 'leg' => '3', 'balance' => '3'],
    ]);
});

test('oppositely ordered overlapping multi-item posts both commit without 40P01 (3 repetitions)', function (): void {
    $west = liveFixtureRoom(9004);
    $east = liveFixtureRoom(9005);
    $ctl = fixtureDb();
    $reader = fixtureDb();
    $deadlocks = 'SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()';
    $baseline = $reader->query($deadlocks)->fetchColumn();
    $before = counts();
    foreach (range(1, 3) as $repeat) {
        $westGate = 9700 + $repeat * 2;
        $eastGate = $westGate + 1;
        $ctl->exec("SELECT pg_advisory_lock(1345536257, $westGate), pg_advisory_lock(1345536257, $eastGate)");
        try {
            $first = sendPending('/receipts', ['lines' => [line(['to' => $west], item: 3), line(['to' => $west], item: 8)]],
                ['X-P3A-Gate-Before-Commit' => (string) $westGate]);
            $second = sendPending('/receipts', ['lines' => [line(['to' => $east], item: 8), line(['to' => $east], item: 3)]],
                ['X-P3A-Gate-Before-Commit' => (string) $eastGate]);
            expect(gatePid($reader, $westGate))->not->toBe(gatePid($reader, $eastGate));
        } finally {
            $ctl->exec("SELECT pg_advisory_unlock(1345536257, $westGate), pg_advisory_unlock(1345536257, $eastGate)");
        }
        expect(data(pendingResponse($first))['lineCount'])->toBe(2)
            ->and(data(pendingResponse($second))['lineCount'])->toBe(2);
    }
    expect($reader->query($deadlocks)->fetchColumn())->toBe($baseline)
        ->and(counts())->toBe([$before[0] + 6, $before[1] + 12, $before[2] + 6, $before[3] + 6]);
    $holdings = $reader->prepare('SELECT qty::text FROM kufang.holding WHERE place_id IN (?, ?) ORDER BY place_id, item_id');
    $holdings->execute([$west, $east]);
    expect($holdings->fetchAll(PDO::FETCH_COLUMN))->toBe(['3', '3', '3', '3']);
});

test('oppositely ordered intake catalog updates take exclusive item locks without 40P01 (3 repetitions)', function (): void {
    $ctl = fixtureDb();
    $reader = fixtureDb();
    [$low, $high] = [uid(9006), uid(9007)];
    $insert = $ctl->prepare("INSERT INTO kufang.item (id, name, base_unit, tracking) VALUES (?, ?, 'ea', 'none')");
    $code = $ctl->prepare('INSERT INTO kufang.item_code (item_id, code, canonical) VALUES (?, ?, true)');
    foreach ([$low => 'LOCK-LOW', $high => 'LOCK-HIGH'] as $id => $label) {
        $insert->execute([$id, $label]);
        $code->execute([$id, $label]);
    }
    $secret = random_bytes(32);
    $ctl->prepare("INSERT INTO kufang.intake_token (id, account_id, digest, issued_at, expires_at) VALUES (?, ?, ?, '2026-10-14Z', '2026-10-16Z')")
        ->execute([(string) Str::uuid(), uid(80), hash('sha256', $secret)]);
    // A fresh token and source network keep repeated runs out of earlier admission buckets.
    $headers = ['Authorization' => 'Bearer '.Wire::base64url($secret), 'Cookie' => '',
        'X-P3A-Source-IP' => sprintf('10.%d.%d.1', random_int(0, 255), random_int(0, 255))];
    $holdLow = $ctl->prepare('SELECT pg_advisory_lock_shared(hashtextextended(?, 0))');
    $releaseLow = $ctl->prepare('SELECT pg_advisory_unlock_shared(hashtextextended(?, 0))');
    $tryHigh = $reader->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))');
    $ctlPid = $ctl->query('SELECT pg_backend_pid()')->fetchColumn();
    $deadlocks = 'SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()';
    $baseline = $reader->query($deadlocks)->fetchColumn();
    $items = $reader->prepare('SELECT name, revision FROM kufang.item WHERE id IN (?, ?) ORDER BY id');

    foreach (range(1, 3) as $version) {
        $ascendingId = 9010 + 2 * $version;
        $approved = [];
        foreach ([[$low, $high], [$high, $low]] as $direction => $order) {
            $planId = $ascendingId + $direction;
            $plan = IntakeFixture::plan($planId);
            // Intake normalizes catalog rows by changeId. Keep each plan's item order through normalization.
            foreach ($order as $index => $item) {
                $plan['catalog'][] = ['changeId' => uid(9030 + $index), 'entity' => 'item', 'id' => $item,
                    'operation' => 'update', 'expected' => $version, 'values' => (object) ['name' => "Synthetic update $planId"]];
            }
            $preview = data(send('POST', '/intake/preview', $plan, headers: $headers), 200);
            expect($preview['findings'])->toBe([]);
            $approved[] = ['plan' => $plan, 'approval' => ['reviewDigest' => $preview['reviewDigest'],
                'approvedAt' => Harness::CLOCK, 'reference' => 'Synthetic approval', 'artifactDigest' => str_repeat('b', 64)]];
        }

        // The shared barrier blocks the first writer only if it needs an exclusive lock.
        // Queue it first so a second writer that already holds the higher lock creates a cycle on release.
        $holdLow->execute(['item:'.$low]);
        try {
            $first = sendPending('/intake/apply', $approved[0], $headers);
            $firstPid = writerBlockedBy($reader, $ctlPid);
            $second = sendPending('/intake/apply', $approved[1], $headers);
            expect(writerBlockedBy($reader, $firstPid))->not->toBe($firstPid);
            $tryHigh->execute(['item:'.$high]);
            $higherLockAvailable = $tryHigh->fetchColumn();
        } finally {
            $releaseLow->execute(['item:'.$low]);
        }

        $firstResult = pendingResponse($first);
        $secondResult = pendingResponse($second);
        expect($higherLockAvailable)->toBeTrue('A writer locked the higher item before the lower item')
            ->and($reader->query($deadlocks)->fetchColumn())->toBe($baseline, 'PostgreSQL detected a deadlock during catalog updates');
        $accepted = data($firstResult);
        assertError($secondResult, 409, 'STALE_VERSION');
        $items->execute([$low, $high]);
        expect($accepted['planId'])->toBe(uid($ascendingId))
            ->and($items->fetchAll(PDO::FETCH_ASSOC))->toBe(array_fill(0, 2, ['name' => "Synthetic update $ascendingId", 'revision' => $version + 1]));
    }
});
