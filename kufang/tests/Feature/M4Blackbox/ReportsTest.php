<?php

namespace Tests\Feature\M4Blackbox;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Support.php';

// M4 §§A–B, REP-03. Compute expected rows from the public posting sequence.
test('reconciliation balances each physical key, including a matched count and a count to zero', function (): void {
    $fixture = seed();
    weightedItem($fixture);
    post('/receipts', receipt(A, qty: '10'), BASELINE);
    post('/receipts', ['lines' => [
        line(WEIGHT, '1.234567', entryUnit: 'm4kg') + ['to' => uid(A)],
    ]], BASELINE);
    post('/transfers', ['lines' => [
        line(ITEM, '4') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]], '2026-10-15T13:00:00.000000Z');

    $matched = countAt(410, [observation(B, '4')], [B], '2026-10-15T14:00:00.000000Z');
    $zero = countAt(411, [observation(A, '0')], [A], '2026-10-15T14:15:00.000000Z');
    post('/receipts', receipt(B, qty: '2'), '2026-10-15T15:00:00.000000Z');

    $period = ['from' => '2026-10-15', 'through' => '2026-10-15'];
    $columns = ['opening', 'incoming', 'outgoing', 'adjustments', 'closing'];
    $path = '/browse/reconciliation';
    $before = get('/balances', ['placeId' => uid(A), 'itemId' => uid(ITEM)]);
    $overall = get($path, $period);
    expect(quantities($overall['totals']))->toEqual([
        'm2ea' => array_combine($columns, ['10', '6', '4', '-6', '6']),
        'm4kg' => array_combine($columns, ['1.234567', '0', '0', '0', '1.234567']),
    ]);

    foreach ([A => ['10', '0', '4', '-6', '0'], B => ['0', '6', '0', '0', '6']] as $place => $values) {
        $local = get($path, $period + ['placeId' => uid($place), 'itemId' => uid(ITEM)]);
        expect($local['rows'])->toHaveCount(1);
        expect($local['rows'][0]['cells'])->toMatchArray(array_combine($columns, $values));
        expect(quantities($local['totals'])['m2ea'])->toEqual(array_combine($columns, $values));
    }

    $counts = get('/browse/counts', $period);
    expect($counts['totals'])->toMatchArray(['rowCount' => '2', 'recordCount' => '2', 'lineCount' => '2']);
    $rows = array_column(array_column($counts['rows'], 'cells'), null, 'recordId');
    expect($rows[$matched['eventId']])->toMatchArray(['lineCount' => '1', 'difference' => '0']);
    expect($rows[$zero['eventId']])->toMatchArray(['lineCount' => '1', 'difference' => '-6']);
    expect(quantities($counts['totals'])['m2ea']['difference'])->toBe('-6');

    error(request('GET', path($path, $period + ['kind' => 'receipt'])), 422, 'INVALID_FIELD', '/kind');
    error(request('GET', path($path, ['from' => '2026-10-16']), headers: clock()), 422, 'INVALID_TIME', '/from');
    expect(get('/balances', ['placeId' => uid(A), 'itemId' => uid(ITEM)]))->toEqual($before);
})->group(GROUP);

test('commissioning replacement is a signed adjustment within the period', function (): void {
    $fixture = seed();
    $fixture->grant(ADMIN, ['commission']);
    $room = Fixture::COMMISSIONING;
    post('/openings/replace', ['roomId' => uid($room), 'expectedRevision' => 0,
        'targets' => [observation($room, '5')]], BASELINE);
    post('/openings/replace', ['roomId' => uid($room), 'expectedRevision' => 1,
        'targets' => [observation($room, '3')]]);

    $report = get('/browse/reconciliation', ['from' => '2026-10-15', 'placeId' => uid($room)]);
    expect($report['rows'])->toHaveCount(1);
    $expected = ['opening' => '5', 'incoming' => '0', 'outgoing' => '0', 'adjustments' => '-2', 'closing' => '3'];
    expect($report['rows'][0]['cells'])->toMatchArray($expected);
    expect(quantities($report['totals'])['m2ea'])->toEqual($expected);
    error(request('GET', path('/browse/reconciliation', ['placeId' => uid($room)]), actor: EAST), 404, 'NOT_FOUND');
})->group(GROUP);

// M4 §§A–B. Each allocation counts once even when both physical legs are included.
test('two-line transfers count touched stock once and keep cross-scope documents opaque', function (): void {
    $fixture = seed();
    weightedItem($fixture);
    post('/receipts', receipt(A, qty: '10'), BASELINE);
    post('/receipts', ['lines' => [line(WEIGHT, '2.5', entryUnit: 'm4kg') + ['to' => uid(A)]]], BASELINE);
    $event = post('/transfers', ['lines' => [
        line(ITEM, '4') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
        line(WEIGHT, '1.125', entryUnit: 'm4kg') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]])['eventId'];
    $path = '/browse/movements';
    $filter = ['kind' => 'transfer'];
    $full = get($path, $filter);
    expect($full['rows'])->toHaveCount(1);
    expect($full['rows'][0]['cells']['recordId'])->toBe($event);
    expect($full['totals'])->toMatchArray(['recordCount' => '1', 'lineCount' => '2']);
    expect(quantities($full['totals']))->toEqual([
        'm2ea' => ['touched' => '4', 'netAvailable' => '0'],
        'm4kg' => ['touched' => '1.125', 'netAvailable' => '0'],
    ]);

    foreach (['records', 'lines'] as $layout) {
        $selection = get($path, $filter + ['layout' => $layout, 'itemId' => uid(ITEM), 'placeId' => uid(A)]);
        expect($selection['rows'])->toHaveCount(1);
        expect($selection['totals'])->toMatchArray(['recordCount' => '1', 'lineCount' => '1']);
        expect(quantities($selection['totals']))->toEqual(['m2ea' => ['touched' => '4', 'netAvailable' => '-4']]);
        $hidden = get($path, $filter + ['layout' => $layout], WEST);
        expect($hidden['rows'])->toBe([]);
        expect($hidden['totals'])->toMatchArray(['rowCount' => '0', 'recordCount' => '0', 'lineCount' => '0']);
    }
    $local = get('/browse/reconciliation', ['placeId' => uid(A), 'from' => '2026-10-15'], WEST);
    expect(quantities($local['totals'])['m2ea'])->toMatchArray(['outgoing' => '4', 'incoming' => '0', 'closing' => '6']);
    expect(json_encode($local, JSON_THROW_ON_ERROR))->not->toContain(uid(B), 'M2 place '.B);
    error(request('GET', path($path, $filter + ['placeId' => uid(B)]), actor: WEST), 404, 'NOT_FOUND');
})->group(GROUP);

