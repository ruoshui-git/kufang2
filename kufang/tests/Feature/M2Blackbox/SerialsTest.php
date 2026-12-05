<?php

namespace Tests\Feature\M2Blackbox;

use Symfony\Component\Process\Process;

require_once __DIR__.'/Requests.php';

/** @return array{id:string,itemId:string,assetTag:string,manufacturerSerial:?string} */
function serial(int $id, string $tag, ?string $manufacturer = null): array
{
    return ['id' => uid($id), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => $tag, 'manufacturerSerial' => $manufacturer];
}

test('SER-01 accepts entered, scanned and generated asset-tag strings and moves only the selected units', function (): void {
    $f = new Fixture;
    $f->reset();
    // The frozen registration wire accepts a concrete tag regardless of how the editor obtained it.
    $entered = serial(350, 'M2-ENTERED', 'M2-FACTORY');
    $scanned = serial(351, '012345678905', 'M2-FACTORY');
    $generated = serial(352, 'M2-GENERATED-'.strtoupper(bin2hex(random_bytes(6))));
    foreach ([$entered, $scanned, $generated] as $unit) {
        expect(ok(request('POST', '/units/tracked', $unit)))->toEqual($unit);
    }
    denied($f, 'POST', '/units/tracked', serial(353, $entered['assetTag']), 409, 'IDENTITY_CONFLICT');
    denied($f, 'GET', '/scan?code=M2-FACTORY', null, 409, 'IDENTITY_CONFLICT');

    $trace = [allocation('1', unit: 351), allocation('1', unit: 350)];
    $stock = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '2', $trace)));
    ok(request('POST', '/receipts', receipt(Fixture::SHELF, Fixture::SERIAL, '1', [allocation('1', unit: 352)])));
    expect(array_column($f->legs($stock['eventId']), 'unit'))->toBe([uid(351), uid(350)]);

    $fromTo = ['from' => uid(Fixture::ROOM), 'to' => uid(Fixture::OTHER_ROOM), 'condition' => 'fit'];
    denied($f, 'POST', '/transfers', ['lines' => [line(Fixture::SERIAL, '2', [$trace[0]]) + $fromTo]],
        422, 'ALLOCATION_MISMATCH', '/lines/0/allocations');
    $wrong = ['lines' => [line(Fixture::SERIAL, '2', [$trace[0], allocation('1', unit: 352)]) + $fromTo]];
    denied($f, 'POST', '/transfers', $wrong, 409, 'INSUFFICIENT_STOCK', '/lines/0');

    $moved = ok(request('POST', '/transfers', ['lines' => [line(Fixture::SERIAL, '2', $trace) + $fromTo]]));
    $legs = $f->legs($moved['eventId']);
    expect(array_column($legs, 'unit'))->toBe([uid(351), uid(351), uid(350), uid(350)]);
    expect(array_column($legs, 'qty'))->toBe(['-1', '1', '-1', '1']);
    expect(array_column(holdings(['placeId' => uid(Fixture::OTHER_ROOM)]), 'unitId'))->toBe([uid(350), uid(351)]);
    expect(array_column(holdings(['placeId' => uid(Fixture::ROOM)]), 'unitId'))->toBe([uid(352)]);
});

