<?php

namespace Tests\Feature\M3Blackbox;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M5Blackbox\accept;
use function Tests\Feature\M5Blackbox\replayed;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/Support.php';

test('M3R-01 approval review is opaque once a required unit moves out of scope', function (): void {
    $f = new Intake;
    $f->native->grant(Fixture::WEST, ['approve'], Fixture::ROOM);
    $tag = 'SYNTHETIC-M3R-01';
    ok(request('POST', '/units/tracked', ['id' => uid(503), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => $tag]));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 503)])));
    ok(request('POST', '/approvals', ['id' => uid(504), 'command' => 'stock_loss', 'input' => [
        'purpose' => 'loss', 'lines' => [line(Fixture::SERIAL, '1', [allocation('1', unit: 503)]) + [
            'from' => uid(Fixture::ROOM), 'condition' => 'fit',
        ]],
    ]]));

    $path = '/approvals/'.uid(504);
    $headers = ['X-Inertia' => 'true'];
    [$status, $body] = sendRaw('GET', $path, actor: Fixture::WEST, headers: $headers);
    expect($status)->toBe(200);
    $review = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['props']['review'];
    expect($review['rows'][0]['key']['unitId'])->toBe(uid(503))
        ->and($review['display']['units'][uid(503)])->toBe($tag);

    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 503), headers: clock(NEXT)));
    [$status, $body] = sendRaw('GET', $path, actor: Fixture::WEST, headers: $headers);
    expect($status)->toBe(404)
        ->and(json_decode($body, true, 512, JSON_THROW_ON_ERROR))->toBe(['error' => ['code' => 'NOT_FOUND', 'field' => null]]);
    deny($f, 'GET', $path, null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    expect(onlyRead('/approvals', Fixture::WEST)['rows'])->toBe([]);
})->group(WORKFLOWS);

test('M3R-02 count preview rejects a hidden required baseline without writes', function (bool $useDraft): void {
    $f = new Intake;
    ok(request('POST', '/units/tracked', ['id' => uid(505), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'SYNTHETIC-M3R-02']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 505)]) + ['effectiveAt' => BEFORE]));
    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 505)));
    $f->native->grant(Fixture::WEST, ['count', 'backdate'], Fixture::ROOM);
    $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '0', Fixture::PLAIN)], BEFORE);
    if ($useDraft) {
        $draft = ok(request('POST', '/drafts', ['id' => uid(506), 'kind' => 'count', 'input' => $input], Fixture::WEST));
        $path = '/drafts/'.$draft['id'].'/review';
        $body = ['expectedVersion' => 1];
    } else {
        $path = '/counts';
        $body = $input + ['id' => uid(506)];
    }

    $headers = key(8350);
    deny($f, 'POST', $path, $body, 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);

    $f->native->grant(Fixture::WEST, ['read'], Fixture::OTHER_ROOM);
    $preview = ok(request('POST', $path, $body, Fixture::WEST, $headers));
    $count = $useDraft ? onlyRead('/counts/'.$preview['countId'], Fixture::WEST) : $preview;
    $serialRow = array_values(array_filter($count['rows'], static fn ($row) => $row['key']['unitId'] === uid(505)))[0];
    expect($count['observedAt'])->toBe(BEFORE)
        ->and($serialRow['baseline'])->toBe('1')->and($serialRow['observed'])->toBeNull();
    nativeReplay(request('POST', $path, $body, Fixture::WEST, $headers), $preview);
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read' AND place_id = ?", [uid(Fixture::WEST), uid(Fixture::OTHER_ROOM)]);
    deny($f, 'POST', $path, $body, 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);
})->with(['native count' => [false], 'draft review' => [true]])->group(WORKFLOWS);

test('M3R-03 the full print data-page omits an unreadable original ID', function (): void {
    $f = new Intake;
    ok(request('POST', '/units/tracked', ['id' => uid(507), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'SYNTHETIC-M3R-03']));
    $original = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 507)])));
    $provenance = ok(request('POST', '/events/'.$original['eventId'].'/corrections', [
        'mode' => 'provenance', 'reason' => 'Synthetic provenance correction',
    ]));
    $path = '/events/'.$provenance['eventId'];
    expect(onlyRead($path.'/record', Fixture::WEST)['posted']['originalId'])->toBe($original['eventId']);

    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 507), headers: clock(NEXT)));
    $record = onlyRead($path.'/record', Fixture::WEST);
    expect($record['posted']['originalId'])->toBeNull()->and($record['links'])->toBe([]);

    [$status, $html] = sendRaw('GET', $path.'/print', actor: Fixture::WEST);
    expect($status)->toBe(200)
        ->and(preg_match('~<script\b[^>]*\bdata-page="app"[^>]*>(.*?)</script>~s', $html, $matches))->toBe(1);
    $page = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    expect($page['component'])->toBe('PrintableRecord')
        ->and($matches[1])->not->toContain(json_encode($original['eventId'], JSON_THROW_ON_ERROR))
        ->and($page['props']['data'])->toEqual($record['posted']);
})->group(WORKFLOWS);

