<?php

namespace Tests\Feature\M5Blackbox;

use Tests\Feature\M2Blackbox\Fixture as NativeFixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Intake.php';

function registerSerial(int $id): void
{
    ok(request('POST', '/units/tracked', ['id' => uid($id), 'itemId' => uid(Intake::SERIAL_ITEM),
        'assetTag' => 'SYNTHETIC-M5-'.$id, 'manufacturerSerial' => null]));
}

test('INTK-06/08 exact serial stock can relocate in-room, leave it empty and return to its original commissioning room', function (): void {
    $f = new Intake;
    $before = [];
    $previous = null;
    $events = [];
    $source = target(Intake::SHELF, '1', Intake::SERIAL_ITEM, unit: 280);
    $destination = target(Intake::OTHER_SHELF, '1', Intake::SERIAL_ITEM, unit: 280);
    foreach ([[$source], [$destination], [], [$source]] as $revision => $targets) {
        $catalog = [change(Intake::SERIAL_ITEM)];
        if ($revision === 0) {
            $catalog[] = change(280, 'unit', 'create', null, ['itemId' => uid(Intake::SERIAL_ITEM),
                'assetTag' => 'SYNTHETIC-M5-280', 'manufacturerSerial' => null]);
        }
        $plan = plan(620 + $revision, [room(Intake::ROOM, $targets, $revision, $previous)], $catalog);
        $result = accept($f->call('POST', '/apply', $f->approved($plan), 730 + $revision))['rooms'][0];
        $previous = $result['eventId'];
        $events[] = (int) $previous;
        $f->openingHistory($previous, Intake::ROOM, $revision, $before, $targets,
            [Intake::ROOM, Intake::SHELF, Intake::OTHER_SHELF]);
        sameValue($f->basis([Intake::ROOM])['rooms'][0]['targets'], $targets);
        $before = $targets;
    }
    $move = $f->native->legs((string) $events[1]);
    expect(array_column($move, 'unit'))->toBe([uid(280), uid(280)]);
    expect(array_column($move, 'qty', 'place'))->toEqual([uid(Intake::SHELF) => '-1', uid(Intake::OTHER_SHELF) => '1']);
    expect($f->sql('SELECT from_event_id, to_event_id, place_id FROM serial_presence
        JOIN holding ON holding.id = serial_presence.holding_id
        WHERE serial_presence.tracked_unit_id = ? ORDER BY from_event_id', [uid(280)]))
        ->toBe([
            ['from_event_id' => $events[0], 'to_event_id' => $events[1], 'place_id' => uid(Intake::SHELF)],
            ['from_event_id' => $events[1], 'to_event_id' => $events[2], 'place_id' => uid(Intake::OTHER_SHELF)],
            ['from_event_id' => $events[3], 'to_event_id' => null, 'place_id' => uid(Intake::SHELF)],
        ]);
});

test('INTK-06 guessed serials, nonunit quantities and duplicate positive units cannot approve a count', function (): void {
    $f = new Intake;
    registerSerial(280);
    $catalog = [change(Intake::SERIAL_ITEM)];
    foreach ([target(Intake::SECOND, '1', Intake::SERIAL_ITEM), target(Intake::SECOND, '2', Intake::SERIAL_ITEM, unit: 280)] as $bad) {
        $plan = plan(624, [room(Intake::SECOND, [$bad])], $catalog);
        $f->denied('/apply', $f->approved($plan), 735, 422, 'ALLOCATION_MISMATCH', '/plan/rooms/0/targets/0');
    }
    $duplicate = plan(624, [
        room(Intake::SECOND, [target(Intake::SECOND, '1', Intake::SERIAL_ITEM, unit: 280)]),
        room(Intake::ROOM, [target(Intake::SHELF, '1', Intake::SERIAL_ITEM, unit: 280)]),
    ], $catalog);
    $f->denied('/apply', attested($duplicate), 735, 422, 'ALLOCATION_MISMATCH', '/plan/rooms/1/targets/0');
    $valid = plan(624, [room(Intake::SECOND, [target(Intake::SECOND, '1', Intake::SERIAL_ITEM, unit: 280)])], $catalog);
    expect(accept($f->call('POST', '/apply', $f->approved($valid), 735))['rooms'][0]['revision'])->toBe(1);
});

test('INTK-06 cross-room serial moves fail atomically even with an explicit withdrawal or after removal', function (): void {
    $f = new Intake;
    registerSerial(280);
    $catalog = [change(Intake::SERIAL_ITEM)];
    $first = $f->nativeOpening(room(Intake::ROOM, [target(Intake::SHELF, '1', Intake::SERIAL_ITEM, unit: 280)]));
    $withdrawal = room(Intake::ROOM, [], 1, $first['eventId']);
    $destination = room(Intake::SECOND, [target(Intake::SECOND, '1', Intake::SERIAL_ITEM, unit: 280)]);
    $f->native->grant(Intake::LIMITED, ['read', 'commission'], Intake::SECOND);
    $f->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'read',?,'deny')",
        [uid(Intake::LIMITED), uid(Intake::SHELF)]);
    $hidden = plan(625, [$destination], $catalog);
    $f->denied('/apply', $f->approved($hidden), 736, 404, 'NOT_FOUND', actor: Intake::LIMITED);
    foreach ([[$destination], [$withdrawal, $destination], [$destination, $withdrawal]] as $rooms) {
        $plan = plan(625, $rooms, $catalog);
        $f->denied('/apply', $f->approved($plan), 736, 409, 'DEPENDENCY');
    }
    $f->nativeOpening($withdrawal);
    $plan = plan(625, [$destination], $catalog);
    $f->denied('/apply', $f->approved($plan), 736, 409, 'DEPENDENCY');
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
});

test('INTK-06 visible serials in loan or terminal custody fail admission and hidden custody stays opaque', function (string $custody): void {
    $f = new Intake;
    registerSerial(280);
    $trace = [allocation('1', unit: 280)];
    ok(request('POST', '/receipts', receipt(Intake::OTHER_LIVE, Intake::SERIAL_ITEM, '1', $trace)));
    $line = line(Intake::SERIAL_ITEM, '1', $trace) + ['from' => uid(Intake::OTHER_LIVE)];
    if ($custody === 'loan') {
        ok(request('POST', '/loans', ['memberId' => uid(NativeFixture::MEMBER), 'lines' => [$line + ['loanAllocationIds' => [uid(281)]]]]));
    } else {
        ok(request('POST', '/issues', ['purpose' => 'loss', 'lines' => [$line + ['condition' => 'fit']]]));
    }

    $plan = plan(626, [room(Intake::ROOM, [target(Intake::SHELF, '1', Intake::SERIAL_ITEM, unit: 280)])], [change(Intake::SERIAL_ITEM)]);
    $approved = $f->approved($plan);
    $f->denied('/apply', $approved, 737, 409, 'DEPENDENCY');
    $f->native->grant(Intake::LIMITED, ['commission'], Intake::ROOM);
    $f->denied('/apply', $approved, 737, 404, 'NOT_FOUND', actor: Intake::LIMITED);
})->with(['loan', 'terminal']);