test('SER-01 metadata changes keep the asset tag and custody while only candidates resolve its historical serial', function (): void {
    $f = new Fixture;
    $f->reset();
    $wire = serial(354, 'M2-STABLE-TAG', 'M2-OLD-SERIAL');
    ok(request('POST', '/units/tracked', $wire));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 354)])));
    $path = '/units/tracked/'.uid(354);
    $beforeUnit = ok(request('GET', $path), 200);
    $before = $f->snapshot();
    $edit = ['expectedVersion' => $beforeUnit['version'], 'manufacturerSerial' => 'M2-NEW-SERIAL'];
    $changed = ok(request('PUT', $path, $edit), 200);
    expect([$changed['id'], $changed['itemId'], $changed['assetTag'], $changed['manufacturerSerial']])
        ->toBe([$wire['id'], $wire['itemId'], $wire['assetTag'], 'M2-NEW-SERIAL']);
    expect($changed['version'])->toBe($beforeUnit['version'] + 1);
    $after = $f->snapshot();
    foreach (['serial_presence', 'holding', 'event', 'event_place', 'event_line', 'allocation', 'stock_delta', 'outbox'] as $table) {
        expect($after[$table])->toBe($before[$table]);
    }
    denied($f, 'PUT', $path, $edit, 409, 'STALE_VERSION');

    $canonical = ['type' => 'unit', 'id' => $wire['id'], 'itemId' => $wire['itemId']];
    expect(ok(request('GET', '/scan?code=M2-NEW-SERIAL'), 200))->toEqual($canonical);
    expect(ok(request('GET', '/scan?code=M2-STABLE-TAG'), 200))->toEqual($canonical);
    error(request('GET', '/scan?code=M2-OLD-SERIAL'), 404, 'NOT_FOUND');
    $match = ok(request('GET', '/scan/candidates?code=M2-OLD-SERIAL'), 200)['matches'];
    expect($match)->toHaveCount(1);
    expect(array_intersect_key($match[0], $canonical))->toEqual($canonical);
    error(request('GET', '/scan/candidates?code=m2-old-serial'), 404, 'NOT_FOUND');
    $physical = ok(request('GET', $path), 200);
    expect([$physical['state'], $physical['placeId']])->toBe(['physical', uid(Fixture::ROOM)]);
    $itemCode = 'M2-ITEM-'.Fixture::PLAIN;
    ok(request('PUT', $path, ['expectedVersion' => $changed['version'], 'manufacturerSerial' => $itemCode]), 200);
    error(request('GET', '/scan?code='.$itemCode), 409, 'IDENTITY_CONFLICT');
    $choices = ok(request('GET', '/scan/candidates?code='.$itemCode), 200)['matches'];
    expect(array_column($choices, 'id'))->toBe([uid(Fixture::PLAIN), $wire['id']]);
});