test('M3R2-01 approval writes are opaque when a required serial moves out of scope', function (string $operation): void {
    $f = new Intake;
    $f->native->grant(Fixture::WEST, ['approve', 'adjust'], Fixture::ROOM);
    ok(request('POST', '/units/tracked', ['id' => uid(508), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'SYNTHETIC-M3R2-01']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 508)])));
    $proposal = ['id' => uid(509), 'command' => 'stock_loss', 'input' => [
        'purpose' => 'loss', 'lines' => [line(Fixture::SERIAL, '1', [allocation('1', unit: 508)]) + [
            'from' => uid(Fixture::ROOM), 'condition' => 'fit',
        ]],
    ]];
    $path = '/approvals';
    $body = $proposal;
    $headers = key(8351);
    if ($operation !== 'propose') {
        $pending = ok(request('POST', '/approvals', $proposal));
        $path .= '/'.$pending['id'].'/approve';
        $body = ['basisDigest' => $pending['basisDigest']];
    }

    if ($operation === 'replay') {
        $posted = ok(request('POST', $path, $body, Fixture::WEST, $headers));
        nativeReplay(request('POST', $path, $body, Fixture::WEST, $headers), $posted);
        $f->native->grant(Fixture::ADMIN, ['recover_custody']);
        ok(request('POST', '/custody-recoveries', [
            'unitId' => uid(508), 'sourceEventId' => $posted['eventId'], 'fromState' => 'lost',
            'to' => uid(Fixture::OTHER_ROOM), 'condition' => 'fit', 'reason' => 'Synthetic rediscovery',
        ], headers: clock(NEXT)));
    } else {
        ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 508), headers: clock(NEXT)));
    }

    deny($f, 'POST', $path, $body, 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);
})->with(['approve', 'replay', 'propose'])->group(WORKFLOWS);

test('M3R2-02 count preview gives hidden baseline precedence over other failures', function (bool $useDraft, string $failure): void {
    $f = new Intake;
    $f->native->grant(Fixture::WEST, ['count', 'backdate'], Fixture::ROOM);
    ok(request('POST', '/units/tracked', ['id' => uid(510), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'SYNTHETIC-M3R2-02']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 510)]) + ['effectiveAt' => BEFORE]));
    $observedAt = $failure === 'time' ? '2026-10-15T16:05:00.000001Z' : BEFORE;
    $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '0', Fixture::PLAIN)], $observedAt);
    if ($useDraft) {
        $draft = ok(request('POST', '/drafts', ['id' => uid(511), 'kind' => 'count', 'input' => $input], Fixture::WEST));
        $path = '/drafts/'.$draft['id'].'/review';
        $body = ['expectedVersion' => $failure === 'version' ? 2 : 1];
    } else {
        $path = '/counts';
        $body = $input + ['id' => uid(511)];
        if ($failure === 'identity') {
            ok(request('POST', $path, $body, Fixture::WEST));
        }
    }

    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 510)));
    if ($failure === 'grant') {
        $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'count' AND place_id = ?", [uid(Fixture::WEST), uid(Fixture::ROOM)]);
    }

    deny($f, 'POST', $path, $body, 404, 'NOT_FOUND', actor: Fixture::WEST);
})->with([
    'native missing grant' => [false, 'grant'],
    'native duplicate ID' => [false, 'identity'],
    'native invalid time' => [false, 'time'],
    'draft missing grant' => [true, 'grant'],
    'draft stale version' => [true, 'version'],
])->group(WORKFLOWS);

test('M3R3-01 a changed count retry ignores custody of units received after its cutoff', function (): void {
    $f = new Intake;
    $f->native->grant(Fixture::WEST, ['count', 'backdate'], Fixture::ROOM);
    $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '0', Fixture::PLAIN)], BEFORE);
    $headers = key(8352);
    ok(request('POST', '/counts', ['id' => uid(512)] + $input, Fixture::WEST, $headers));

    ok(request('POST', '/units/tracked', ['id' => uid(513), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'SYNTHETIC-M3R3-01']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 513)])));
    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, 513), headers: clock(NEXT)));

    $retry = ['id' => uid(514)] + $input;
    deny($f, 'POST', '/counts', $retry, 409, 'KEY_CONFLICT', actor: Fixture::WEST, headers: $headers);

    $retry['observedAt'] = Fixture::NOW;
    deny($f, 'POST', '/counts', $retry, 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);
})->group(WORKFLOWS);

