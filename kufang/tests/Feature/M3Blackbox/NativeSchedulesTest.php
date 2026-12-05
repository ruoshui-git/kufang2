<?php

namespace Tests\Feature\M3Blackbox;

use InvalidArgumentException;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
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

test('M3 §K issue transfer and loan share gross source allocation guards in both orders', function (string $command, bool $commandFirst): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '4')));
        $input = match ($command) {
            'issues' => issue(Fixture::ROOM, '3'),
            'transfers' => transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '3'),
            'loans' => checkout(Fixture::ROOM, '3', 345),
            default => throw new InvalidArgumentException('Unknown competing movement command.'),
        };
        $candidate = Http::native('POST', '/'.$command, $input, Fixture::ADMIN, key(8310));
        $competitor = Http::native('POST', '/issues', issue(Fixture::ROOM, '4'), Fixture::OTHER_ADMIN, key(8311));
        $before = $f->snapshot();
        [$first, $second] = $commandFirst ? [$candidate, $competitor] : [$competitor, $candidate];
        [$winner, $loser] = (new Barrier(8300))->compete($first, $second, function () use ($f, $before): void {
            expect($f->snapshot())->toBe($before);
        });
        $posted = accept($winner);
        reject($loser, 409, 'INSUFFICIENT_STOCK', '/lines/0');
        expect($f->count('event'))->toBe(2)->and($f->count('request_receipt'))->toBe(2)
            ->and($f->count('stock_delta'))->toBe($commandFirst && $command === 'transfers' ? 3 : 2)
            ->and($f->count('loan_delta'))->toBe($commandFirst && $command === 'loans' ? 1 : 0);
        expect(balance(Fixture::ROOM)['fit'])->toBe($commandFirst ? '1' : '0')
            ->and(balance(Fixture::OTHER_ROOM)['fit'])->toBe($commandFirst && $command === 'transfers' ? '3' : '0');
        if ($commandFirst && $command === 'loans') {
            expect(onlyRead('/loans/'.$posted['eventId'])['allocations'][0]['remaining'])->toBe('3');
        }
        $after = $f->snapshot();
        replayed(Http::send($first), $posted);
        expect($f->snapshot())->toBe($after);
    }
})->with([
    ['issues', true], ['issues', false], ['transfers', true], ['transfers', false],
    ['loans', true], ['loans', false],
])->group(NATIVE);

test('M3 §K count races a backdated receipt adding a new positive holding key', function (bool $countFirst): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        $f->sql("INSERT INTO item (id,name,base_unit,tracking) VALUES (?, 'Synthetic count marker', 'm2ea', 'none')", [uid(349)]);
        $f->sql("INSERT INTO item_code (code,item_id,canonical) VALUES ('M3-COUNT-MARKER', ?, true)", [uid(349)]);
        $id = uid(346);
        $review = ok(request('POST', '/counts', ['id' => $id] + countInput([Fixture::ROOM], [target(Fixture::ROOM, '0', 349)])));
        $count = Http::native('POST', "/counts/$id/confirm", ['reviewDigest' => $review['reviewDigest']], Fixture::ADMIN, key(8312));
        $receipt = Http::native('POST', '/receipts', receipt(Fixture::ROOM, qty: '2') + ['effectiveAt' => BEFORE], Fixture::OTHER_ADMIN, key(8313));
        $before = $f->snapshot();
        [$first, $second] = $countFirst ? [$count, $receipt] : [$receipt, $count];
        [$winner, $loser] = (new Barrier(8301))->compete($first, $second, function () use ($f, $before): void {
            expect($f->snapshot())->toBe($before);
        });
        reject($loser, 409, $countFirst ? 'COUNT_BOUNDARY' : 'REVIEW_REQUIRED');
        expect(accept($winner)['kind'])->toBe($countFirst ? 'count' : 'receipt');
        expect($f->count('event'))->toBe(1)->and($f->count('request_receipt'))->toBe(2)
            ->and(balance(Fixture::ROOM)['fit'])->toBe($countFirst ? '0' : '2');
    }
})->with(['count first' => [true], 'receipt first' => [false]])->group(NATIVE);

