<?php

namespace Tests\Feature\M5Blackbox;

use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Intake.php';

test('OPN-03 INTK-05/08 whole room targets replace omitted keys, preserve native evidence and share an apply instant', function (): void {
    $f = new Intake;
    $prior = $f->nativeOpening(room(Intake::ROOM, [target(Intake::ROOM, '4'), target(Intake::SHELF, '9')]));
    $other = $f->nativeOpening(room(Intake::OMITTED, [target(Intake::OMITTED, '8')]));
    $before = $f->basis([Intake::ROOM, Intake::SECOND]);
    sameValue($before['rooms'], [
        ['roomId' => uid(Intake::ROOM), 'revision' => 1, 'phase' => 'commissioning',
            'openingEventId' => $prior['eventId'], 'targets' => [target(Intake::ROOM, '4'), target(Intake::SHELF, '9')]],
        ['roomId' => uid(Intake::SECOND), 'revision' => 0, 'phase' => 'commissioning', 'openingEventId' => null, 'targets' => []],
    ]);

    $plan = plan(600, [
        room(Intake::SECOND),
        room(Intake::ROOM, [target(Intake::OTHER_SHELF, '-0.000'), target(Intake::SHELF, '2.000')], 1, $prior['eventId']),
    ], [change(Intake::ITEM)]);
    $normalized = $plan;
    $normalized['rooms'] = array_reverse($plan['rooms']);
    $normalized['rooms'][0]['targets'] = [target(Intake::SHELF, '2'), target(Intake::OTHER_SHELF, '0')];

    $preview = $f->preview($plan);
    expect($preview['findings'])->toBe([]);
    expect($preview['reviewDigest'])->toBe($f->preview($normalized)['reviewDigest']);
    sameValue($preview['rooms'], [
        ['roomId' => uid(Intake::ROOM), 'revision' => 1, 'previousOpeningEventId' => $prior['eventId'],
            'beforeDigest' => digest($before['rooms'][0]['targets']), 'targetDigest' => digest([target(Intake::SHELF, '2')]), 'outcome' => 'replace'],
        ['roomId' => uid(Intake::SECOND), 'revision' => 0, 'previousOpeningEventId' => null,
            'beforeDigest' => digest([]), 'targetDigest' => digest([]), 'outcome' => 'replace'],
    ]);

    $result = accept($f->call('POST', '/apply', attested($plan, $preview['reviewDigest']), 700,
        headers: ['X-P3A-Clock' => Intake::LATER]));
    expect($result['reviewDigest'])->toBe($preview['reviewDigest']);
    expect(array_column($result['rooms'], 'reviewedOpeningAt'))->toBe([Intake::CLOCK, Intake::SOURCE_TIME]);
    expect(array_column($result['rooms'], 'effectiveAt'))->toBe([Intake::LATER, Intake::LATER]);
    expect(array_column($result['rooms'], 'revision'))->toBe([2, 1]);
    expect(array_column($result['rooms'], 'outcome'))->toBe(['replace', 'replace']);
    expect(array_column($result['rooms'], 'beforeDigest'))->toBe(array_column($preview['rooms'], 'beforeDigest'));
    expect(array_column($result['rooms'], 'targetDigest'))->toBe(array_column($preview['rooms'], 'targetDigest'));
    [$a, $b] = array_column($result['rooms'], 'eventId');
    expect($a)->not->toBe($b);
    $f->openingHistory($a, Intake::ROOM, 1, $before['rooms'][0]['targets'], [target(Intake::SHELF, '2')],
        [Intake::ROOM, Intake::SHELF, Intake::OTHER_SHELF], Intake::LATER);
    $f->openingHistory($b, Intake::SECOND, 0, [], [], [Intake::SECOND], Intake::LATER);
    expect($f->native->legs($a))->toHaveCount(2);
    expect(array_column($f->native->legs($a), 'qty', 'place'))->toEqual([uid(Intake::ROOM) => '-4', uid(Intake::SHELF) => '-7']);
    expect($f->native->legs($b))->toBe([]);
    expect($f->count('event'))->toBe(4);
    $later = $f->basis([Intake::ROOM, Intake::SECOND, Intake::OMITTED], headers: ['X-P3A-Clock' => Intake::LATER]);
    expect(array_column($later['rooms'], 'openingEventId'))->toBe([$a, $b, $other['eventId']]);
    sameValue(array_column($later['rooms'], 'targets'), [[target(Intake::SHELF, '2')], [], [target(Intake::OMITTED, '8')]]);
    $f->openingHistory($prior['eventId'], Intake::ROOM, 0, [], $before['rooms'][0]['targets'],
        [Intake::ROOM, Intake::SHELF, Intake::OTHER_SHELF]);
});

