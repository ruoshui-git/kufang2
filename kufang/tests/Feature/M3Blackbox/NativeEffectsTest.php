<?php

namespace Tests\Feature\M3Blackbox;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/Support.php';

// M3 §B: per-line destinations, guard scope, exact replay and native effects.
test('multi-destination receipt is atomic and current scope precedes a retained key conflict', function (): void {
    $f = new Intake;
    $body = ['lines' => [
        line(Fixture::PLAIN, '3') + ['to' => uid(Fixture::ROOM)],
        line(Fixture::PLAIN, '5') + ['to' => uid(Fixture::OTHER_ROOM)],
    ]];
    $key = key(8301);
    deny($f, 'POST', '/receipts', $body, 503, 'RETRYABLE', headers: $key + ['X-P3A-Fault' => 'rollback-before-commit']);
    $posted = ok(request('POST', '/receipts', $body, headers: $key));
    expect(onlyRead('/events/'.$posted['eventId']))->toEqual($posted)
        ->and($posted['placeIds'])->toBe([uid(Fixture::ROOM), uid(Fixture::OTHER_ROOM)]);
    expect(array_column($f->native->legs($posted['eventId']), 'qty'))->toBe(['3', '5']);
    expect(balance(Fixture::ROOM)['fit'])->toBe('3')->and(balance(Fixture::OTHER_ROOM)['fit'])->toBe('5');
    expect($f->count('request_receipt'))->toBe(1)->and($f->sql("SELECT count(*) FROM outbox WHERE topic != 'notification_fanout'")[0]['count'])->toBe(0);

    $f->sql("INSERT INTO capability VALUES (?, 'read', ?, 'deny')", [uid(Fixture::ADMIN), uid(Fixture::OTHER_ROOM)]);
    deny($f, 'POST', '/receipts', receipt(Fixture::ROOM), 404, 'NOT_FOUND', headers: $key);
    deny($f, 'GET', '/events/'.$posted['eventId'], null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    $f->sql("DELETE FROM capability WHERE account_id = ? AND name = 'read' AND place_id = ?", [uid(Fixture::ADMIN), uid(Fixture::OTHER_ROOM)]);
    deny($f, 'POST', '/receipts', receipt(Fixture::ROOM), 409, 'KEY_CONFLICT', headers: $key);
    $before = $f->snapshot();
    nativeReplay(request('POST', '/receipts', $body, headers: $key), $posted);
    expect($f->snapshot())->toBe($before);
})->group(NATIVE);

test('expired distribution needs explicit acceptance before its gross stock check', function (): void {
    $f = new Intake;
    ok(request('POST', '/lots', lot(301, '2026-10-14', '2026-10-14')));
    ok(request('POST', '/lots', lot(302, '2026-11-01', '2026-11-01')));
    $received = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '2', [allocation('2', 301)])));
    expect($received['expiredLotIds'])->toBe([uid(301)]);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '3', [allocation('3', 302)])));
    $suggested = onlyRead('/fefo?itemId='.uid(Fixture::LOT).'&placeId='.uid(Fixture::ROOM));
    expect(array_column($suggested['rows'], 'lotId'))->toBe([uid(302)]);
    $key = key(8302);
    $overdraw = issue(Fixture::ROOM, '4', Fixture::LOT, 301);
    deny($f, 'POST', '/issues', $overdraw, 409, 'EXPIRED_CONFIRMATION_REQUIRED', '/lines/0/confirmExpired', headers: $key);
    $overdraw['lines'][0]['confirmExpired'] = true;
    deny($f, 'POST', '/issues', $overdraw, 409, 'INSUFFICIENT_STOCK', '/lines/0', headers: $key);
    $body = issue(Fixture::ROOM, '1', Fixture::LOT, 301);
    $body['lines'][0]['confirmExpired'] = true;
    $issue = ok(request('POST', '/issues', $body, headers: $key));
    expect(array_column($f->native->legs($issue['eventId']), 'lot'))->toBe([uid(301)]);
    expect(balance(Fixture::ROOM, Fixture::LOT)['fit'])->toBe('4');
})->group(NATIVE);

