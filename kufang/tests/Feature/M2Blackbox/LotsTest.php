<?php

namespace Tests\Feature\M2Blackbox;

require_once __DIR__.'/Requests.php';

test('BAT-01 and BAT-03 keep immutable receipt evidence while three cutoff views use the latest lot revision', function (): void {
    $f = new Fixture;
    $f->reset();
    $dated = ok(request('POST', '/lots', lot(320, '2026-10-14', '2026-10-14')));
    $undated = ok(request('POST', '/lots', lot(321, null, null, 'unknown')));
    expect([$dated['manufacturedOn'], $dated['version'], $undated['precision']])->toBe([null, 1, 'unknown']);

    $at = '2026-10-15T00:00:00-04:00';
    $utc = '2026-10-15T04:00:00.000000Z';
    $posted = ok(request('POST', '/receipts', [
        'effectiveAt' => $at,
        'lines' => receipt(Fixture::ROOM, Fixture::LOT, '5', [allocation('2', 320), allocation('3', 321)])['lines'],
    ]));
    expect([$posted['effectiveAt'], $posted['businessDate'], $posted['expiredLotIds']])->toBe([$utc, '2026-10-15', [uid(320)]]);
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, Fixture::LOT, '13', [allocation('13', 320)]) + ['effectiveAt' => $at]));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '7', [allocation('7', 320)]) + [
        'effectiveAt' => '2026-10-15T04:00:00.000001Z',
    ]));

    $before = $f->snapshot();
    $path = '/lots/'.uid(320);
    $amend = ['expectedVersion' => 1, 'precision' => 'range', 'manufacturedOn' => null,
        'first' => '2026-10-14', 'last' => '2026-10-15', 'sourceNote' => 'M2 fixture label rechecked'];
    denied($f, 'PUT', $path, array_replace($amend, ['last' => '2026-02-30']), 422, 'INVALID_FIELD', '/last');
    $corrected = ok(request('PUT', $path, $amend), 200);
    expect([$corrected['id'], $corrected['version'], $corrected['last']])->toBe([uid(320), 2, '2026-10-15']);
    $after = $f->snapshot();
    foreach (['event', 'event_line', 'event_place', 'allocation', 'stock_delta', 'holding', 'outbox'] as $table) {
        expect($after[$table])->toBe($before[$table]);
    }
    denied($f, 'PUT', $path, $amend, 409, 'STALE_VERSION');
    expect($f->sql('SELECT revision,expiry_first::text,expiry_last::text FROM lot_revision WHERE lot_id = ? ORDER BY revision', [uid(320)]))
        ->toBe([
            ['revision' => 1, 'expiry_first' => '2026-10-14', 'expiry_last' => '2026-10-14'],
            ['revision' => 2, 'expiry_first' => '2026-10-14', 'expiry_last' => '2026-10-15'],
        ]);

    $place = ['placeId' => uid(Fixture::ROOM), 'asOf' => $utc];
    $catalog = ['itemId' => uid(Fixture::LOT), 'asOf' => $at];
    $byPlace = holdings($place, Fixture::WEST);
    expect(array_column($byPlace, 'lotId'))->toBe([uid(320), uid(321)]);
    expect(array_column($byPlace, 'qty'))->toBe(['2', '3']);
    expect(array_column($byPlace, 'expiry'))->toBe(['uncertain', 'unknown']);
    expect(holdings($catalog, Fixture::WEST))->toEqual($byPlace);
    expect(holdings($catalog + ['expiry' => 'uncertain'], Fixture::WEST))->toEqual([$byPlace[0]]);
    expect(holdings($catalog + ['expiry' => 'unknown'], Fixture::WEST))->toEqual([$byPlace[1]]);
    expect(holdings(array_replace($place, ['asOf' => '2026-10-15T03:59:59.999999Z']), Fixture::WEST))->toBe([]);
    $balance = ok(request('GET', '/balances?'.http_build_query($place + ['itemId' => uid(Fixture::LOT)]), actor: Fixture::WEST), 200);
    expect($balance['onHand'])->toBe('5');
    denied($f, 'GET', '/holdings?placeId='.uid(Fixture::OTHER_ROOM), null, 404, 'NOT_FOUND', actor: Fixture::WEST);

    $inverse = reverse($posted['eventId']);
    expect($inverse['originalId'])->toBe($posted['eventId']);
    $allocationsSql = 'SELECT lot_id, lot_revision, trim_scale(qty)::text AS qty FROM allocation WHERE event_id = ? ORDER BY allocation_no';
    $expected = [
        ['lot_id' => uid(320), 'lot_revision' => 1, 'qty' => '2'],
        ['lot_id' => uid(321), 'lot_revision' => 1, 'qty' => '3'],
    ];
    expect($f->sql($allocationsSql, [$posted['eventId']]))->toBe($expected);
    expect($f->sql($allocationsSql, [$inverse['eventId']]))->toBe($expected);
    expect(array_column($f->legs($inverse['eventId']), 'qty'))->toBe(['-2', '-3']);
    expect(array_column(holdings(['placeId' => uid(Fixture::ROOM)]), 'qty'))->toBe(['7']);
});