test('OPN-03 INTK-08 empty, unchanged, emptied and reopened replacements retain the reviewed source date', function (): void {
    $f = new Intake;
    $rows = [target(Intake::SECOND, '5')];
    $previous = null;
    $before = [];
    foreach ([[], $rows, $rows, [], $rows] as $revision => $target) {
        $clock = sprintf('2026-10-15T16:00:%02d.000000Z', $revision);
        $headers = ['X-P3A-Clock' => $clock];
        $plan = plan(601 + $revision, [room(Intake::SECOND, $target, $revision, $previous)], [change(Intake::ITEM)],
            sourceTime: $revision === 0 ? Intake::SOURCE_TIME : '2026-10-14T12:00:00.000000Z');
        $posted = accept($f->call('POST', '/apply', $f->approved($plan, headers: $headers), 710 + $revision, headers: $headers))['rooms'][0];
        expect($posted['revision'])->toBe($revision + 1);
        expect($posted['reviewedOpeningAt'])->toBe(Intake::SOURCE_TIME);
        expect($posted['effectiveAt'])->toBe($clock);
        $f->openingHistory($posted['eventId'], Intake::SECOND, $revision, $before, $target, [Intake::SECOND], $clock);
        expect(array_column($f->native->legs($posted['eventId']), 'qty'))->toBe(match ($revision) {
            0, 2 => [], 3 => ['-5'], default => ['5'],
        });
        $before = $target;
        $previous = $posted['eventId'];
    }

    $plan = plan(606, [room(Intake::SECOND, $rows, 5, $previous, 'verify')], [change(Intake::ITEM)], sourceTime: null);
    $headers = ['X-P3A-Clock' => Intake::LATER];
    $verified = accept($f->call('POST', '/apply', $f->approved($plan, headers: $headers), 715, headers: $headers))['rooms'][0];
    sameValue($verified, ['roomId' => uid(Intake::SECOND), 'revision' => 5, 'outcome' => 'unchanged', 'eventId' => null,
        'effectiveAt' => null, 'reviewedOpeningAt' => Intake::SOURCE_TIME, 'beforeDigest' => digest($rows), 'targetDigest' => digest($rows)]);
    expect($f->count('opening_revision'))->toBe(5);
    $mismatch = plan(607, [room(Intake::SECOND, [], 5, $previous, 'verify')]);
    $f->denied('/apply', $f->approved($mismatch, headers: $headers), 716, 409, 'REVIEW_REQUIRED', '/plan/rooms/0/targets',
        headers: $headers);
});

test('INTK-08 first room opening validates batch time and rejects a user-selected ledger time', function (): void {
    $f = new Intake;
    $ops = [room(Intake::SECOND)];
    $f->denied('/apply', attested(plan(608, $ops, sourceTime: null)), 717, 422, 'INVALID_FIELD', '/plan/source/approvedBatchAt');
    $f->denied('/apply', attested(plan(608, $ops, sourceTime: '2026-10-15T16:00:00.000001Z')),
        717, 422, 'INVALID_TIME', '/plan/source/approvedBatchAt');
    $plan = plan(608, $ops);
    $plan['rooms'][0]['effectiveAt'] = Intake::SOURCE_TIME;
    $f->denied('/apply', attested($plan), 717, 422, 'INVALID_FIELD', '/plan/rooms/0/effectiveAt');
    $valid = plan(608, $ops, sourceTime: Intake::CLOCK);
    $body = $f->approved($valid);
    expect($body['approval']['reviewDigest'])->toBe(digest(['schemaVersion' => 1, 'plan' => $valid]));
    $result = accept($f->call('POST', '/apply', $body, 717));
    expect($result['rooms'][0]['reviewedOpeningAt'])->toBe(Intake::CLOCK);
});

