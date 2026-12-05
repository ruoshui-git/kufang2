<?php

namespace Tests\Feature\M2Blackbox;

require_once __DIR__.'/Requests.php';

test('OPN-01 posts one explicitly timed declaration, replays exactly, and links a signed correction', function (): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['open_stock']);
    $input = opening(Fixture::ROOM, qty: '4.00');
    $input['effectiveAt'] = '2026-10-12T00:30:00Z';
    $headers = key(301);
    $posted = ok(request('POST', '/openings/declare', $input, headers: $headers));
    expect([$posted['kind'], $posted['effectiveAt'], $posted['businessDate'], $posted['placeIds'], $posted['originalId']])
        ->toBe(['opening_declaration', '2026-10-12T00:30:00.000000Z', '2026-10-11', [uid(Fixture::ROOM)], null]);
    expect($posted['lineCount'])->toBe(1);
    expect($f->legs($posted['eventId']))->toBe([[
        'place' => uid(Fixture::ROOM), 'item' => uid(Fixture::PLAIN), 'lot' => null, 'unit' => null,
        'condition' => 'fit', 'allocation_no' => 1, 'qty' => '4',
    ]]);
    expect($f->sql('SELECT declared_value, currency FROM event WHERE id = ?', [$posted['eventId']]))
        ->toBe([['declared_value' => null, 'currency' => null]]);
    expect($f->sql('SELECT * FROM opening_revision'))->toBe([]);
    expect($f->sql("SELECT (SELECT count(*) FROM audit) AS audits,
        (SELECT count(*) FROM request_receipt WHERE command = 'POST /openings/declare') AS receipts"))
        ->toBe([['audits' => 1, 'receipts' => 1]]);

    $before = $f->snapshot();
    $input['effectiveAt'] = '2026-10-11T20:30:00-04:00';
    $input['qty'] = '4';
    $replay = request('POST', '/openings/declare', $input, headers: $headers);
    expect(ok($replay))->toEqual($posted);
    expect(array_map(strtolower(...), $replay[2]))->toContain('idempotency-replayed: true');
    expect($f->snapshot())->toBe($before);
    denied($f, 'POST', '/openings/declare', $input + ['note' => 'Changed note'], 409, 'KEY_CONFLICT', headers: $headers);
    denied($f, 'POST', '/openings/declare', $input, 403, 'CSRF', headers: $headers + ['X-CSRF-Token' => '*']);
    $scopeDeny = [uid(Fixture::ADMIN), uid(Fixture::ROOM)];
    $f->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')", $scopeDeny);
    denied($f, 'POST', '/openings/declare', opening(Fixture::OTHER_ROOM), 404, 'NOT_FOUND', headers: $headers);
    denied($f, 'POST', '/openings/declare', $input, 404, 'NOT_FOUND', headers: $headers);
    $f->sql("DELETE FROM capability WHERE account_id = ? AND place_id = ? AND name = 'read'", $scopeDeny);

    $adjustment = ['mode' => 'adjust', 'reason' => 'M2 fixture recount', 'effectiveAt' => Fixture::EARLIER,
        'adjustments' => [['key' => ['placeId' => uid(Fixture::ROOM), 'itemId' => uid(Fixture::PLAIN),
            'lotId' => null, 'unitId' => null, 'condition' => 'fit'], 'delta' => '-4']]];
    $path = '/events/'.$posted['eventId'].'/corrections';
    $corrected = ok(request('POST', $path, $adjustment));
    expect([$corrected['kind'], $corrected['originalId'], $corrected['placeIds']])
        ->toBe(['correction', $posted['eventId'], [uid(Fixture::ROOM)]]);
    expect(array_column($f->legs($corrected['eventId']), 'qty'))->toBe(['-4']);
    $scope = ['placeId' => uid(Fixture::ROOM), 'itemId' => uid(Fixture::PLAIN)];
    expect(array_column(holdings($scope + ['asOf' => $posted['effectiveAt']]), 'qty'))->toBe(['4']);
    expect(holdings($scope + ['asOf' => Fixture::EARLIER]))->toBe([]);
    denied($f, 'POST', '/openings/declare', $input, 409, 'REFERENCE_IN_USE');
});

test('OPN-01 orders wire, scope, authorization, phase, backdate and count ahead of history', function (): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['open_stock']);
    $f->grant(Fixture::WEST, ['open_stock'], Fixture::WEST_TEMPLE);
    $input = opening(Fixture::OTHER_ROOM);
    denied($f, 'POST', '/openings/declare', array_replace($input, ['effectiveAt' => null]), 422, 'INVALID_FIELD', '/effectiveAt', Fixture::WEST);
    denied($f, 'POST', '/openings/declare', $input, 404, 'NOT_FOUND', actor: Fixture::WEST);
    denied($f, 'POST', '/openings/declare', $input, 403, 'FORBIDDEN', actor: Fixture::EAST);
    denied($f, 'POST', '/openings/declare', opening(Fixture::COMMISSIONING), 409, 'ROOM_PHASE');
    denied($f, 'POST', '/openings/declare', opening(Fixture::RETIRED), 409, 'PLACE_INELIGIBLE');
    denied($f, 'POST', '/openings/declare', array_replace(opening(Fixture::ROOM), ['effectiveAt' => Fixture::EARLIER]),
        403, 'FORBIDDEN', actor: Fixture::WEST);

    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '2')));
    $countId = uid(304);
    $count = ok(request('POST', '/counts', [
        'id' => $countId,
        'placeIds' => [uid(Fixture::ROOM)],
        'observations' => [[
            'key' => [
                'placeId' => uid(Fixture::ROOM), 'itemId' => uid(Fixture::PLAIN),
                'lotId' => null, 'unitId' => null, 'condition' => 'fit',
            ],
            'qty' => '2',
        ]],
    ]));
    ok(request('POST', '/counts/'.$countId.'/confirm', ['reviewDigest' => $count['reviewDigest']]));
    $input = opening(Fixture::ROOM);
    denied($f, 'POST', '/openings/declare', array_replace($input, ['effectiveAt' => Fixture::EARLIER]), 409, 'COUNT_BOUNDARY');
    denied($f, 'POST', '/openings/declare', $input, 409, 'REFERENCE_IN_USE');
});

