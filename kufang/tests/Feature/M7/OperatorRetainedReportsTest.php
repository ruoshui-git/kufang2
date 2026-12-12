<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\countAt;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\observation;
use function Tests\Feature\M4Blackbox\pageProps;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\quantities;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('loan history seeks exact repeated coordinates on one allocation and preserves the whole settlement fence', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '10'), BASELINE);
    $member = uid(Fixture::MEMBER);
    $first = uid(1821);
    $other = uid(1822);
    $checkout = post('/loans', ['memberId' => $member, 'lines' => [
        line(ITEM, '5') + ['from' => uid(A), 'loanAllocationIds' => [$first]],
    ]], BASELINE)['eventId'];
    $otherCheckout = post('/loans', ['memberId' => $member, 'lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'loanAllocationIds' => [$other]],
    ]], BASELINE)['eventId'];
    $settlement = post('/settlements', ['lines' => [
        ['loanAllocationId' => $first, 'memberId' => $member, 'qty' => '1', 'outcome' => 'returned', 'to' => uid(A)],
        ['loanAllocationId' => $other, 'memberId' => $member, 'qty' => '2', 'outcome' => 'lost'],
        ['loanAllocationId' => $first, 'memberId' => $member, 'qty' => '2', 'outcome' => 'damaged', 'to' => uid(B)],
    ]])['eventId'];
    $history = '/operator/loans/'.$checkout.'/history';
    $page = get($history, ['limit' => '1']);
    expect($page['rows'][0])->toMatchArray(['eventId' => $settlement, 'lineNo' => 1, 'allocationNo' => 1,
        'allocationId' => $first, 'kind' => 'returned', 'quantity' => '1', 'baseUnit' => 'm2ea',
        'trackedUnitId' => null, 'href' => '/events/'.$settlement]);
    $next = get($history, ['limit' => '1', 'cursor' => $page['nextCursor']]);
    expect($next['rows'][0])->toMatchArray(['eventId' => $settlement, 'lineNo' => 3,
        'allocationId' => $first, 'kind' => 'damaged', 'quantity' => '2'])
        ->and($next['nextCursor'])->toBeNull();
    expect(get('/operator/loans/'.$otherCheckout.'/history')['rows'][0])
        ->toMatchArray(['lineNo' => 2, 'allocationId' => $other, 'kind' => 'lost', 'quantity' => '2']);
    expect(get($history, actor: Fixture::WEST)['rows'])->toBe([]);
    error(request('GET', path($history, ['cursor' => 'forged']), actor: Fixture::EAST), 404, 'NOT_FOUND');
    error(request('GET', path($history, ['cursor' => $page['nextCursor']]), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/cursor');
});

test('loan history retains both recovery paths and their inverse coordinates', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['recover_custody']);
    $member = uid(Fixture::MEMBER);
    $checkoutLines = [];
    foreach ([1831 => 1841, 1832 => 1842] as $unit => $allocationId) {
        post('/units/tracked', ['id' => uid($unit), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'M7 HISTORY '.$unit], BASELINE);
        $allocations = [allocation('1', unit: $unit)];
        post('/receipts', receipt(A, Fixture::SERIAL, '1', $allocations), BASELINE);
        $checkoutLines[] = line(Fixture::SERIAL, '1', $allocations) + ['from' => uid(A), 'loanAllocationIds' => [uid($allocationId)]];
    }
    $checkout = post('/loans', ['memberId' => $member, 'lines' => $checkoutLines], BASELINE)['eventId'];
    $lost = post('/settlements', ['lines' => [
        ['loanAllocationId' => uid(1842), 'memberId' => $member, 'qty' => '1', 'unitId' => uid(1832), 'outcome' => 'lost'],
    ]])['eventId'];
    $onLoan = post('/custody-recoveries', [
        'unitId' => uid(1831), 'loanAllocationId' => uid(1841), 'sourceEventId' => $checkout,
        'fromState' => 'on_loan', 'to' => uid(A), 'condition' => 'fit', 'reason' => 'Synthetic on-loan recovery',
    ])['eventId'];
    $lostRecovery = post('/custody-recoveries', [
        'unitId' => uid(1832), 'loanAllocationId' => uid(1842), 'sourceEventId' => $lost,
        'fromState' => 'lost', 'to' => uid(A), 'condition' => 'fit', 'reason' => 'Synthetic lost recovery',
    ])['eventId'];
    $reverse = post('/events/'.$lostRecovery.'/corrections', ['mode' => 'reverse', 'reason' => 'Synthetic inverse'])['eventId'];
    $onLoanReverse = post('/events/'.$onLoan.'/corrections', ['mode' => 'reverse', 'reason' => 'Synthetic inverse'])['eventId'];
    $rows = get('/operator/loans/'.$checkout.'/history')['rows'];
    expect(array_column($rows, 'eventId'))->toBe([$onLoanReverse, $reverse, $lostRecovery, $onLoan, $lost])
        ->and(array_column($rows, 'kind'))->toBe(['reverse', 'reverse', 'recovered_by_staff', 'recovered_by_staff', 'lost'])
        ->and(array_column($rows, 'quantity'))->toBe(['1', '1', '1', '1', '1'])
        ->and(array_column($rows, 'allocationId'))->toBe([uid(1841), uid(1842), uid(1842), uid(1841), uid(1842)])
        ->and(array_column($rows, 'trackedUnitId'))->toBe([uid(1831), uid(1832), uid(1832), uid(1831), uid(1832)]);
    post('/settlements', ['lines' => [
        ['loanAllocationId' => uid(1841), 'memberId' => $member, 'qty' => '1', 'unitId' => uid(1831),
            'outcome' => 'returned', 'to' => uid(B)],
    ]]);
    error(request('GET', '/operator/loans/'.$checkout.'/history', actor: Fixture::WEST), 404, 'NOT_FOUND');
});