test('INTK-06 lot targets reconcile independently and damaged withdrawals consume the oldest matching arrivals', function (): void {
    $f = new Intake;
    $month = lot(270, '2026-10-01', '2026-10-31', 'month');
    $unknown = lot(271, null, null, 'unknown');
    ok(request('POST', '/lots', $month));
    ok(request('POST', '/lots', $unknown));
    $catalog = [change(Intake::LOT_ITEM), change(270, 'lot'), change(271, 'lot')];
    $ops = [
        [target(Intake::SECOND, '2', Intake::LOT_ITEM, 270, condition: 'damaged'), target(Intake::SECOND, '6', Intake::LOT_ITEM, 271)],
        [target(Intake::SECOND, '5', Intake::LOT_ITEM, 270, condition: 'damaged'), target(Intake::SECOND, '6', Intake::LOT_ITEM, 271)],
        [target(Intake::SECOND, '1', Intake::LOT_ITEM, 270, condition: 'damaged'), target(Intake::SECOND, '6', Intake::LOT_ITEM, 271)],
    ];
    $event = null;
    $before = $events = [];
    foreach ($ops as $revision => $target) {
        $plan = plan(610 + $revision, [room(Intake::SECOND, $target, $revision, $event)], $catalog);
        $event = accept($f->call('POST', '/apply', $f->approved($plan), 720 + $revision))['rooms'][0]['eventId'];
        $events[] = (int) $event;
        $f->openingHistory($event, Intake::SECOND, $revision, $before, $target, [Intake::SECOND]);
        $before = $target;
    }
    expect($f->native->legs($event))->toHaveCount(1);
    expect(array_intersect_key($f->native->legs($event)[0], array_flip(['lot', 'condition', 'qty'])))
        ->toEqual(['lot' => uid(270), 'condition' => 'damaged', 'qty' => '-4']);
    expect($f->sql('SELECT a.event_id, trim_scale(u.qty)::text AS qty FROM damage_use u
        JOIN stock_delta a ON a.id = u.arrival_id JOIN stock_delta d ON d.id = u.effect_id
        WHERE d.event_id = ? ORDER BY a.event_id', [$event]))
        ->toBe([['event_id' => $events[0], 'qty' => '2'], ['event_id' => $events[1], 'qty' => '2']]);
    expect(array_column($f->sql('SELECT lot_revision FROM allocation WHERE event_id = ?', [$event]), 'lot_revision'))->toBe([1]);
    sameValue($f->basis([Intake::SECOND])['rooms'][0]['targets'], $ops[2]);
});

test('INTK-06 exact base-unit quantities and target eligibility use native denials', function (): void {
    $f = new Intake;
    $plan = plan(614, [room(Intake::SECOND, [target(Intake::SECOND, '1.25')])], [change(Intake::ITEM)]);
    $f->denied('/apply', $f->approved($plan), 725, 422, 'UNREPRESENTABLE_QTY', '/plan/rooms/0/targets/0/qty');
    $outside = plan(614, [room(Intake::SECOND, [target(Intake::ROOM, '1')])], [change(Intake::ITEM)]);
    $f->denied('/apply', $f->approved($outside), 725, 409, 'PLACE_INELIGIBLE');
    $unknown = plan(614, [room(Intake::SECOND, [target(Intake::SECOND, '1', 269)])], [change(269)]);
    $f->denied('/apply', attested($unknown), 725, 404, 'NOT_FOUND');
    $transaction = $plan;
    $transaction['mode'] = 'transaction';
    $f->denied('/apply', attested($transaction), 725, 422, 'INVALID_FIELD', '/plan/mode');
    $valid = plan(614, [room(Intake::SECOND, [target(Intake::SECOND, '1')])], [change(Intake::ITEM)]);
    expect(accept($f->call('POST', '/apply', $f->approved($valid), 725))['rooms'][0]['revision'])->toBe(1);
});

test('OPN-03 active non-opening history in a commissioning room blocks the entire plan', function (): void {
    $f = new Intake;
    // Seed the frozen commissioning-active-history case without bypassing room lifecycle.
    $f->sql(<<<'SQL'
        WITH fixture AS (SELECT ?::uuid AS actor, ?::uuid AS room, ?::uuid AS item, ?::timestamptz AS happened_at),
        prior AS (
            INSERT INTO event (kind,effective_at,recorded_at,actor_id)
            SELECT 'receipt',happened_at,happened_at,actor FROM fixture RETURNING id,effective_at
        ), balance AS (
            INSERT INTO holding (item_id,place_id,condition,qty)
            SELECT item,room,'fit',4 FROM fixture RETURNING id
        ), scope AS (
            INSERT INTO event_place (event_id,place_id,path_at_post)
            SELECT id,room,'[]'::jsonb FROM prior,fixture
        ), line AS (
            INSERT INTO event_line (event_id,line_no,item_id,entry_unit,entered_qty,factor,base_qty,purpose)
            SELECT id,1,item,'m2ea',4,1,4,'receipt' FROM prior,fixture RETURNING event_id,item_id,line_no
        ), trace AS (
            INSERT INTO allocation (event_id,line_no,allocation_no,item_id,qty)
            SELECT event_id,line_no,1,item_id,4 FROM line RETURNING event_id,line_no,allocation_no
        )
        INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
        SELECT trace.event_id,trace.line_no,trace.allocation_no,prior.effective_at,balance.id,4 FROM trace,prior,balance
        SQL, [uid(Intake::ADMIN), uid(Intake::SECOND), uid(Intake::ITEM), Intake::SOURCE_TIME]);
    $plan = plan(618, [room(Intake::ROOM, [target(Intake::ROOM, '2')]), room(Intake::SECOND)], [change(Intake::ITEM)]);
    $f->denied('/apply', $f->approved($plan), 724, 409, 'ROOM_PHASE');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
    sameValue($f->basis([Intake::ROOM, Intake::SECOND])['rooms'][1]['targets'], [target(Intake::SECOND, '4')]);
});

test('OPN-03 an empty nonstorable room still records room scope and can go live', function (): void {
    $f = new Intake;
    $f->sql('UPDATE place SET storable = false, revision = 1 WHERE id = ?', [uid(Intake::SECOND)]);
    $plan = plan(615, [room(Intake::SECOND, revision: 1)]);
    $result = accept($f->call('POST', '/apply', $f->approved($plan), 726));
    $event = $result['rooms'][0]['eventId'];
    $f->openingHistory($event, Intake::SECOND, 1, [], [], [Intake::SECOND]);
    $native = ok(request('GET', '/events/'.$event), 200);
    expect([$native['placeIds'], $native['lineCount']])->toBe([[uid(Intake::SECOND)], 0]);
    expect(accept($f->call('POST', '/rooms/'.uid(Intake::SECOND).'/go-live', ['expectedRevision' => 2], 727), 200)['phase'])
        ->toBe('live');
});

test('IMP-02 catalog retirement runs after approved withdrawals and rolls back if another room still holds stock', function (): void {
    $f = new Intake;
    $first = $f->nativeOpening(room(Intake::ROOM, [target(Intake::ROOM, '3')]));
    $second = $f->nativeOpening(room(Intake::SECOND, [target(Intake::SECOND, '4')]));
    $retire = change(Intake::ITEM, operation: 'update', values: ['retired' => true]);
    $partial = plan(616, [room(Intake::ROOM, [], 1, $first['eventId'])], [$retire]);
    $f->denied('/apply', $f->approved($partial), 728, 409, 'REFERENCE_IN_USE');
    $complete = plan(616, [room(Intake::ROOM, [], 1, $first['eventId']), room(Intake::SECOND, [], 1, $second['eventId'])], [$retire]);
    $result = accept($f->call('POST', '/apply', $f->approved($complete), 728));
    expect(array_column($result['rooms'], 'revision'))->toBe([2, 2]);
    $place = ok(request('GET', '/items/'.uid(Intake::ITEM)), 200);
    expect([$place['retired'], $place['version']])->toBe([true, 2]);
    sameValue(array_column($f->basis([Intake::ROOM, Intake::SECOND])['rooms'], 'targets'), [[], []]);
});

test('IMP-02 new catalog identities and a plan-local new shelf work in dependency order from the pre-plan room basis', function (): void {
    $f = new Intake;
    $shelf = 260;
    $item = 261;
    $shelfChange = change($shelf, 'place', 'create', null, ['parentId' => uid(Intake::ROOM), 'code' => 'SYNTHETIC',
        'label' => 'Synthetic intake shelf', 'kind' => 'shelf', 'storable' => true]);
    $itemChange = change($item, 'item', 'create', null, [
        'code' => 'M5-SYNTHETIC-261', 'aliases' => [], 'name' => 'Synthetic intake item', 'description' => '',
        'category' => null, 'variant' => null, 'baseUnit' => 'm2ea', 'tracking' => 'none', 'isSet' => false,
        'compositionNote' => null, 'conversions' => [],
    ]);
    $target = target($shelf, '7', $item);
    $plan = plan(617, [room(Intake::ROOM, [$target])], [$itemChange, $shelfChange]);
    $result = accept($f->call('POST', '/apply', $f->approved($plan), 729));
    expect(array_column($result['catalog'], 'outcome'))->toBe(['created', 'created']);
    $basis = $f->basis([Intake::ROOM])['rooms'][0];
    sameValue($basis['targets'], [$target]);
    expect($basis['revision'])->toBe($result['rooms'][0]['revision']);
    expect($basis['openingEventId'])->toBe($result['rooms'][0]['eventId']);
});
