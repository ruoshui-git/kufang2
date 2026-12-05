<?php

namespace Tests\Feature\M5Blackbox;

use InvalidArgumentException;
use Tests\Feature\M2Blackbox\Fixture as NativeFixture;

require_once __DIR__.'/Intake.php';

const TRIALS = 5;

test('OPN-03 IMP-02 apply and a competing room change serialize in both commit orders', function (string $operation, bool $applyFirst): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        $prior = $f->nativeOpening(room(Intake::SECOND));
        $plan = plan(650, [
            room(Intake::ROOM, [target(Intake::ROOM, '2')]),
            room(Intake::SECOND, [target(Intake::SECOND, '3')], 1, $prior['eventId']),
        ], [change(Intake::ITEM)]);
        $apply = $f->spec('POST', '/apply', $f->approved($plan), 760);
        $goLive = '/rooms/'.uid(Intake::SECOND).'/go-live';
        $competitor = match ($operation) {
            'opening' => Http::native('POST', '/openings/replace', [
                'roomId' => uid(Intake::SECOND), 'expectedRevision' => 1, 'targets' => [target(Intake::SECOND, '7')],
            ], Intake::OPERATOR),
            'native-go-live' => Http::native('POST', $goLive, ['expectedRevision' => 1], Intake::OPERATOR),
            'intake-go-live' => $f->spec('POST', $goLive, ['expectedRevision' => 1], 765, Intake::OPERATOR),
            'topology' => Http::native('PUT', '/places/'.uid(Intake::SECOND),
                ['expectedRevision' => 1, 'code' => 'P'.Intake::SECOND, 'label' => 'Synthetic renamed room',
                    'storable' => true], Intake::OPERATOR),
            default => throw new InvalidArgumentException('Unknown competing room operation.'),
        };
        $before = $f->snapshot();
        [$first, $second] = $applyFirst ? [$apply, $competitor] : [$competitor, $apply];
        [$winner, $loser] = (new Barrier(8201))->compete($first, $second, function () use ($f, $before, $plan): void {
            expect($f->snapshot())->toBe($before);
            reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
        });
        if ($applyFirst) {
            $result = accept($winner);
            reject($loser, 409, 'STALE_VERSION');
            sameValue(accept($f->call('GET', statusPath($plan)), 200), $result);
            expect($f->count('opening_revision'))->toBe(3);
            expect($f->count('intake_plan_version'))->toBe(1);
        } else {
            accept($winner, $operation === 'opening' ? 201 : 200);
            reject($loser, 409, 'STALE_VERSION');
            reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
            expect($f->count('opening_revision'))->toBe($operation === 'opening' ? 2 : 1);
            expect($f->count('intake_plan_version'))->toBe(0);
        }
        expect($f->count('request_receipt'))->toBe($before['kufang.request_receipt']['count'] + 1);
        $basis = $f->basis([Intake::ROOM, Intake::SECOND])['rooms'];
        expect(array_column($basis, 'revision'))->toBe([$applyFirst ? 1 : 0, 2]);
        $closed = ! $applyFirst && in_array($operation, ['native-go-live', 'intake-go-live'], true);
        expect($basis[1]['phase'])->toBe($closed ? 'live' : 'commissioning');
        sameValue($basis[0]['targets'], $applyFirst ? [target(Intake::ROOM, '2')] : []);
        sameValue($basis[1]['targets'], $applyFirst ? [target(Intake::SECOND, '3')] :
            ($operation === 'opening' ? [target(Intake::SECOND, '7')] : []));
    }
})->with([
    'apply before native replacement' => ['opening', true],
    'native replacement before apply' => ['opening', false],
    'apply before native go-live' => ['native-go-live', true],
    'native go-live before apply' => ['native-go-live', false],
    'apply before intake go-live' => ['intake-go-live', true],
    'intake go-live before apply' => ['intake-go-live', false],
    'apply before topology edit' => ['topology', true],
    'topology edit before apply' => ['topology', false],
]);

test('INTK-05 duplicate applies block on a real PostgreSQL writer and publish one outcome', function (bool $sameKey): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        $plan = plan(651, [room(Intake::ROOM, [target(Intake::ROOM, '2')]), room(Intake::SECOND)], [change(Intake::ITEM)]);
        $approved = $f->approved($plan);
        $first = $f->spec('POST', '/apply', $approved, 761);
        $second = $f->spec('POST', '/apply', $approved, $sameKey ? 761 : 762);
        $before = $f->snapshot();
        [$winner, $loser] = (new Barrier(8202))->compete($first, $second, function () use ($f, $before, $plan): void {
            expect($f->snapshot())->toBe($before);
            reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
        });
        $result = accept($winner);
        replayed($loser, $result);
        sameValue(accept($f->call('GET', statusPath($plan)), 200), $result);
        expect($f->count('opening_revision'))->toBe(2);
        expect($f->count('intake_plan_version'))->toBe(1);
        expect($f->count('intake_plan_approval'))->toBe(1);
        expect($f->count('request_receipt'))->toBe(1);
        expect($f->count('stock_delta'))->toBe(1);
        expect($f->count('outbox'))->toBe(0);
        expect($f->sql("SELECT count(*) AS posts FROM audit WHERE action = 'post' AND event_id IS NOT NULL")[0]['posts'])->toBe(2);
        if (! $sameKey) {
            expect($f->sql('SELECT request_key FROM request_receipt WHERE request_key = ?', [uid(762)]))->toBe([]);
        }
    }
})->with(['same key' => [true], 'different keys' => [false]]);

test('INTK-05 losing commission under the account guard prevents a new plan in grant-first order', function (bool $applyFirst): void {
    for ($trial = 0; $trial < TRIALS; $trial++) {
        $f = new Intake;
        $actor = Intake::LIMITED;
        $f->native->grant($actor, ['commission'], Intake::ROOM);
        $plan = plan(652, [room(Intake::ROOM, [target(Intake::ROOM, '4')])], [change(Intake::ITEM)]);
        $body = $f->approved($plan, $actor);
        $apply = $f->spec('POST', '/apply', $body, 763, $actor);
        $grants = Http::native('PUT', '/admin/grants', ['accountId' => uid($actor), 'grants' => [
            ['name' => 'read', 'placeId' => uid(NativeFixture::WEST_TEMPLE), 'mode' => 'direct'],
            ['name' => 'catalog_read', 'placeId' => null, 'mode' => 'direct'],
        ]], Intake::ADMIN);
        $before = $f->snapshot();
        [$first, $second] = $applyFirst ? [$apply, $grants] : [$grants, $apply];
        [$winner, $loser] = (new Barrier(8203))->compete($first, $second, function () use ($f, $before): void {
            expect($f->snapshot())->toBe($before);
        });
        if ($applyFirst) {
            $result = accept($winner);
            accept($loser, 200);
            replayed($f->call('POST', '/apply', $body, 763, $actor), $result);
        } else {
            accept($winner, 200);
            reject($loser, 403, 'FORBIDDEN');
            reject($f->call('GET', statusPath($plan), actor: $actor), 404, 'NOT_FOUND');
        }
        expect($f->count('opening_revision'))->toBe($applyFirst ? 1 : 0);
        expect($f->count('intake_plan_version'))->toBe($applyFirst ? 1 : 0);
        expect($f->count('request_receipt'))->toBe($applyFirst ? 2 : 1);
    }
})->with(['apply commits first' => [true], 'grant edit commits first' => [false]]);
