<?php

namespace Tests\Feature\M3LoansCounts;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;
use function Tests\Feature\M3Blackbox\checkout;
use function Tests\Feature\M3Blackbox\countInput;
use function Tests\Feature\M3Blackbox\createDraft;
use function Tests\Feature\M3Blackbox\deny;
use function Tests\Feature\M3Blackbox\onlyRead;
use function Tests\Feature\M3Blackbox\transfer;
use function Tests\Feature\M5Blackbox\target;

require_once __DIR__.'/../M3Blackbox/Support.php';

/** @return array<string,mixed> */
function pageProps(string $url, string $component, int $actor = Fixture::ADMIN): array
{
    [$status, $body, $headers] = \sendRaw('GET', $url, actor: $actor, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(200, $body)
        ->and(strtolower(implode("\n", $headers)))->toMatch('/^cache-control: [^\n]*\bprivate\b/m')
        ->toMatch('/^cache-control: [^\n]*\bno-store\b/m');
    $page = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    expect($page['component'])->toBe($component);

    return $page['props'];
}

/** @return array<string,mixed> */
function settlement(int $id, string $qty, ?int $to = Fixture::ROOM, ?int $unit = null, string $outcome = 'returned', int $member = Fixture::MEMBER): array
{
    return ['loanAllocationId' => uid($id), 'memberId' => uid($member), 'qty' => $qty,
        'lotId' => null, 'unitId' => $unit === null ? null : uid($unit),
        'outcome' => $outcome, 'to' => $to === null ? null : uid($to)];
}

test('checkout pages pin visible member and activity filters, paginate in event order and reflect inverses', function (): void {
    $fixture = new Intake;
    $fixture->sql("INSERT INTO member (id,display_name) VALUES (?,'Synthetic second borrower')", [uid(601)]);
    $fixture->sql("INSERT INTO activity_type (id,label,position,active) VALUES (?,'Synthetic activity type',0,true)", [uid(602)]);
    $fixture->sql("INSERT INTO activity (id,type_id,label,archived) VALUES (?,?,'Synthetic activity',false)", [uid(603), uid(602)]);
    $fixture->sql('INSERT INTO activity_place (activity_id,place_id) VALUES (?,?)', [uid(603), uid(Fixture::ROOM)]);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '6')));
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, qty: '2')));
    $first = ok(request('POST', '/loans', checkout(Fixture::ROOM, '2', 604, '2026-12-01') + ['activityId' => uid(603)]))['eventId'];
    $second = ok(request('POST', '/loans', array_replace(checkout(Fixture::ROOM, '2', 605), ['memberId' => uid(601)])))['eventId'];
    $hidden = ok(request('POST', '/loans', checkout(Fixture::OTHER_ROOM, '1', 606)))['eventId'];
    $list = '/loans?limit=1';
    $page = onlyRead($list, Fixture::WEST);
    expect($page['rows'])->toBe([['checkoutId' => $second, 'memberId' => uid(601), 'activity' => null, 'dueOn' => null, 'status' => 'outstanding']])
        ->and($page['nextCursor'])->not->toBeNull();
    $next = $list.'&cursor='.urlencode($page['nextCursor']);
    expect(array_column(onlyRead($next, Fixture::WEST)['rows'], 'checkoutId'))->toBe([$first]);
    deny($fixture, 'GET', $next, null, 422, 'INVALID_FIELD', '/cursor', actor: Fixture::EAST);
    deny($fixture, 'GET', $next.'&status=all', null, 422, 'INVALID_FIELD', '/cursor', actor: Fixture::WEST);
    deny($fixture, 'GET', '/loans?placeId='.uid(Fixture::OTHER_ROOM), null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    deny($fixture, 'GET', '/loans?activityId='.uid(603), null, 404, 'NOT_FOUND', actor: Fixture::EAST);
    $filtered = onlyRead('/loans?memberId='.uid(Fixture::MEMBER).'&activityId='.uid(603).'&placeId='.uid(Fixture::ROOM), Fixture::WEST);
    expect($filtered['rows'][0]['dueOn'])->toBe('2026-12-01')
        ->and($filtered['rows'][0]['activity'])->toBe(['id' => uid(603), 'label' => 'Synthetic activity'])
        ->and(array_column($filtered['rows'], 'checkoutId'))->toBe([$first]);
    deny($fixture, 'GET', '/loans/'.$hidden, null, 404, 'NOT_FOUND', actor: Fixture::WEST);

    $part = ok(request('POST', '/settlements', ['lines' => [settlement(605, '1', member: 601), settlement(604, '2')]]))['eventId'];
    $detail = pageProps('/loans/'.$first, 'LoanDetail', Fixture::WEST);
    expect($detail['data']['allocations'][0]['remaining'])->toBe('0')
        ->and(array_column($detail['loanContext']['settlements'], 'eventId'))->toBe([$part]);
    $settlementRecord = onlyRead('/events/'.$part.'/record', Fixture::WEST);
    expect(array_map(static fn ($line) => $line['allocations'][0]['loan']['checkoutId'], $settlementRecord['lines']))->toBe([$second, $first]);
    expect(array_column(onlyRead('/loans?status=settled', Fixture::WEST)['rows'], 'checkoutId'))->toBe([$first]);
    deny($fixture, 'POST', '/events/'.$first.'/corrections', ['mode' => 'reverse', 'reason' => 'Synthetic inverse'], 409, 'DEPENDENCY');
    reverse($part);
    expect(onlyRead('/loans/'.$first, Fixture::WEST)['allocations'][0]['remaining'])->toBe('2')
        ->and(onlyRead('/loans?status=settled', Fixture::WEST)['rows'])->toBe([]);
})->group('m3-s2');

