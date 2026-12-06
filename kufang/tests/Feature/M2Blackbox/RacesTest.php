<?php

namespace Tests\Feature\M2Blackbox;

require_once __DIR__.'/Requests.php';

const LOC_REPETITIONS = 10;

/** @return array{event:int,receipt:int,audit:int,outbox:int} */
function writes(Fixture $f): array
{
    return $f->sql('SELECT (SELECT count(*) FROM event) AS event, (SELECT count(*) FROM request_receipt) AS receipt,
        (SELECT count(*) FROM audit) AS audit, (SELECT count(*) FROM outbox WHERE topic != \'notification_fanout\') AS outbox')[0];
}

/** @param array{event:int,receipt:int,audit:int,outbox:int} $before */
function oneWinner(Fixture $f, array $before, int $stockEvents): void
{
    $after = writes($f);
    expect($after)->toBe([
        'event' => $before['event'] + $stockEvents, 'receipt' => $before['receipt'] + 1,
        'audit' => $before['audit'] + 1, 'outbox' => $before['outbox'],
    ]);
}

test('LOC-02 parent retirement versus first receipt into a child repeats each commit order ten times', function (bool $retireFirst): void {
    $f = new Fixture;
    $f->reset();
    for ($trial = 1; $trial <= LOC_REPETITIONS; $trial++) {
        $room = 400 + $trial;
        $shelf = 420 + $trial;
        $f->place($room, Fixture::WEST_TEMPLE, 'room');
        $f->place($shelf, $room, 'shelf', $room);
        $path = '/places/'.uid($room).'/retire';
        $retire = ['POST', $path, ['expectedRevision' => 0], Fixture::ADMIN];
        $post = ['POST', '/receipts', receipt($shelf, qty: '2'), Fixture::WEST];
        $before = writes($f);
        if ($retireFirst) {
            [$winner, $loser] = Schedule::run($f, $retire, $post);
            expect(ok($winner, 200))->toEqual(['id' => uid($room), 'revision' => 1, 'retired' => true]);
            error($loser, 409, 'PLACE_INELIGIBLE');
            oneWinner($f, $before, 0);
            expect(holdings(['placeId' => uid($shelf)]))->toBe([]);
            expect(currentPlace($room)['retired'])->toBeTrue();
        } else {
            [$winner, $loser] = Schedule::run($f, $post, $retire);
            $event = ok($winner);
            error($loser, 409, 'STALE_VERSION');
            oneWinner($f, $before, 1);
            expect(array_column($f->legs($event['eventId']), 'qty'))->toBe(['2']);
            $current = currentPlace($room);
            expect([$current['revision'], $current['retired']])->toBe([1, false]);
            denied($f, 'POST', $path, ['expectedRevision' => $current['revision']], 409, 'REFERENCE_IN_USE');
        }
    }
})->with(['retire commits first' => [true], 'receipt commits first' => [false]]);

test('LOC-02 leaf deletion versus first receipt repeats each commit order ten times', function (bool $deleteFirst): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['manage_places']);
    for ($trial = 1; $trial <= LOC_REPETITIONS; $trial++) {
        $shelf = 440 + $trial;
        $f->place($shelf, Fixture::ROOM, 'shelf', Fixture::ROOM);
        $path = '/places/'.uid($shelf);
        $delete = ['DELETE', $path, ['expectedRevision' => 0], Fixture::ADMIN];
        $post = ['POST', '/receipts', receipt($shelf, qty: '2'), Fixture::WEST];
        $before = writes($f);
        if ($deleteFirst) {
            [$winner, $loser] = Schedule::run($f, $delete, $post);
            expect(ok($winner, 200))->toEqual(['id' => uid($shelf), 'deleted' => true]);
            error($loser, 404, 'NOT_FOUND');
            oneWinner($f, $before, 0);
            expect($f->sql('SELECT id FROM place WHERE id = ?', [uid($shelf)]))->toBe([]);
        } else {
            [$winner, $loser] = Schedule::run($f, $post, $delete);
            $event = ok($winner);
            error($loser, 409, 'STALE_VERSION');
            oneWinner($f, $before, 1);
            expect(array_column($f->legs($event['eventId']), 'qty'))->toBe(['2']);
            $current = currentPlace($shelf);
            expect($current['revision'])->toBe(1);
            denied($f, 'DELETE', $path, ['expectedRevision' => $current['revision']], 409, 'REFERENCE_IN_USE');
        }
    }
})->with(['delete commits first' => [true], 'receipt commits first' => [false]]);