test('cross-temple transfer guards both endpoints and rolls back a failed credit after its debit', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '7')));
    $f->native->grant(Fixture::WEST, ['read'], Fixture::EAST_TEMPLE);
    $f->native->grant(Fixture::WEST, ['transfer'], Fixture::ROOM);
    $body = transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '3');
    $body['lines'][] = transfer(Fixture::ROOM, Fixture::SHELF, '2')['lines'][0];
    $key = key(8303);
    deny($f, 'POST', '/transfers', $body, 403, 'FORBIDDEN', actor: Fixture::WEST, headers: $key);
    $invalid = $body;
    $invalid['lines'][1]['to'] = uid(Fixture::ROOM);
    deny($f, 'POST', '/transfers', $invalid, 422, 'INVALID_FIELD', '/lines/1/to', headers: $key);

    // Inject a serialization failure at the destination credit after the debit exists in the transaction.
    $f->db->exec(<<<'SQL'
        CREATE FUNCTION kufang.m3_s0_fail_credit() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.qty > 0 AND EXISTS (
                SELECT 1 FROM kufang.stock_delta WHERE event_id = NEW.event_id AND qty < 0
            ) THEN
                RAISE SQLSTATE '40001';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER m3_s0_fail_credit BEFORE INSERT ON kufang.stock_delta
        FOR EACH ROW EXECUTE FUNCTION kufang.m3_s0_fail_credit();
        SQL);
    try {
        deny($f, 'POST', '/transfers', $body, 503, 'RETRYABLE', headers: $key);
    } finally {
        $f->db->exec('DROP TRIGGER m3_s0_fail_credit ON kufang.stock_delta; DROP FUNCTION kufang.m3_s0_fail_credit()');
    }
    $posted = ok(request('POST', '/transfers', $body, headers: $key));
    expect($posted['placeIds'])->toBe([uid(Fixture::ROOM), uid(Fixture::SHELF), uid(Fixture::OTHER_ROOM)])
        ->and(array_column($f->native->legs($posted['eventId']), 'qty'))->toBe(['-3', '3', '-2', '2']);
    $rows = onlyRead('/holdings?itemId='.uid(Fixture::PLAIN))['rows'];
    expect(array_column($rows, 'qty', 'placeId'))->toBe([
        uid(Fixture::ROOM) => '2', uid(Fixture::SHELF) => '2', uid(Fixture::OTHER_ROOM) => '3',
    ]);
})->group(NATIVE);

// M3 §B: damaged withdrawals must cite exact earlier arrival portions.
test('repair binds damage arrivals and leaves consumed and fit folds consistent', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '5')));
    $f->native->grant(Fixture::ADMIN, ['damage', 'repair']);
    $endpoints = ['from' => uid(Fixture::ROOM), 'to' => uid(Fixture::ROOM)];
    $damage = ok(request('POST', '/damage', ['lines' => [line(Fixture::PLAIN, '2') + $endpoints]]));
    $arrival = (string) $f->sql('SELECT id FROM stock_delta WHERE event_id = ? AND qty > 0', [$damage['eventId']])[0]['id'];
    $body = ['lines' => [line(Fixture::PLAIN, '1') + $endpoints]];
    deny($f, 'POST', '/repairs', $body, 422, 'ALLOCATION_MISMATCH', '/lines/0/allocations/0/damageFrom');
    $body['lines'][0]['allocations'][0]['damageFrom'] = [['deltaId' => $arrival, 'qty' => '1']];
    $repair = ok(request('POST', '/repairs', $body));
    expect(onlyRead('/events/'.$repair['eventId']))->toEqual($repair);
    expect(balance(Fixture::ROOM)['fit'])->toBe('4')->and(balance(Fixture::ROOM)['damaged'])->toBe('1');
    $body['lines'][0]['qty'] = '2';
    $body['lines'][0]['allocations'][0] = allocation('2') + ['damageFrom' => [['deltaId' => $arrival, 'qty' => '2']]];
    deny($f, 'POST', '/repairs', $body, 409, 'DEPENDENCY', '/lines/0/allocations/0/damageFrom/0');
})->group(NATIVE);