test('eligible allocations allow an inactive borrower and suppress hidden checkout and hidden serial identities', function (): void {
    $fixture = new Intake;
    $fixture->native->grant(Fixture::WEST, ['lend', 'settle', 'count', 'backdate'], Fixture::WEST_TEMPLE);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3')));
    ok(request('POST', '/receipts', receipt(Fixture::OTHER_ROOM, qty: '3')));
    $mixed = checkout(Fixture::ROOM, '1', 610);
    $mixed['lines'][] = checkout(Fixture::OTHER_ROOM, '1', 611)['lines'][0];
    $checkoutId = ok(request('POST', '/loans', $mixed))['eventId'];
    $fixture->sql('UPDATE member SET active = false WHERE id = ?', [uid(Fixture::MEMBER)]);
    $eligible = onlyRead('/loans/eligible?q=fixture', Fixture::WEST);
    expect(array_column($eligible['rows'], 'id'))->toBe([uid(610)])
        ->and($eligible['rows'][0]['checkoutId'])->toBeNull()
        ->and($eligible['rows'][0]['memberId'])->toBe(uid(Fixture::MEMBER));
    deny($fixture, 'GET', '/loans/eligible?allocationId='.uid(611), null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    deny($fixture, 'GET', '/loans/'.$checkoutId, null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    ok(request('POST', '/settlements', ['lines' => [settlement(610, '1')]], Fixture::WEST));
    expect(onlyRead('/loans/eligible?allocationId='.uid(610), Fixture::WEST)['rows'][0]['eligible'])->toBeFalse()
        ->and(onlyRead('/loans/eligible', Fixture::WEST)['rows'])->toBe([]);
    deny($fixture, 'POST', '/loans', checkout(Fixture::ROOM, '1', 612), 409, 'DEPENDENCY', '/memberId');
    $fixture->sql('UPDATE member SET active = true WHERE id = ?', [uid(Fixture::MEMBER)]);

    ok(request('POST', '/units/tracked', ['id' => uid(613), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'S2-TEST-SERIAL']));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, '1', [allocation('1', unit: 613)])));
    $review = ok(request('POST', '/counts', countInput([Fixture::ROOM], [target(Fixture::ROOM, '2', Fixture::PLAIN)]) + ['id' => uid(614)], Fixture::WEST));
    $serialLoan = ok(request('POST', '/loans', ['memberId' => uid(Fixture::MEMBER), 'lines' => [
        line(Fixture::SERIAL, '1', [allocation('1', unit: 613)]) + ['from' => uid(Fixture::ROOM), 'loanAllocationIds' => [uid(615)]],
    ]]))['eventId'];
    expect(onlyRead('/loans/eligible?allocationId='.uid(615), Fixture::WEST)['rows'][0]['assetTag'])->toBe('S2-TEST-SERIAL');
    ok(request('POST', '/settlements', ['lines' => [settlement(615, '1', Fixture::OTHER_ROOM, 613)]]));
    deny($fixture, 'GET', '/counts/'.$review['id'], null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    deny($fixture, 'GET', '/loans/eligible?allocationId='.uid(615), null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    deny($fixture, 'GET', '/loans/'.$serialLoan, null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    expect(array_column(onlyRead('/loans?status=all', Fixture::WEST)['rows'], 'checkoutId'))->not->toContain($serialLoan);
})->group('m3-s2');

test('count holdings page an explicit cutoff, keep the complete review scope and require a new draft version after basis changes', function (): void {
    $fixture = new Intake;
    $fixture->native->grant(Fixture::WEST, ['count', 'backdate'], Fixture::WEST_TEMPLE);
    $fixture->native->place(622, Fixture::WEST_TEMPLE, 'room');
    $fixture->native->place(623, Fixture::WEST_TEMPLE, 'room');
    $early = '2026-10-15T15:50:00.000000Z';
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '3') + ['effectiveAt' => $early]));
    ok(request('POST', '/receipts', receipt(Fixture::SHELF, qty: '2') + ['effectiveAt' => $early]));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '1')));
    $path = '/counts/holdings?'.http_build_query(['placeIds' => uid(Fixture::ROOM).','.uid(Fixture::SHELF).','.uid(622), 'limit' => 1, 'observedAt' => $early]);
    $page = onlyRead($path, Fixture::WEST);
    expect($page['rows'][0]['qty'])->toBe('3')
        ->and($page['observedAt'])->toBe($early);
    $next = '&cursor='.urlencode($page['nextCursor']);
    expect(onlyRead($path.$next, Fixture::WEST)['rows'][0]['qty'])->toBe('2');
    deny($fixture, 'GET', $path.$next.'&placeId='.uid(Fixture::ROOM), null, 422, 'INVALID_FIELD', '/cursor', actor: Fixture::WEST);
    deny($fixture, 'GET', '/counts/holdings?placeIds='.uid(Fixture::OTHER_ROOM), null, 404, 'NOT_FOUND', actor: Fixture::WEST);
    deny($fixture, 'GET', '/counts/holdings?placeIds='.uid(Fixture::OTHER_ROOM), null, 403, 'FORBIDDEN', actor: Fixture::EAST);
    deny($fixture, 'GET', '/counts/holdings?placeIds='.uid(Fixture::OTHER_ROOM).'&unitId='.uid(624), null, 404, 'NOT_FOUND', actor: Fixture::EAST);
    $future = '/counts/holdings?placeIds='.uid(Fixture::ROOM).'&observedAt=';
    expect(onlyRead($future.'2026-10-15T16%3A05%3A00.000000Z')['observedAt'])->toBe(Fixture::NOW);
    deny($fixture, 'GET', $future.'2026-10-15T16%3A05%3A00.000001Z', null, 422, 'INVALID_TIME');

    $input = countInput([Fixture::ROOM, Fixture::SHELF, 622, 623], [
        target(Fixture::ROOM, '4', Fixture::PLAIN), target(Fixture::SHELF, '0', Fixture::PLAIN) + ['reason' => 'Synthetic missing'],
        target(622, '2', Fixture::PLAIN) + ['reason' => 'Synthetic found'],
    ]);
    $draft = createDraft(620, 'count', $input);
    $review = ok(request('POST', '/drafts/'.$draft['id'].'/review', ['expectedVersion' => 1]));
    $url = '/counts/'.$review['countId'];
    $props = pageProps($url, 'CountReview');
    expect(array_column($props['countContext']['places'], 'id'))->toBe($input['placeIds'])
        ->and($props['countContext']['binding'])->toBe(['id' => $draft['id'], 'version' => 1, 'current' => true])
        ->and($props['countContext']['unchanged'])->toBe(1)
        ->and($props['countContext']['differences'])->toBe(['0', '-2', '2'])
        ->and($props['countContext']['summaries'])->toBe([['baseUnit' => 'm2ea', 'increases' => '2', 'decreases' => '2', 'net' => '0', 'touched' => '4']]);
    deny($fixture, 'GET', $url, null, 404, 'NOT_FOUND', actor: Fixture::OTHER_ADMIN);
    ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::SHELF, '1')));
    deny($fixture, 'POST', $url.'/confirm', ['reviewDigest' => $review['reviewDigest']], 409, 'REVIEW_REQUIRED');
    ok(request('PUT', '/drafts/'.$draft['id'], ['expectedVersion' => 1, 'input' => $input]), 200);
    deny($fixture, 'POST', $url.'/confirm', ['reviewDigest' => $review['reviewDigest']], 409, 'STALE_VERSION');
    $fresh = ok(request('POST', '/drafts/'.$draft['id'].'/review', ['expectedVersion' => 2]));
    expect($fresh['countId'])->not->toBe($review['countId']);
})->group('m3-s2');