// M4 §B, REP-02. October site time is UTC−04:00 in America/New_York.
test('historical cutoff folds loans and damage at the instant and expiry at site midnight', function (): void {
    $fixture = seed();
    $fixture->grant(ADMIN, ['damage', 'repair']);
    post('/receipts', receipt(A, qty: '10'), BASELINE);
    post('/lots', lot(421, '2026-10-15', '2026-10-15'), BASELINE);
    post('/receipts', receipt(A, LOT_ITEM, '3', [allocation('3', 421)]), BASELINE);

    $instant = '2026-10-15T14:00:00.000000Z';
    $justBefore = '2026-10-15T13:59:59.999999Z';
    $later = '2026-10-15T15:00:00.000000Z';
    $checkout = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'dueOn' => '2026-10-15', 'lines' => [
        line(ITEM, '3') + ['from' => uid(A), 'loanAllocationIds' => [uid(422)]],
    ]], $instant);
    $endpoint = ['from' => uid(A), 'to' => uid(A)];
    post('/damage', ['lines' => [line(ITEM, '2') + $endpoint]], $instant);
    $arrival = get('/damage/pending', ['placeId' => uid(A)])['rows'][0]['arrivalDeltaId'];

    $loanTrace = ['loanAllocationId' => uid(422), 'memberId' => uid(Fixture::MEMBER), 'lotId' => null, 'unitId' => null];
    post('/settlements', ['lines' => [
        $loanTrace + ['qty' => '2', 'outcome' => 'returned', 'to' => uid(A)],
        $loanTrace + ['qty' => '1', 'outcome' => 'lost', 'to' => null],
    ]], $later);
    post('/repairs', ['lines' => [
        line(ITEM, '2', [allocation('2') + ['damageFrom' => [['deltaId' => $arrival, 'qty' => '2']]]]) + $endpoint,
    ]], $later);

    $subject = ['placeId' => uid(A), 'itemId' => uid(ITEM)];
    foreach ([
        $justBefore => ['10', '0', '0', '10'],
        $instant => ['5', '3', '2', '10'],
        $later => ['9', '0', '0', '9'],
    ] as $asOf => $expected) {
        $historic = get('/browse/stock', $subject + ['asOf' => $asOf]);
        expect($historic['asOf'])->toBe($asOf);
        expect($historic['rows'][0]['cells'])->toMatchArray(
            array_combine(['available', 'loaned', 'damaged', 'total'], $expected)
        );
    }

    $loanPath = '/browse/loans';
    expect(get($loanPath, $subject + ['asOf' => $justBefore])['rows'])->toBe([]);
    $loan = get($loanPath, $subject + ['asOf' => $instant]);
    expect($loan['rows'])->toHaveCount(1);
    expect($loan['rows'][0]['cells'])->toMatchArray(['recordId' => $checkout['eventId'], 'outstanding' => '3']);
    expect(get($loanPath, $subject + ['asOf' => $later])['rows'])->toBe([]);
    expect(get($loanPath, $subject + ['asOf' => $later, 'state' => 'settled'])['rows'][0]['cells'])
        ->toMatchArray(['outstanding' => '0']);
    expect(get('/browse/damage', $subject + ['asOf' => $instant])['rows'][0]['cells']['damaged'])->toBe('2');
    expect(get('/browse/damage', $subject + ['asOf' => $later])['rows'])->toBe([]);
    $physical = get('/browse/reconciliation', $subject + ['from' => '2026-10-15', 'asOf' => $later]);
    expect(quantities($physical['totals'])['m2ea'])->toEqual([
        'opening' => '10', 'incoming' => '6', 'outgoing' => '7', 'adjustments' => '0', 'closing' => '9',
    ]);

    $expiry = '/browse/expiry';
    $lotScope = ['placeId' => uid(A), 'itemId' => uid(LOT_ITEM), 'lotId' => uid(421)];
    $day = get($expiry, $lotScope + ['asOfDay' => '2026-10-15', 'expiry' => 'valid'], time: LATER);
    expect($day['asOf'])->toBe('2026-10-16T03:59:59.999999Z');
    expect($day['rows'][0]['cells']['onHand'])->toBe('3');
    $midnight = $lotScope + ['asOf' => '2026-10-16T04:00:00.000000Z'];
    expect(get($expiry, $midnight + ['expiry' => 'valid'], time: LATER)['rows'])->toBe([]);
    expect(get($expiry, $midnight + ['expiry' => 'expired'], time: LATER)['rows'][0]['cells']['onHand'])->toBe('3');
    error(request('GET', path($expiry, $midnight), headers: clock()), 422, 'INVALID_TIME', '/asOf');
    error(request('GET', path($expiry, $lotScope), actor: EAST), 404, 'NOT_FOUND');
})->group(GROUP);