test('operator counts project signed matched observations and preserve no-change confirmations', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '5'), BASELINE);
    post('/receipts', receipt(B, qty: '4'), BASELINE);
    $changed = countAt(1851, [observation(A, '8'), observation(B, '2')], [A, B], '2026-10-15T14:00:00.000000Z')['eventId'];
    $matched = countAt(1852, [observation(A, '8')], [A], '2026-10-15T15:00:00.000000Z')['eventId'];
    $query = ['profile' => 'operator', 'columns' => 'recordId,lineCount,difference,increase,decrease'];
    $result = get('/browse/counts', $query);
    expect(array_column(array_column($result['rows'], 'cells'), 'recordId'))->toBe([$matched, $changed])
        ->and($result['rows'][0]['cells'])->toMatchArray(['increase' => '0', 'decrease' => '0', 'difference' => '0'])
        ->and(quantities($result['totals'])['m2ea'])->toBe(['difference' => '1', 'increase' => '3', 'decrease' => '2'])
        ->and(array_column($result['rows'][0]['operator']['links'], 'href'))->toContain('/counts/'.uid(1852));
    $local = get('/browse/counts', $query + ['placeId' => uid(B), 'q' => $changed, 'searchFields' => 'record']);
    expect($local['rows'][0]['cells'])->toMatchArray(['lineCount' => '1', 'difference' => '-2', 'increase' => '0', 'decrease' => '2']);
    $west = get('/browse/counts', $query, Fixture::WEST);
    expect(array_column(array_column($west['rows'], 'cells'), 'recordId'))->toBe([$matched])
        ->and(array_column($west['rows'][0]['operator']['links'], 'href'))->not->toContain('/counts/'.uid(1852));
    expect(get('/browse/counts')['totals']['byUnit'][0]['quantities'])->toBe(['difference' => '1']);
});

test('operator activity details use pinned authorized movement and outstanding checkout drill-downs', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    post('/activities/types', ['id' => uid(1860), 'label' => 'Synthetic type', 'position' => 0, 'active' => true]);
    $activity = uid(1861);
    post('/activities', ['id' => $activity, 'label' => 'Synthetic activity', 'typeId' => uid(1860),
        'startsOn' => '2026-10-14', 'endsOn' => '2026-10-15', 'archived' => false, 'placeIds' => [uid(A), uid(B)]]);
    post('/receipts', receipt(A, qty: '3') + ['activityId' => $activity], BASELINE);
    post('/receipts', receipt(B, qty: '2') + ['activityId' => $activity], BASELINE);
    $checkout = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'loanAllocationIds' => [uid(1862)]],
    ]])['eventId'];
    $endpoint = '/operator/activities/'.$activity;
    $detail = get($endpoint, ['placeId' => uid(A)], Fixture::WEST);
    $kinds = array_column($detail['movementKinds'], null, 'kind');
    expect($detail['activity'])->toMatchArray(['id' => $activity, 'typeLabel' => 'Synthetic type'])
        ->and($kinds['receipt']['count'])->toBe('1')
        ->and($kinds['checkout']['count'])->toBe('1')
        ->and($kinds['issue']['count'])->toBe('0')
        ->and($detail['outstandingLoans']['recordCount'])->toBe('1');
    $drillDown = pageProps($detail['outstandingLoans']['href'], actor: Fixture::WEST)['data'];
    expect($drillDown['asOf'])->toBe($detail['asOf'])->and($drillDown['totals'])->toBe($detail['outstandingLoans']['totals'])
        ->and($drillDown['rows'][0]['id'])->toBe($checkout);
    error(request('GET', path($endpoint, ['placeId' => uid(B)]), actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('GET', path($endpoint, ['from' => '2026-10-16', 'through' => '2026-10-15']), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/through');
    error(request('GET', '/browse/activities?profile=operator&q=activity'), 422, 'INVALID_FIELD', '/q');
    $fixture->sql('DELETE FROM activity_place WHERE activity_id = ? AND place_id = ?', [$activity, uid(A)]);
    $hiddenGroup = ['profile' => 'operator', 'groupBy' => 'activity,siteMonth'];
    $loan = get('/browse/loans', $hiddenGroup + ['columns' => 'recordId,activity'], Fixture::WEST);
    expect($loan['rows'][0]['cells'])->toBe(['recordId' => $checkout, 'activity' => null])
        ->and($loan['operator']['prefixGroups'])->toBe([])
        ->and(array_column($loan['rows'][0]['operator']['links'], 'href'))->toBe(['/loans/'.$checkout]);
    expect(get('/browse/movements', $hiddenGroup, Fixture::WEST)['rows'])->toBe([]);
    error(request('GET', path('/browse/loans', ['profile' => 'operator', 'activityId' => $activity]), actor: Fixture::WEST), 404, 'NOT_FOUND');
    grants(Fixture::WEST, []);
    error(request('GET', $endpoint, actor: Fixture::WEST), 404, 'NOT_FOUND');
});
