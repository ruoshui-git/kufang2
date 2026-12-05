<?php

namespace Tests\Feature\M5Blackbox;

require_once __DIR__.'/Intake.php';

/** @return array<string,mixed> */
function recoverablePlan(): array
{
    $plan = evidenceForRoom(plan(660, [
        room(Intake::ROOM, [target(Intake::ROOM, '2')]),
        room(Intake::SECOND, [target(Intake::SECOND, '3')]),
    ], [change(Intake::ITEM, operation: 'update', values: ['name' => 'Synthetic updated recovery label'])]), Intake::SECOND);
    $plan['media'] = [['itemId' => uid(Intake::ITEM), 'placeId' => uid(Intake::SECOND), 'digest' => hash('sha256', png()),
        'filename' => 'synthetic.png', 'role' => 'gallery']];

    return $plan;
}

test('IMP-02 kill during the second opening or just before commit leaves no plan, receipt, ledger or media', function (bool $afterFirstRoom): void {
    $f = new Intake;
    stagePng($f, 770);
    $plan = recoverablePlan();
    $body = $f->approved($plan);
    $gate = 8210;
    $spec = $f->spec('POST', '/apply', $body, 771);
    $barrier = new Barrier($gate);
    $before = $f->snapshot();

    if ($afterFirstRoom) {
        // Gate on a native table at its second insert, after one opening is visible
        // inside the writing transaction. This needs no M5-specific test hook.
        $first = uid(Intake::ROOM);
        $second = uid(Intake::SECOND);
        $class = Barrier::LOCK_CLASS;
        $f->db->exec(<<<SQL
            CREATE FUNCTION kufang.m5_blackbox_second_opening() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.room_id IN ('$first', '$second')
                    AND (SELECT count(*) FROM kufang.opening_revision WHERE room_id IN ('$first', '$second')) = 1 THEN
                    PERFORM pg_advisory_xact_lock($class, $gate);
                END IF;
                RETURN NEW;
            END \$\$;
            CREATE TRIGGER m5_blackbox_second_opening BEFORE INSERT ON kufang.opening_revision
                FOR EACH ROW EXECUTE FUNCTION kufang.m5_blackbox_second_opening();
            SQL);
    }
    $socket = null;
    try {
        $barrier->hold(function () use ($f, $spec, $plan, $barrier, $before, $gate, $afterFirstRoom, &$socket): void {
            $socket = Http::dispatch($spec, $afterFirstRoom ? [] : ['X-P3A-Gate-Before-Commit' => (string) $gate]);
            $pid = $barrier->pid();
            reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
            expect($f->snapshot())->toBe($before);
            expect($f->sql('SELECT pg_terminate_backend(?, 3000) AS stopped', [$pid])[0]['stopped'])->toBeTrue();
            reject(Http::read($socket), 503, 'RETRYABLE');
        });
    } finally {
        if (is_resource($socket)) {
            fclose($socket);
        }
        if ($afterFirstRoom) {
            $f->db->exec('DROP TRIGGER m5_blackbox_second_opening ON kufang.opening_revision;
                DROP FUNCTION kufang.m5_blackbox_second_opening()');
        }
    }

    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
    expect($f->snapshot())->toBe($before);
    $result = accept(Http::send($spec));
    expect(array_column($result['rooms'], 'revision'))->toBe([1, 1]);
    expect($f->count('opening_revision'))->toBe(2);
    expect($f->count('attachment'))->toBe(1);
    expect($f->count('intake_plan_approval'))->toBe(1);
    $committed = $f->snapshot();
    replayed(Http::send($spec), $result);
    expect($f->snapshot())->toBe($committed);
})->with(['after the first room' => [true], 'after all children' => [false]]);

test('IMP-02 exhausted serialization leaves no accepted result and the original key is reusable', function (): void {
    $f = new Intake;
    $plan = plan(661, [room(Intake::ROOM), room(Intake::SECOND)]);
    $approved = $f->approved($plan);
    $f->denied('/apply', $approved, 772, 503, 'RETRYABLE', headers: [
        'X-P3A-Fault' => 'serialization-always-before-commit',
    ]);
    reject($f->call('GET', statusPath($plan)), 404, 'NOT_FOUND');
    $result = accept($f->call('POST', '/apply', $approved, 772, headers: ['X-P3A-Fault' => 'serialization-once-before-commit']));
    expect(array_column($result['rooms'], 'revision'))->toBe([1, 1]);
    expect($f->count('opening_revision'))->toBe(2);
    expect($f->count('request_receipt'))->toBe(1);
});

test('IMP-02 INTK-05 lost post-commit response is recovered by status and replay after token rotation and staging expiry', function (): void {
    $f = new Intake;
    stagePng($f, 773);
    $plan = recoverablePlan();
    $body = $f->approved($plan);
    $old = $f->token();
    $gate = 8211;
    $barrier = new Barrier($gate);
    $result = $barrier->hold(function () use ($barrier, $f, $plan, $body, $gate): array {
        $socket = Http::dispatch($f->spec('POST', '/apply', $body, 774), ['X-P3A-Gate-After-Commit' => (string) $gate]);
        try {
            $barrier->pid();

            // The client never consumes the apply response.
            return accept($f->call('GET', statusPath($plan)), 200);
        } finally {
            fclose($socket);
        }
    });

    $f->token(rotate: true);
    $f->operator('intake-token-revoke', ['--id', $old['id']]);
    $snapshot = $f->snapshot();
    $later = ['X-P3A-Clock' => '2026-10-17T16:00:00.000000Z'];
    $f->denied('/apply', $body, 774, 401, 'UNAUTHENTICATED', headers: $later + ['Authorization' => 'Bearer '.$old['credential']]);
    sameValue(accept($f->call('GET', statusPath($plan), headers: $later), 200), $result);
    replayed($f->call('POST', '/apply', $body, 774, headers: $later), $result);
    replayed($f->call('POST', '/apply', $body, 775, headers: $later), $result);
    expect($f->snapshot())->toBe($snapshot);
    expect($f->count('intake_plan_version'))->toBe(1);
    expect($f->count('opening_revision'))->toBe(2);
    expect($f->count('attachment'))->toBe(1);
});