test('SER-02 tracked-unit browse matches exact identifiers and paginates visible custody only', function (): void {
    $f = new Fixture;
    $f->reset();
    $visible = serial(364, 'M2-LOOKUP-TAG', 'M2-LOOKUP-OLD');
    $hidden = serial(363, 'M2-HIDDEN-TAG', 'M2-LOOKUP-OLD');
    $other = serial(365, 'M2-OTHER-TAG');
    foreach ([$visible, $hidden, $other] as $unit) {
        ok(request('POST', '/units/tracked', $unit));
    }
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 363)])));
    $path = '/units/tracked';
    $detailPath = $path.'/'.$visible['id'];
    $detail = ok(request('GET', $detailPath), 200);
    ok(request('PUT', $detailPath, ['expectedVersion' => $detail['version'], 'manufacturerSerial' => 'M2-LOOKUP-NEW']), 200);

    foreach (['M2-LOOKUP-TAG', 'M2-LOOKUP-NEW', 'M2-LOOKUP-OLD'] as $identifier) {
        $matches = ok(request('GET', $path.'?q='.$identifier, actor: Fixture::WEST), 200);
        expect(array_column($matches['rows'], 'id'))->toBe([$visible['id']]);
    }
    foreach (['m2-lookup-old', 'M2-LOOKUP', 'M2-HIDDEN-TAG'] as $identifier) {
        $matches = ok(request('GET', $path.'?q='.$identifier, actor: Fixture::WEST), 200);
        expect($matches)->toBe(['rows' => [], 'nextCursor' => null]);
    }

    $browse = ok(request('GET', $path, actor: Fixture::WEST), 200);
    expect(array_column($browse['rows'], 'id'))->toEqualCanonicalizing([$visible['id'], $other['id']]);
    $filter = ['itemId' => $visible['itemId'], 'limit' => 1];
    $first = ok(request('GET', $path.'?'.http_build_query($filter), actor: Fixture::WEST), 200);
    expect($first['rows'])->toHaveCount(1);
    expect($first['nextCursor'])->toBeString();
    $second = ok(request('GET', $path.'?'.http_build_query($filter + ['cursor' => $first['nextCursor']]), actor: Fixture::WEST), 200);
    expect(array_column([...$first['rows'], ...$second['rows']], 'id'))
        ->toEqualCanonicalizing([$visible['id'], $other['id']]);
    expect($second['nextCursor'])->toBeNull();
    error(request('GET', $path.'?itemId='.uid(366), actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('GET', $path.'?itemId='.$visible['itemId'], actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
});

test('SER-02 shows each custody state and withholds a transfer that crosses the reader scope', function (): void {
    $f = new Fixture;
    $f->reset();
    $unit = serial(355, 'M2-CUSTODY-TAG');
    $id = $unit['id'];
    $trace = [allocation('1', unit: 355)];
    $path = '/units/tracked/'.$id;
    ok(request('POST', '/units/tracked', $unit));
    $state = static function (string $state, ?int $place) use ($path): void {
        $detail = ok(request('GET', $path, actor: Fixture::WEST), 200);
        expect([$detail['state'], $detail['placeId']])->toBe([$state, $place === null ? null : uid($place)]);
    };
    $history = static fn (): array => array_column(ok(request('GET', $path.'/history', actor: Fixture::WEST), 200)['rows'], 'eventId');
    $state('never_stocked', null);
    expect($history())->toBe([]);
    $hidden = ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, Fixture::SERIAL, '1', $trace)));
    foreach ([$path, $path.'/history', '/scan?code=M2-CUSTODY-TAG', '/holdings?unitId='.$id] as $route) {
        error(request('GET', $route, actor: Fixture::WEST), 404, 'NOT_FOUND');
    }
    $arrival = ok(request('POST', '/transfers', ['lines' => [line(Fixture::SERIAL, '1', $trace) + [
        'from' => uid(Fixture::OTHER_ROOM), 'to' => uid(Fixture::ROOM), 'condition' => 'fit',
    ]]]));
    $state('physical', Fixture::ROOM);
    expect($history())->toBe([]);
    error(request('GET', '/events/'.$arrival['eventId'], actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('GET', '/events/'.$hidden['eventId'], actor: Fixture::WEST), 404, 'NOT_FOUND');

    $loanId = uid(356);
    $checkout = ok(request('POST', '/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
        line(Fixture::SERIAL, '1', $trace) + ['from' => uid(Fixture::ROOM), 'loanAllocationIds' => [$loanId]],
    ]]));
    $state('on_loan', Fixture::ROOM);
    expect($history())->toBe([$checkout['eventId']]);
    expect(holdings(['unitId' => $id], Fixture::WEST))->toBe([]);
    $returned = ok(request('POST', '/settlements', ['lines' => [
        ['loanAllocationId' => $loanId, 'memberId' => uid(Fixture::MEMBER), 'qty' => '1', 'lotId' => null,
            'unitId' => $id, 'outcome' => 'damaged', 'to' => uid(Fixture::ROOM)],
    ]]));
    $state('physical', Fixture::ROOM);
    expect(array_column(holdings(['unitId' => $id], Fixture::WEST), 'condition'))->toBe(['damaged']);
    $deltaId = $f->sql('SELECT id FROM stock_delta WHERE event_id = ?', [$returned['eventId']])[0]['id'];
    $loss = ok(request('POST', '/issues', ['purpose' => 'loss', 'lines' => [
        line(Fixture::SERIAL, '1', [$trace[0] + ['damageFrom' => [['deltaId' => (string) $deltaId, 'qty' => '1']]]]) + [
            'from' => uid(Fixture::ROOM), 'condition' => 'damaged',
        ],
    ]]));
    $state('terminal', Fixture::ROOM);
    expect($history())->toBe([$checkout['eventId'], $returned['eventId'], $loss['eventId']]);
    expect($f->sql('SELECT from_event_id, to_event_id FROM serial_presence WHERE tracked_unit_id = ? ORDER BY from_event_id', [$id]))
        ->toBe([
            ['from_event_id' => (int) $hidden['eventId'], 'to_event_id' => (int) $arrival['eventId']],
            ['from_event_id' => (int) $arrival['eventId'], 'to_event_id' => (int) $checkout['eventId']],
            ['from_event_id' => (int) $checkout['eventId'], 'to_event_id' => (int) $returned['eventId']],
            ['from_event_id' => (int) $returned['eventId'], 'to_event_id' => (int) $loss['eventId']],
        ]);
    error(request('GET', $path, actor: Fixture::EAST), 404, 'NOT_FOUND');
    error(request('GET', $path.'/history', actor: Fixture::EAST), 404, 'NOT_FOUND');
});