test('LOC-02 leaf deletion versus grant attachment repeats each commit order ten times', function (bool $deleteFirst): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['manage_places']);
    for ($trial = 1; $trial <= LOC_REPETITIONS; $trial++) {
        $shelf = 460 + $trial;
        $f->place($shelf, Fixture::ROOM, 'shelf', Fixture::ROOM);
        $path = '/places/'.uid($shelf);
        $delete = ['DELETE', $path, ['expectedRevision' => 0], Fixture::ADMIN];
        $grantBody = ['accountId' => uid(Fixture::GRANTEE), 'grants' => [
            ['name' => 'read', 'placeId' => uid($shelf), 'mode' => 'direct'],
        ]];
        $grant = ['PUT', '/admin/grants', $grantBody, Fixture::OTHER_ADMIN];
        $before = writes($f);
        if ($deleteFirst) {
            [$winner, $loser] = Schedule::run($f, $delete, $grant);
            expect(ok($winner, 200))->toEqual(['id' => uid($shelf), 'deleted' => true]);
            error($loser, 404, 'NOT_FOUND');
            oneWinner($f, $before, 0);
            expect($f->sql('SELECT id FROM place WHERE id = ?', [uid($shelf)]))->toBe([]);
        } else {
            [$winner, $loser] = Schedule::run($f, $grant, $delete);
            expect(ok($winner, 200))->toEqual($grantBody);
            error($loser, 409, 'REFERENCE_IN_USE');
            oneWinner($f, $before, 0);
            expect(currentPlace($shelf, Fixture::GRANTEE)['revision'])->toBe(0);
        }
        $granted = $f->sql('SELECT place_id FROM capability WHERE account_id = ? AND place_id = ?', [uid(Fixture::GRANTEE), uid($shelf)]);
        expect($granted)->toBe($deleteFirst ? [] : [['place_id' => uid($shelf)]]);
    }
})->with(['delete commits first' => [true], 'grant commits first' => [false]]);

test('LOC-02 leaf deletion versus a hidden draft reference repeats each commit order ten times', function (bool $deleteFirst): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['manage_places']);
    for ($trial = 1; $trial <= LOC_REPETITIONS; $trial++) {
        $shelf = 480 + $trial;
        $draftId = uid(500 + $trial);
        $f->place($shelf, Fixture::ROOM, 'shelf', Fixture::ROOM);
        $path = '/places/'.uid($shelf);
        $delete = ['DELETE', $path, ['expectedRevision' => 0], Fixture::ADMIN];
        $draftBody = ['id' => $draftId, 'kind' => 'receipt', 'input' => receipt($shelf)];
        $draft = ['POST', '/drafts', $draftBody, Fixture::WEST];
        $before = writes($f);
        if ($deleteFirst) {
            [$winner, $loser] = Schedule::run($f, $delete, $draft);
            expect(ok($winner, 200))->toEqual(['id' => uid($shelf), 'deleted' => true]);
            error($loser, 404, 'NOT_FOUND');
            oneWinner($f, $before, 0);
            expect($f->sql('SELECT id FROM draft WHERE id = ?', [$draftId]))->toBe([]);
            expect($f->sql('SELECT id FROM place WHERE id = ?', [uid($shelf)]))->toBe([]);
        } else {
            [$winner, $loser] = Schedule::run($f, $draft, $delete);
            expect(ok($winner)['id'])->toBe($draftId);
            error($loser, 409, 'REFERENCE_IN_USE');
            oneWinner($f, $before, 0);
            expect(currentPlace($shelf)['revision'])->toBe(0);
            error(request('GET', '/drafts/'.$draftId), 404, 'NOT_FOUND');
            expect(ok(request('GET', '/drafts/'.$draftId, actor: Fixture::WEST), 200)['input']['lines'][0]['to'])->toBe(uid($shelf));
        }
    }
})->with(['delete commits first' => [true], 'draft commits first' => [false]]);