test('BAT-02 groups complete date evidence, splits one reopened line, and preserves the selected lot', function (): void {
    $f = new Fixture;
    $f->reset();
    ok(request('POST', '/lots', lot(325, null, null, 'unknown')));
    $line = fn (string $qty, ?int $lotId = null): array => line(Fixture::LOT, $qty, [allocation($qty, $lotId)]) + ['to' => uid(Fixture::ROOM)];
    $input = ['lines' => [$line('2'), $line('3'), $line('4', 325), $line('1')]];
    $id = uid(326);
    $draft = ok(request('POST', '/drafts', ['id' => $id, 'kind' => 'receipt', 'input' => $input]));
    $evidence = ['manufacturedOn' => null, 'precision' => 'month', 'first' => '2026-11-01', 'last' => '2026-11-30',
        'sourceNote' => 'M2 fixture label'];
    $generate = fn (int $index, array $evidence): array => ['lineIndex' => $index, 'allocationIndex' => 0] + $evidence;
    $path = '/drafts/'.$id.'/receipt-lots';
    $body = ['expectedVersion' => $draft['version'], 'input' => $input,
        'newLots' => [$generate(1, $evidence), $generate(0, $evidence),
            $generate(3, array_replace($evidence, ['sourceNote' => 'M2 fixture other source']))]];
    $headers = key(327);
    $saved = ok(request('POST', $path, $body, headers: $headers), 200);
    $ids = static fn (array $draft): array => array_map(
        static fn (array $line): string => $line['allocations'][0]['lotId'], $draft['input']['lines']);
    [$shared, $alsoShared, $selected, $differentSource] = $ids($saved);
    expect($shared)->toBe($alsoShared);
    expect($selected)->toBe(uid(325));
    expect(array_unique([$shared, $selected, $differentSource]))->toHaveCount(3);
    expect($saved['version'])->toBe($draft['version'] + 1);
    expect($f->sql('SELECT count(*) AS count FROM lot'))->toBe([['count' => 3]]);
    expect($f->sql('SELECT * FROM stock_delta'))->toBe([]);

    $replay = request('POST', $path, $body, headers: $headers);
    expect(ok($replay, 200))->toEqual($saved);
    expect(array_map(strtolower(...), $replay[2]))->toContain('idempotency-replayed: true');
    $reopened = ok(request('GET', '/drafts/'.$id), 200);
    expect($ids($reopened))->toBe([$shared, $shared, uid(325), $differentSource]);
    [$status, $json] = \sendRaw('GET', '/drafts/'.$id, actor: Fixture::ADMIN, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(200);
    $props = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['props'];
    expect($props)->toHaveKey('generatedLotGroups');
    expect($props['generatedLotGroups'])->not->toBeEmpty();

    $edit = $reopened['input'];
    $edit['lines'][1]['allocations'][0]['lotId'] = null;
    $next = ['expectedVersion' => $reopened['version'], 'input' => $edit, 'newLots' => [
        $generate(1, array_replace($evidence, ['first' => '2026-12-01', 'last' => '2026-12-31'])),
    ]];
    $split = ok(request('POST', $path, $next), 200);
    [$first, $changed, $stillSelected, $stillOther] = $ids($split);
    expect([$first, $stillSelected, $stillOther])->toBe([$shared, uid(325), $differentSource]);
    expect(array_unique([$first, $changed, $stillSelected, $stillOther]))->toHaveCount(4);
    expect($f->sql('SELECT expiry_last::text AS expiry FROM lot_revision WHERE lot_id = ?', [$changed]))
        ->toBe([['expiry' => '2026-12-31']]);
    expect($f->sql('SELECT expiry_last::text AS expiry FROM lot_revision WHERE lot_id = ?', [$shared]))
        ->toBe([['expiry' => '2026-11-30']]);
    denied($f, 'POST', $path, $next, 409, 'STALE_VERSION');

    $event = ok(request('POST', '/drafts/'.$id.'/confirm', ['expectedVersion' => $split['version']]));
    expect(array_column($f->legs($event['eventId']), 'lot'))->toBe([$first, $changed, $stillSelected, $stillOther]);
    expect(array_column($f->legs($event['eventId']), 'qty'))->toBe(['2', '3', '4', '1']);
});

test('BAT-02 rolls back all generated groups when the last entry or catalog authority fails', function (): void {
    $f = new Fixture;
    $f->reset();
    $id = uid(329);
    $lotLine = receipt(Fixture::ROOM, Fixture::LOT)['lines'][0];
    $plainLine = receipt(Fixture::ROOM)['lines'][0];
    $input = ['lines' => [$lotLine, $plainLine]];
    $draft = ok(request('POST', '/drafts', ['id' => $id, 'kind' => 'receipt', 'input' => $input], Fixture::WEST));
    $evidence = ['allocationIndex' => 0, 'manufacturedOn' => null, 'precision' => 'day',
        'first' => '2026-11-01', 'last' => '2026-11-01', 'sourceNote' => null];
    $path = '/drafts/'.$id.'/receipt-lots';
    $body = ['expectedVersion' => $draft['version'], 'input' => $input,
        'newLots' => [['lineIndex' => 0] + $evidence, ['lineIndex' => 1] + $evidence]];
    $headers = key(330);
    denied($f, 'POST', $path, $body, 404, 'NOT_FOUND', actor: Fixture::ADMIN, headers: $headers);
    denied($f, 'POST', $path, $body, 403, 'FORBIDDEN', actor: Fixture::WEST, headers: $headers);
    $f->grant(Fixture::WEST, ['catalog_write']);
    $before = $f->snapshot();
    $result = request('POST', $path, $body, Fixture::WEST, $headers);
    expect([$result[0], $result[1]['error']['code']])->toBe([422, 'ALLOCATION_MISMATCH']);
    expect($f->snapshot())->toBe($before);
    array_pop($body['newLots']);
    $saved = ok(request('POST', $path, $body, Fixture::WEST, $headers), 200);
    expect($saved['version'])->toBe($draft['version'] + 1);
    expect($f->sql('SELECT count(*) AS count FROM lot'))->toBe([['count' => 1]]);
});

test('BAT-04 FEFO ties are deterministic, valid alternates post, and expired confirmation wins over stock', function (): void {
    $f = new Fixture;
    $f->reset();
    foreach ([331 => '2026-10-14', 332 => '2026-10-16', 333 => '2026-10-16', 334 => '2026-10-17', 335 => null] as $id => $date) {
        ok(request('POST', '/lots', lot($id, $date, $date, $date === null ? 'unknown' : 'day')));
    }
    $post = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '10', [
        allocation('4', 331), allocation('1', 333), allocation('2', 332), allocation('2', 334), allocation('1', 335),
    ])));
    expect($post['expiredLotIds'])->toBe([uid(331)]);
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, Fixture::LOT, '9', [allocation('9', 332)])));
    $fefo = ok(request('GET', '/fefo?itemId='.uid(Fixture::LOT).'&placeId='.uid(Fixture::WEST_TEMPLE), actor: Fixture::WEST), 200)['rows'];
    expect(array_column($fefo, 'lotId'))->toBe([uid(332), uid(333), uid(334), uid(335)]);
    expect(array_column($fefo, 'qty'))->toBe(['2', '1', '2', '1']);
    expect(array_unique(array_column($fefo, 'placeId')))->toBe([uid(Fixture::ROOM)]);

    $issue = fn (int $lotId, string $qty, string $purpose = 'distribution'): array => [
        'purpose' => $purpose, 'lines' => [line(Fixture::LOT, $qty, [allocation($qty, $lotId)]) + [
            'from' => uid(Fixture::ROOM), 'condition' => 'fit',
        ]],
    ];
    $alternate = ok(request('POST', '/issues', $issue(334, '1')));
    expect(array_column($f->legs($alternate['eventId']), 'lot'))->toBe([uid(334)]);
    $tooMuch = $issue(331, '5');
    $headers = key(336);
    denied($f, 'POST', '/issues', $tooMuch, 409, 'EXPIRED_CONFIRMATION_REQUIRED', '/lines/0/confirmExpired', headers: $headers);
    $tooMuch['lines'][0]['confirmExpired'] = true;
    denied($f, 'POST', '/issues', $tooMuch, 409, 'INSUFFICIENT_STOCK', '/lines/0', headers: $headers);
    $disposal = ok(request('POST', '/issues', $issue(331, '1', 'dispose')));
    expect(array_column($f->legs($disposal['eventId']), 'qty'))->toBe(['-1']);
    $confirmed = $issue(331, '1');
    $confirmed['lines'][0]['confirmExpired'] = true;
    $distribution = ok(request('POST', '/issues', $confirmed, headers: $headers));
    expect(array_column($f->legs($distribution['eventId']), 'qty'))->toBe(['-1']);

    $transfer = ok(request('POST', '/transfers', ['lines' => [
        line(Fixture::LOT, '1', [allocation('1', 331)]) + [
            'from' => uid(Fixture::ROOM), 'to' => uid(Fixture::SHELF), 'condition' => 'fit',
        ],
    ]]));
    expect(array_column($f->legs($transfer['eventId']), 'qty'))->toBe(['-1', '1']);
    $checkout = ok(request('POST', '/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
        line(Fixture::LOT, '1', [allocation('1', 331)]) + ['from' => uid(Fixture::ROOM), 'loanAllocationIds' => [uid(337)]],
    ]]));
    expect($checkout['loanAllocationIds'])->toBe([uid(337)]);
    expect(array_column(holdings(['lotId' => uid(331)]), 'placeId'))->toBe([uid(Fixture::SHELF)]);
    expect(array_column(holdings(['lotId' => uid(331)]), 'qty'))->toBe(['1']);
});