test('OPN-01 sees later active history even at zero balance and exact inverses keep immutable evidence', function (): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['open_stock']);
    $laterReceipt = ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '2')));
    $historical = array_replace(opening(Fixture::ROOM), ['effectiveAt' => Fixture::EARLIER]);
    denied($f, 'POST', '/openings/declare', $historical, 409, 'REFERENCE_IN_USE');

    $issue = ['purpose' => 'distribution', 'lines' => [line(Fixture::PLAIN, '2') + ['from' => uid(Fixture::ROOM), 'condition' => 'fit']]];
    $issued = ok(request('POST', '/issues', $issue));
    expect(holdings(['placeId' => uid(Fixture::ROOM)]))->toBe([]);
    denied($f, 'POST', '/openings/declare', $historical, 409, 'REFERENCE_IN_USE');

    reverse($issued['eventId']);
    denied($f, 'POST', '/openings/declare', $historical, 409, 'REFERENCE_IN_USE');
    $inverted = reverse($laterReceipt['eventId']);
    expect($inverted['originalId'])->toBe($laterReceipt['eventId']);
    expect(array_column($f->legs($inverted['eventId']), 'qty'))->toBe(['-2']);
    $afterCompensation = ok(request('POST', '/openings/declare', $historical));
    expect($afterCompensation['effectiveAt'])->toBe(Fixture::EARLIER);
    expect(array_column(holdings(['placeId' => uid(Fixture::ROOM)]), 'qty'))->toBe(['1']);

    $path = '/events/'.$afterCompensation['eventId'].'/corrections';
    $input = ['mode' => 'reverse', 'reason' => 'M2 fixture reversal'];
    denied($f, 'POST', $path, $input, 403, 'FORBIDDEN', actor: Fixture::OTHER_ADMIN);
    $undo = reverse($afterCompensation['eventId']);
    expect([$undo['kind'], $undo['originalId'], $undo['placeIds']])
        ->toBe(['reverse', $afterCompensation['eventId'], [uid(Fixture::ROOM)]]);
    expect(array_column($f->legs($undo['eventId']), 'qty'))->toBe(['-1']);
    denied($f, 'POST', $path, $input, 409, 'ALREADY_COMPENSATED');
    expect(holdings(['placeId' => uid(Fixture::ROOM)]))->toBe([]);
});

test('OPN-01 preserves mixed lot allocations and denies an incomplete trace without changing state', function (): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['open_stock']);
    ok(request('POST', '/lots', lot(310, '2026-10-10', '2026-10-10')));
    ok(request('POST', '/lots', lot(311, '2026-11-01', '2026-11-30', 'month')));
    $input = opening(Fixture::SHELF, Fixture::LOT, '5', [allocation('2', 310), allocation('3', 311)]);
    $invalid = array_replace($input, ['allocations' => [allocation('2', 310)]]);
    $before = $f->snapshot();
    $result = request('POST', '/openings/declare', $invalid);
    expect([$result[0], $result[1]['error']['code']])->toBe([422, 'ALLOCATION_MISMATCH']);
    expect($f->snapshot())->toBe($before);
    $event = ok(request('POST', '/openings/declare', $input));
    $parts = $f->sql('SELECT lot_id, lot_revision, trim_scale(qty)::text AS qty FROM allocation WHERE event_id = ? ORDER BY allocation_no',
        [$event['eventId']]);
    expect($parts)->toBe([
        ['lot_id' => uid(310), 'lot_revision' => 1, 'qty' => '2'],
        ['lot_id' => uid(311), 'lot_revision' => 1, 'qty' => '3'],
    ]);
    expect(array_column($f->legs($event['eventId']), 'qty'))->toBe(['2', '3']);
    expect(array_column(holdings(['placeId' => uid(Fixture::ROOM)]), 'expiry'))->toBe(['expired', 'valid']);
});

test('OPN-01 admits a never-stocked serial once without reviving a serial with disqualifying custody', function (): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['open_stock']);
    $serial = ['id' => uid(312), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'M2-OPENING-TAG', 'manufacturerSerial' => null];
    ok(request('POST', '/units/tracked', $serial));
    $serialAlloc = [allocation('1', unit: 312)];
    $event = ok(request('POST', '/openings/declare', opening(Fixture::ROOM, Fixture::SERIAL, '1', $serialAlloc)));
    expect(array_column($f->legs($event['eventId']), 'unit'))->toBe([uid(312)]);
    $loss = ok(request('POST', '/issues', ['purpose' => 'loss', 'lines' => [
        line(Fixture::SERIAL, '1', $serialAlloc) + ['from' => uid(Fixture::ROOM), 'condition' => 'fit'],
    ]]));
    $before = $f->snapshot();
    $response = request('POST', '/openings/declare', opening(Fixture::OTHER_ROOM, Fixture::SERIAL, '1', $serialAlloc));
    expect([$response[0], $response[1]['error']['code']])->toBe([409, 'DEPENDENCY']);
    expect($f->snapshot())->toBe($before);
    expect($f->sql('SELECT from_event_id,to_event_id FROM serial_presence WHERE tracked_unit_id = ?', [uid(312)]))
        ->toBe([['from_event_id' => (int) $event['eventId'], 'to_event_id' => (int) $loss['eventId']]]);
});