test('LOC-02 cross-temple move versus posting under old ancestry repeats each commit order ten times', function (bool $moveFirst): void {
    $f = new Fixture;
    $f->reset();
    $f->grant(Fixture::ADMIN, ['manage_places']);
    $oldArea = 216;
    $newArea = 226;
    $f->place($oldArea, Fixture::WEST_TEMPLE, 'area');
    $f->place($newArea, Fixture::EAST_TEMPLE, 'area');
    $f->grant(Fixture::OTHER_ADMIN, ['manage_places'], Fixture::WEST_TEMPLE);
    $f->grant(Fixture::OTHER_ADMIN, ['manage_places'], $newArea);
    for ($trial = 1; $trial <= LOC_REPETITIONS; $trial++) {
        $room = 520 + $trial;
        $f->place($room, $oldArea, 'room');
        $path = '/places/'.uid($room);
        $body = ['expectedRevision' => 0, 'parentId' => uid($newArea), 'code' => 'P'.$room,
            'label' => 'M2 place '.$room, 'storable' => true];
        $move = ['PUT', $path, $body, Fixture::ADMIN];
        $post = ['POST', '/receipts', receipt($room, qty: '3'), Fixture::WEST];
        $before = writes($f);
        if ($moveFirst) {
            [$winner, $loser] = Schedule::run($f, $move, $post);
            ok($winner, 200);
            error($loser, 404, 'NOT_FOUND');
            oneWinner($f, $before, 0);
            expect(holdings(['placeId' => uid($room)], Fixture::EAST))->toBe([]);
        } else {
            [$winner, $loser] = Schedule::run($f, $post, $move);
            $posted = ok($winner);
            error($loser, 409, 'STALE_VERSION');
            oneWinner($f, $before, 1);
            $event = '/events/'.$posted['eventId'];
            expect(ok(request('GET', $event, actor: Fixture::WEST), 200))->toEqual($posted);
            error(request('GET', $event, actor: Fixture::EAST), 404, 'NOT_FOUND');
            $history = $f->sql('SELECT path_at_post::text AS path FROM event_place WHERE event_id = ?', [$posted['eventId']]);
            expect($history[0]['path'])->toContain('P'.Fixture::WEST_TEMPLE);
            $body['expectedRevision'] = currentPlace($room)['revision'];
            denied($f, 'PUT', $path, $body, 403, 'FORBIDDEN', actor: Fixture::OTHER_ADMIN);
            ok(request('PUT', $path, $body), 200);
            error(request('GET', $event, actor: Fixture::WEST), 404, 'NOT_FOUND');
            expect(ok(request('GET', $event, actor: Fixture::EAST), 200))->toEqual($posted);
            expect($f->sql('SELECT path_at_post::text AS path FROM event_place WHERE event_id = ?', [$posted['eventId']]))->toBe($history);
            expect(array_column(holdings(['placeId' => uid($room)], Fixture::EAST), 'qty'))->toBe(['3']);
            expect(array_column($f->legs($posted['eventId']), 'qty'))->toBe(['3']);
        }
        error(request('GET', $path, actor: Fixture::WEST), 404, 'NOT_FOUND');
        $moved = currentPlace($room, Fixture::EAST);
        expect([$moved['parentId'], $moved['roomId'], $moved['phase'], $moved['revision']])
            ->toBe([uid($newArea), uid($room), 'live', $moveFirst ? 1 : 2]);
    }
})->with(['move commits first' => [true], 'receipt commits first' => [false]]);

test('OPN-01 first declaration competes with receipt, another declaration, and retirement in both commit orders',
    function (string $competitor, bool $openingFirst): void {
        $f = new Fixture;
        $f->reset();
        $f->grant(Fixture::ADMIN, ['open_stock']);
        $f->grant(Fixture::OTHER_ADMIN, ['open_stock']);
        $room = Fixture::ROOM;
        $open = ['POST', '/openings/declare', opening($room, qty: '2'), Fixture::ADMIN];
        $other = match ($competitor) {
            'receipt' => ['POST', '/receipts', receipt($room, qty: '3'), Fixture::OTHER_ADMIN],
            'opening' => ['POST', '/openings/declare', opening($room, qty: '3'), Fixture::OTHER_ADMIN],
            'retire' => ['POST', '/places/'.uid($room).'/retire', ['expectedRevision' => 0], Fixture::OTHER_ADMIN],
            default => throw new \InvalidArgumentException('Unknown opening race competitor.'),
        };
        $before = writes($f);
        [$winner, $second] = $openingFirst ? Schedule::run($f, $open, $other) : Schedule::run($f, $other, $open);
        if ($competitor === 'retire') {
            if ($openingFirst) {
                $event = ok($winner);
                error($second, 409, 'STALE_VERSION');
                oneWinner($f, $before, 1);
                expect(array_column($f->legs($event['eventId']), 'qty'))->toBe(['2']);
                denied($f, 'POST', $other[1], ['expectedRevision' => currentPlace($room)['revision']], 409, 'REFERENCE_IN_USE');
            } else {
                expect(ok($winner, 200)['retired'])->toBeTrue();
                error($second, 409, 'PLACE_INELIGIBLE');
                oneWinner($f, $before, 0);
                expect(holdings(['placeId' => uid($room)]))->toBe([]);
            }

            return;
        }

        $firstEvent = ok($winner);
        $firstQty = $openingFirst ? '2' : '3';
        expect(array_column($f->legs($firstEvent['eventId']), 'qty'))->toBe([$firstQty]);
        if ($competitor === 'receipt' && $openingFirst) {
            // A first-stock declaration restricts that command's admission. A subsequent receipt is valid.
            $secondEvent = ok($second);
            expect($secondEvent['kind'])->toBe('receipt');
            expect(array_column($f->legs($secondEvent['eventId']), 'qty'))->toBe(['3']);
            expect(array_column(holdings(['placeId' => uid($room)]), 'qty'))->toBe(['5']);
            expect(writes($f))->toBe(['event' => 2, 'receipt' => 2, 'audit' => 2, 'outbox' => 0]);
        } else {
            error($second, 409, 'REFERENCE_IN_USE');
            oneWinner($f, $before, 1);
            expect(array_column(holdings(['placeId' => uid($room)]), 'qty'))->toBe([$firstQty]);
        }
    })->with([
        'declaration then receipt' => ['receipt', true],
        'receipt then declaration' => ['receipt', false],
        'first declaration wins' => ['opening', true],
        'second declaration wins' => ['opening', false],
        'declaration then retirement' => ['retire', true],
        'retirement then declaration' => ['retire', false],
    ]);