test('SER-02 report export includes the unit column and replay rechecks current custody before key conflict', function (): void {
    $f = new Fixture;
    $f->reset();
    foreach ([358, 359] as $id) {
        ok(request('POST', '/units/tracked', serial($id, 'M2-REPORT-TAG-'.$id)));
    }
    $posted = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '2', [
        allocation('1', unit: 358), allocation('1', unit: 359),
    ])));
    $unitId = uid(358);
    $query = ['placeId' => uid(Fixture::ROOM), 'unitId' => $unitId];
    $headers = key(360);
    $report = ok(request('POST', '/reports', ['filters' => $query], Fixture::WEST, $headers), 202);
    $jobs = $f->sql('SELECT id FROM outbox WHERE report_id = ?', [$report['id']]);
    expect($jobs)->toHaveCount(1);
    $job = (string) $jobs[0]['id'];
    $worker = new Process(\workerCommand($job), env: \workerEnvironment());
    expect($worker->run())->toBe(0, $worker->getErrorOutput());
    $ready = ok(request('GET', '/reports/'.$report['id'], actor: Fixture::WEST), 200);
    expect([$ready['status'], $ready['manifest']['query']['unitId'], $ready['manifest']['rowCount']])->toBe(['ready', $unitId, '1']);
    [$status, $csv] = \sendRaw('GET', '/api/v1/attachments/'.$ready['attachmentId'].'/original', actor: Fixture::WEST);
    expect($status)->toBe(200);
    $rows = explode("\n", $csv);
    expect($rows)->toHaveCount(3);
    expect($rows[0])->toBe('"placeId","itemId","lotId","unitId","condition","qty","baseUnit","itemCode","itemName","expiry"');
    expect(str_getcsv($rows[1], escape: ''))->toBe([
        uid(Fixture::ROOM), uid(Fixture::SERIAL), '', $unitId, 'fit', '1', 'm2ea', 'M2-ITEM-232', 'M2 item 232', 'none',
    ]);
    expect(hash('sha256', $csv))->toBe($ready['manifest']['digest']);

    ok(request('POST', '/transfers', ['lines' => [line(Fixture::SERIAL, '1', [allocation('1', unit: 358)]) + [
        'from' => uid(Fixture::ROOM), 'to' => uid(Fixture::OTHER_ROOM), 'condition' => 'fit',
    ]]], headers: ['X-P3A-Clock' => Fixture::LATER]));
    expect($f->sql('SELECT trim_scale(qty)::text AS qty FROM holding WHERE place_id = ? AND tracked_unit_id = ?',
        [uid(Fixture::ROOM), $unitId]))->toBe([['qty' => '0']]);
    expect(array_column(holdings(['placeId' => uid(Fixture::ROOM), 'asOf' => $posted['effectiveAt']], Fixture::WEST), 'unitId'))
        ->toBe([uid(359)]);
    denied($f, 'POST', '/reports', ['filters' => $query], 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);
    denied($f, 'POST', '/reports', ['filters' => array_diff_key($query, ['unitId' => true])], 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);
});