// M3 §C: settle an inactive member's existing allocations with actual receiving place and ordered outcomes.
test('a dated loan keeps origin and loss has no physical leg even for an inactive borrower', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '5')));
    $loan = ok(request('POST', '/loans', checkout(Fixture::ROOM, '3', 310, '2026-10-20')));
    $path = '/loans/'.$loan['eventId'];
    $detail = onlyRead($path);
    expect($detail['dueOn'])->toBe('2026-10-20')->and($detail['allocations'][0]['origin'])->toBe(uid(Fixture::ROOM));
    $f->sql('UPDATE member SET active = false WHERE id = ?', [uid(Fixture::MEMBER)]);
    deny($f, 'POST', '/loans', checkout(Fixture::ROOM, '1', 311), 409, 'DEPENDENCY', '/memberId');
    $trace = ['loanAllocationId' => uid(310), 'memberId' => uid(Fixture::MEMBER),
        'qty' => '1', 'lotId' => null, 'unitId' => null];
    $body = ['lines' => [
        $trace + ['outcome' => 'damaged', 'to' => uid(Fixture::OTHER_ROOM)],
        $trace + ['outcome' => 'lost', 'to' => null],
    ]];
    $early = $body + ['effectiveAt' => BEFORE];
    deny($f, 'POST', '/settlements', $early, 409, 'LOAN_CHRONOLOGY', '/lines/0');
    $result = ok(request('POST', '/settlements', $body));
    expect(onlyRead($path)['allocations'][0]['remaining'])->toBe('1');
    $legs = $f->native->legs($result['eventId']);
    expect(array_column($legs, 'place'))->toBe([uid(Fixture::OTHER_ROOM)])
        ->and(array_column($legs, 'condition'))->toBe(['damaged'])
        ->and(array_column($legs, 'qty'))->toBe(['1']);
    deny($f, 'POST', '/settlements', $body, 409, 'LOAN_REMAINDER', '/lines/1');
})->group(NATIVE);

// M3 §C and D-067 M3-01: zero and blank differ; the entire reviewed scope takes the pinned boundary.
test('count clamps exactly five minutes and confirms zero, blank and selected empty places', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    ok(request('POST', '/receipts', receipt(Fixture::SHELF, qty: '2')));
    $input = ['id' => uid(320)] + countInput(
        [Fixture::OTHER_ROOM, Fixture::SHELF, Fixture::ROOM],
        [target(Fixture::ROOM, '0')],
        '2026-10-15T16:05:00.000000Z',
    );
    $key = key(8304);
    $late = array_replace($input, ['observedAt' => '2026-10-15T16:05:00.000001Z']);
    deny($f, 'POST', '/counts', $late, 422, 'INVALID_TIME', headers: $key);
    $review = ok(request('POST', '/counts', $input, headers: $key));
    expect($review['observedAt'])->toBe(Fixture::NOW)->and(array_column($review['rows'], 'observed'))->toBe(['0', null]);
    $path = '/counts/'.uid(320);
    expect(onlyRead($path))->toEqual($review);
    deny($f, 'GET', $path, null, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    $before = ['reviewDigest' => BAD_DIGEST];
    deny($f, 'POST', $path.'/confirm', $before, 409, 'REVIEW_REQUIRED', '/reviewDigest');
    $result = ok(request('POST', $path.'/confirm', ['reviewDigest' => $review['reviewDigest']], headers: clock(NEXT)));
    expect($result['effectiveAt'])->toBe(Fixture::NOW)
        ->and($result['placeIds'])->toBe([uid(Fixture::ROOM), uid(Fixture::SHELF), uid(Fixture::OTHER_ROOM)]);
    expect(array_column($f->native->legs($result['eventId']), 'qty'))->toBe(['-3']);
    expect(balance(Fixture::SHELF)['fit'])->toBe('2');
    deny($f, 'POST', $path.'/confirm', $before, 409, 'STALE_VERSION');
    deny($f, 'POST', '/receipts', receipt(Fixture::OTHER_ROOM) + ['effectiveAt' => BEFORE], 409, 'COUNT_BOUNDARY');
})->group(NATIVE);