test('M3 §K two devices cannot silently overwrite a saved version or change a posted draft', function (string $scenario): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        $id = uid(347);
        $path = "/drafts/$id";
        createDraft(347, 'receipt', receipt(Fixture::ROOM, qty: '2'));
        $save = Http::native('PUT', $path, ['expectedVersion' => 1, 'input' => receipt(Fixture::ROOM, qty: '4')], headers: key(8314));
        $peer = $scenario === 'two saves'
            ? Http::native('PUT', $path, ['expectedVersion' => 1, 'input' => receipt(Fixture::ROOM, qty: '7')], headers: key(8315))
            : Http::native('POST', "$path/confirm", ['expectedVersion' => 1], headers: key(8315));
        $before = $f->snapshot();
        $postFirst = $scenario === 'confirm first';
        [$first, $second] = $postFirst ? [$peer, $save] : [$save, $peer];
        [$winner, $loser] = (new Barrier(8302))->compete($first, $second, function () use ($f, $before): void {
            expect($f->snapshot())->toBe($before);
        });
        $saved = accept($winner, $postFirst ? 201 : 200);
        reject($loser, 409, 'STALE_VERSION');
        $detail = onlyRead($path);
        expect($detail['status'])->toBe($postFirst ? 'posted' : 'draft')
            ->and($detail['input']['lines'][0]['qty'])->toBe($postFirst ? '2' : '4');
        if ($postFirst) {
            expect($detail['eventId'])->toBe($saved['eventId']);
        }
        expect(balance(Fixture::ROOM)['fit'])->toBe($postFirst ? '2' : '0')
            ->and($f->count('request_receipt'))->toBe(2);
        $after = $f->snapshot();
        replayed(Http::send($first), $saved, $postFirst ? 201 : 200);
        expect($f->snapshot())->toBe($after);
        deny($f, 'GET', $path, null, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    }
})->with(['two saves', 'save first', 'confirm first'])->group(NATIVE);

test('M3 §G and §K cookie go-live and v1 replacement serialize without changing an unrelated room', function (bool $liveFirst): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        $initial = $f->nativeOpening(room(Intake::ROOM, [target(Intake::ROOM, '1')]));
        $f->nativeOpening(room(Intake::SECOND, [target(Intake::SECOND, '7')]));
        $plan = plan(348, [room(Intake::ROOM, [target(Intake::ROOM, '3')], 1, $initial['eventId'])], [change(Intake::ITEM)]);
        // The v1 digest vector is computed independently of the server response.
        $digest = digest(['schemaVersion' => 1, 'plan' => $plan]);
        expect($f->preview($plan)['reviewDigest'])->toBe($digest);
        $apply = $f->spec('POST', '/apply', attested($plan, $digest), 8316);
        $goLive = Http::native('POST', '/rooms/'.uid(Intake::ROOM).'/go-live', ['expectedRevision' => 1],
            Fixture::OTHER_ADMIN, key(8317));
        $before = $f->snapshot();
        [$first, $second] = $liveFirst ? [$goLive, $apply] : [$apply, $goLive];
        [$winner, $loser] = (new Barrier(8303))->compete($first, $second, function () use ($f, $before, $plan): void {
            expect($f->snapshot())->toBe($before);
            reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
        });
        $result = accept($winner, $liveFirst ? 200 : 201);
        reject($loser, 409, 'STALE_VERSION');
        expect($f->count('request_receipt'))->toBe($before['kufang.request_receipt']['count'] + 1);
        if ($liveFirst) {
            expect($result['phase'])->toBe('live');
            reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
            $plan['rooms'][0]['expectedRevision'] = 2;
            $f->denied('/apply', attested($plan), 8316, 409, 'ROOM_PHASE');
        } else {
            expect($result['reviewDigest'])->toBe($digest)->and($result['rooms'][0]['revision'])->toBe(2);
            sameValue(accept($f->call('GET', statusPath($plan)), 200), $result);
            $closed = ok(request('POST', '/rooms/'.uid(Intake::ROOM).'/go-live', ['expectedRevision' => 2]), 200);
            expect($closed['phase'])->toBe('live');
            $after = $f->snapshot();
            replayed(Http::send($apply), $result);
            expect($f->snapshot())->toBe($after);
        }
        expect(balance(Intake::ROOM)['fit'])->toBe($liveFirst ? '1' : '3');
        expect(balance(Intake::SECOND)['fit'])->toBe('7');
        expect($f->basis([Intake::SECOND])['rooms'][0]['revision'])->toBe(1);
    }
})->with(['closure first' => [true], 'replacement first' => [false]])->group(NATIVE);