test('M3R3-02 count replays hold the stored serial guard through the custody check', function (bool $useDraft): void {
    $f = new Intake;
    $hidden = 515;
    $unit = 516;
    $f->native->place($hidden, Fixture::EAST_TEMPLE, 'room');
    $f->native->grant(Fixture::WEST, ['count', 'backdate'], Fixture::ROOM);
    $f->native->grant(Fixture::WEST, ['read'], Fixture::OTHER_ROOM);
    ok(request('POST', '/units/tracked', ['id' => uid($unit), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'SYNTHETIC-M3R3-02']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: $unit)]) + ['effectiveAt' => BEFORE]));
    $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '0', Fixture::PLAIN)], BEFORE);
    if ($useDraft) {
        $draft = ok(request('POST', '/drafts', ['id' => uid(517), 'kind' => 'count', 'input' => $input], Fixture::WEST));
        $path = '/drafts/'.$draft['id'].'/review';
        $body = ['expectedVersion' => 1];
    } else {
        $path = '/counts';
        $body = ['id' => uid(517)] + $input;
    }
    $headers = key(8353);
    $original = ok(request('POST', $path, $body, Fixture::WEST, $headers));
    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, $unit)));

    $replay = Http::native('POST', $path, $body, Fixture::WEST, $headers);
    $before = $f->snapshot();
    replayed(Http::send($replay), $original);
    expect($f->snapshot())->toBe($before);

    // Neither endpoint of this transfer is counted. It must wait on the serial guard.
    $transfer = Http::native('POST', '/transfers', transfer(Fixture::OTHER_ROOM, $hidden, '1', Fixture::SERIAL, $unit), Fixture::ADMIN, clock(NEXT));
    $gate = new Barrier(8354);
    $replaySocket = $transferSocket = null;
    try {
        $gate->hold(function () use ($gate, $f, $before, $replay, $transfer, &$replaySocket, &$transferSocket): void {
            $replaySocket = Http::dispatch($replay, ['X-P3A-Gate-After-Guards' => '8354']);
            $pid = $gate->pid();
            $transferSocket = Http::dispatch($transfer);
            expect($gate->blockedBy($pid))->not->toBe($pid);
            expect($f->snapshot())->toBe($before);
        });
        replayed(Http::read($replaySocket), $original);
        accept(Http::read($transferSocket));
    } finally {
        foreach ([$replaySocket, $transferSocket] as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    deny($f, 'POST', $path, $body, 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);
})->with(['native count' => [false], 'first draft review' => [true]])->group(WORKFLOWS);

test('M3R4-01 draft review retry checks custody of submitted and stored count IDs independently', function (string $hidden): void {
    $f = new Intake;
    $f->native->grant(Fixture::WEST, ['count', 'backdate'], Fixture::ROOM);
    $f->native->grant(Fixture::WEST, ['read'], Fixture::OTHER_ROOM);
    $f->native->place(520, Fixture::EAST_TEMPLE, 'room');

    $paths = $reviews = [];
    $headers = key(8921);
    foreach (['stored' => 521, 'submitted' => 522] as $side => $unit) {
        ok(request('POST', '/units/tracked', ['id' => uid($unit), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'M3R4-01-'.$unit]));
        ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: $unit)])));
        $input = countInput([Fixture::ROOM], [target(Fixture::ROOM, '0', Fixture::PLAIN)], Fixture::NOW);
        $draft = ok(request('POST', '/drafts', ['id' => uid($unit + 10), 'kind' => 'count', 'input' => $input], Fixture::WEST));
        $paths[$side] = '/drafts/'.$draft['id'].'/review';
        $reviews[$side] = ok(request('POST', $paths[$side], ['expectedVersion' => 1], Fixture::WEST, $side === 'stored' ? $headers : key(8922)));
        // Keep custody readable but out of the scope of the next count.
        ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '1', Fixture::SERIAL, $unit)));
    }

    $body = ['expectedVersion' => 1];
    expect($reviews['submitted']['countId'])->not->toBe($reviews['stored']['countId']);
    nativeReplay(request('POST', $paths['stored'], $body, Fixture::WEST, $headers), $reviews['stored']);
    deny($f, 'POST', $paths['submitted'], $body, 409, 'KEY_CONFLICT', actor: Fixture::WEST, headers: $headers);

    $unit = $hidden === 'stored' ? 521 : 522;
    ok(request('POST', '/transfers', transfer(Fixture::OTHER_ROOM, 520, '1', Fixture::SERIAL, $unit), headers: clock(NEXT)));
    deny($f, 'POST', $paths['submitted'], $body, 404, 'NOT_FOUND', actor: Fixture::WEST, headers: $headers);
})->with(['stored', 'submitted'])->group(WORKFLOWS);