test('a matching count requires count alone and still records a place-wide boundary', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '2')));
    $f->native->grant(Fixture::WEST, ['count'], Fixture::ROOM);
    $id = uid(321);
    $review = ok(request('POST', '/counts', ['id' => $id] + countInput([Fixture::ROOM], [target(Fixture::ROOM, '2')]), Fixture::WEST));
    $before = totals($f);
    $result = ok(request('POST', "/counts/$id/confirm", ['reviewDigest' => $review['reviewDigest']], Fixture::WEST));
    $after = totals($f);
    expect($after['event'])->toBe($before['event'] + 1)->and($after['stock_delta'])->toBe($before['stock_delta'])
        ->and($after['request_receipt'])->toBe($before['request_receipt'] + 1);
    expect($result['placeIds'])->toBe([uid(Fixture::ROOM)]);
    deny($f, 'POST', '/receipts', receipt(Fixture::ROOM) + ['effectiveAt' => BEFORE], 409, 'COUNT_BOUNDARY');
})->group(NATIVE);

// M3 §G: closure is a guarded phase/audit revision, with no ledger effects.
test('native go-live requires a current revision, direct grant and completed opening', function (): void {
    $f = new Intake;
    $path = '/rooms/'.uid(Intake::ROOM).'/go-live';
    $body = ['expectedRevision' => 1];
    deny($f, 'POST', $path, $body, 409, 'STALE_VERSION', actor: Fixture::WEST);
    deny($f, 'POST', $path, ['expectedRevision' => 0], 409, 'ROOM_PHASE');
    $opening = $f->nativeOpening(['roomId' => uid(Intake::ROOM), 'expectedRevision' => 0, 'targets' => []]);
    expect($opening['revision'])->toBe(1);
    deny($f, 'POST', $path, $body, 403, 'FORBIDDEN', actor: Fixture::WEST);
    $before = totals($f);
    $key = key(8305);
    $live = ok(request('POST', $path, $body, headers: $key), 200);
    expect($live['phase'])->toBe('live')->and($live['revision'])->toBe(2);
    expect(totals($f))->toBe(array_replace($before, [
        'request_receipt' => $before['request_receipt'] + 1,
        'retained_reference' => $before['retained_reference'] + 3, // Room and its two covered shelves.
    ]));
    $snapshot = $f->snapshot();
    nativeReplay(request('POST', $path, $body, headers: $key), $live, 200);
    expect($f->snapshot())->toBe($snapshot);
    deny($f, 'POST', '/openings/replace', ['roomId' => uid(Intake::ROOM), 'expectedRevision' => 2, 'targets' => []], 409, 'ROOM_PHASE');
})->group(NATIVE);

test('M3 §C stage 5 checks a zero-net revision change before the digest and honors session loss', function (): void {
    $f = new Intake;
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '2')));
    ok(request('POST', '/receipts', receipt(Fixture::SHELF, qty: '2')));
    $id = uid(401);
    $review = ok(request('POST', '/counts', ['id' => $id] + countInput([Fixture::ROOM, Fixture::SHELF], [target(Fixture::ROOM, '2')])));
    $body = transfer(Fixture::ROOM, Fixture::SHELF, '1');
    $body['lines'][] = transfer(Fixture::SHELF, Fixture::ROOM, '1')['lines'][0];
    $transfer = ok(request('POST', '/transfers', $body));
    expect(array_column($f->native->legs($transfer['eventId']), 'qty'))->toBe(['-1', '1', '1', '-1']);
    expect(balance(Fixture::ROOM)['fit'])->toBe('4')->and(balance(Fixture::SHELF)['fit'])->toBe('2');
    $path = "/counts/$id/confirm";
    deny($f, 'POST', $path, ['reviewDigest' => BAD_DIGEST], 409, 'REVIEW_REQUIRED');
    deny($f, 'POST', $path, ['reviewDigest' => $review['reviewDigest']], 409, 'REVIEW_REQUIRED');
    ok(request('DELETE', '/session'), 200);
    deny($f, 'POST', $path, ['reviewDigest' => $review['reviewDigest']], 401, 'UNAUTHENTICATED');
})->group(NATIVE);
