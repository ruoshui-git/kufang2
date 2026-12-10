<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LOT_ITEM;
use const Tests\Feature\M4Blackbox\NOW;

use App\Domain\Access\Access;
use App\Domain\Loans\LoanBrowse;
use App\Domain\Operator\OperatorPicker;
use App\Domain\Shared\Store;
use Illuminate\Support\Str;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

uses(ProjectionTestCase::class);

const PICKER = '/operator/picker';

test('R13 stockless receipt uses native entry units and fences picker cursors', function (): void {
    seed();
    $read = ['mode' => 'receipt', 'itemId' => uid(ITEM)];
    $page = get(PICKER, $read, Fixture::WEST);
    expect($page['rows'])->toHaveCount(1)
        ->and($page['rows'][0])->toMatchArray([
            'key' => uid(ITEM), 'place' => null, 'remaining' => null,
            'entryUnits' => ['m2ea'], 'eligibility' => 'direct',
        ]);
    expect(get(PICKER, $read + ['placeId' => uid(Fixture::COMMISSIONING)], Fixture::WEST)['rows'])->toBe([]);
    error(request('GET', path(PICKER, $read + ['placeId' => uid(B)]), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');

    $actor = Fixture::GRANTEE;
    grants($actor, [0 => ['catalog_read'], A => ['read', 'receipt']]);
    $query = ['mode' => 'receipt', 'limit' => '1'];
    $first = get(PICKER, $query, $actor);
    expect($first['nextCursor'])->toBeString();
    $second = get(PICKER, $query + ['cursor' => $first['nextCursor']], $actor);
    expect($second['rows'][0]['key'])->not->toBe($first['rows'][0]['key']);
    grants($actor, [0 => ['catalog_read'], A => ['read']]);
    error(request('GET', path(PICKER, $query + ['cursor' => $first['nextCursor']]), actor: $actor, headers: clock()), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', path(PICKER, $read + ['placeId' => uid(A)]), actor: $actor, headers: clock()), 403, 'FORBIDDEN');
});

test('R13 exact outward sources distinguish hidden, denied and depleted holdings', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['damage']);
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '1'), BASELINE);
    post('/damage', ['lines' => [line(ITEM, '3') + ['from' => uid(A), 'to' => uid(A)]]], BASELINE);
    $actor = Fixture::GRANTEE;
    $origin = ['placeId' => uid(A), 'itemId' => uid(ITEM)];
    grants($actor, [A => ['read', 'transfer', 'lend'], B => ['read']]);
    foreach (['issue', 'damage'] as $mode) {
        error(request('GET', path(PICKER, $origin + ['mode' => $mode]), actor: $actor, headers: clock()), 403, 'FORBIDDEN');
    }
    $rows = get(PICKER, $origin + ['mode' => 'transfer'], $actor)['rows'];
    expect(array_column($rows, 'remaining'))->toBe(['3', '5']);
    expect($rows[1]['key'])->toMatchArray($origin + ['lotId' => null, 'unitId' => null, 'condition' => 'fit']);
    expect(get(PICKER, $origin + ['mode' => 'lend'], $actor)['rows'][0]['remaining'])->toBe('5');
    grants($actor, [A => ['read', 'lend']]);
    error(request('GET', path(PICKER, array_replace($origin, ['mode' => 'lend', 'placeId' => uid(B), 'cursor' => 'fake'])), actor: $actor, headers: clock()), 404, 'NOT_FOUND');
    post('/issues', ['purpose' => 'distribution', 'lines' => [line(ITEM, '5') + ['from' => uid(A), 'condition' => 'fit']]]);
    expect(get(PICKER, $origin + ['mode' => 'lend'], $actor)['rows'])->toBe([]);
});

test('R13 reads native approval damage and allocation-only settlement without revealing checkout', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['damage']);
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '8'), BASELINE);
    $event = post('/damage', ['lines' => [line(ITEM, '2') + ['from' => uid(A), 'to' => uid(A)]]], BASELINE)['eventId'];
    $id = (string) $fixture->sql('SELECT id FROM stock_delta WHERE event_id = ? AND qty > 0', [$event])[0]['id'];
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'settle']]);
    $damage = ['mode' => 'dispose', 'damageDeltaId' => $id];
    error(request('GET', path(PICKER, $damage), actor: $actor, headers: clock()), 403, 'FORBIDDEN');
    $fixture->sql("INSERT INTO capability (account_id,name,place_id,mode) VALUES (?,'dispose',?,'approval')", [uid($actor), uid(A)]);
    expect(get(PICKER, $damage, $actor)['rows'][0])->toMatchArray(['key' => $id, 'remaining' => '2', 'eligibility' => 'approval']);

    $allocation = uid(1900);
    $member = uid(Fixture::MEMBER);
    post('/loans', ['memberId' => $member, 'lines' => [
        line(ITEM, '3') + ['from' => uid(A), 'loanAllocationIds' => [$allocation]],
        line(ITEM, '2') + ['from' => uid(B), 'loanAllocationIds' => [uid(1901)]],
    ]], BASELINE);
    $loan = ['mode' => 'settle', 'allocationId' => $allocation];
    expect(get(PICKER, $loan, $actor)['rows'][0])->toMatchArray(['key' => $allocation, 'checkoutId' => null, 'remaining' => '3']);
    error(request('GET', path(PICKER, ['mode' => 'settle', 'allocationId' => uid(1901)]), actor: $actor, headers: clock()), 404, 'NOT_FOUND');
    post('/settlements', ['lines' => [[
        'loanAllocationId' => $allocation, 'memberId' => $member, 'lotId' => null, 'unitId' => null,
        'qty' => '3', 'outcome' => 'returned', 'to' => uid(A),
    ]]]);
    expect(get(PICKER, $loan, $actor)['rows'])->toBe([]);
});

test('M7IR-03 settlement picker cannot match a newly hidden activity on an eligible allocation', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    // Activity master data survives the shared fixture reset.
    $activity = (string) Str::uuid();
    $type = (string) Str::uuid();
    $allocation = uid(1912);
    $member = uid(Fixture::MEMBER);
    $label = 'Synthetic settlement activity';
    $activityInput = ['label' => $label, 'typeId' => $type, 'startsOn' => null, 'endsOn' => null, 'archived' => false];
    post('/activities/types', ['id' => $type, 'label' => 'Synthetic type', 'position' => 0, 'active' => true]);
    post('/activities', $activityInput + ['id' => $activity, 'placeIds' => [uid(A), uid(B)]]);
    post('/receipts', receipt(A, qty: '3'), BASELINE);
    post('/receipts', receipt(B, qty: '1'), BASELINE);
    post('/loans', ['memberId' => $member, 'activityId' => $activity, 'lines' => [
        line(ITEM, '3') + ['from' => uid(A), 'loanAllocationIds' => [$allocation]],
        line(ITEM, '1') + ['from' => uid(B), 'loanAllocationIds' => [uid(1913)]],
    ]], BASELINE);
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'settle']]);
    $picker = ['mode' => 'settle'];
    $search = ['q' => strtolower($label)];
    expect(array_column(get(PICKER, $picker + $search, $actor)['rows'], 'key'))->toBe([$allocation]);

    ok(request('PUT', '/activities/'.$activity,
        $activityInput + ['expectedVersion' => 1, 'placeIds' => [uid(B)]], headers: clock()), 200);
    $native = get('/loans/eligible', $search, $actor)['rows'];
    expect($native)->toHaveCount(1)
        ->and($native[0])->toMatchArray(['id' => $allocation, 'checkoutId' => null, 'remaining' => '3', 'eligible' => true,
            'activity' => ['id' => $activity, 'label' => $label]]);
    $exact = get(PICKER, $picker + ['allocationId' => $allocation], $actor)['rows'];
    expect($exact)->toHaveCount(1)
        ->and($exact[0])->toMatchArray(['key' => $allocation, 'checkoutId' => null, 'remaining' => '3', 'eligibility' => 'direct'])
        ->and(json_encode($exact, JSON_THROW_ON_ERROR))->not->toContain($label, $activity)
        ->and(get(PICKER, $picker + ['q' => $native[0]['itemCode']], $actor)['rows'])->toBe($exact)
        ->and(get(PICKER, $picker + $search, $actor))->toBe(['rows' => [], 'nextCursor' => null]);
    post('/settlements', ['lines' => [[
        'loanAllocationId' => $allocation, 'memberId' => $member, 'lotId' => null, 'unitId' => null,
        'qty' => '3', 'outcome' => 'returned', 'to' => uid(A),
    ]]], actor: $actor);
    expect(get(PICKER, $picker + ['allocationId' => $allocation], $actor)['rows'])->toBe([]);
});

test('M7IR-R05 settlement picker bounds activity visibility queries across eligible checkouts', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'settle']]);
    $type = (string) Str::uuid();
    post('/activities/types', ['id' => $type, 'label' => 'Synthetic type', 'position' => 0, 'active' => true]);
    post('/receipts', receipt(A, qty: '20'), BASELINE);
    foreach (range(0, 19) as $index) {
        $activity = (string) Str::uuid();
        $label = $index <= 1 ? 'Synthetic shared activity match' : 'Synthetic other activity '.$index;
        post('/activities', ['id' => $activity, 'label' => $label, 'typeId' => $type, 'startsOn' => null,
            'endsOn' => null, 'archived' => false, 'placeIds' => [uid(A), uid(B)]]);
        post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => [
            line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(1930 + $index)]],
        ]], BASELINE);
        if ($index === 1) {
            $fixture->sql('DELETE FROM activity_place WHERE activity_id = ? AND place_id = ?', [$activity, uid(A)]);
        }
    }

    $store = new Store;
    $store->db->transaction(function () use ($store, $actor): void {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $picker = new OperatorPicker($store, Access::principal($store, uid($actor)), NOW);
        $store->db->enableQueryLog();
        try {
            foreach (['synthetic no match anywhere' => [], 'synthetic shared activity match' => [uid(1930)]] as $q => $ids) {
                $store->db->flushQueryLog();
                $page = $picker->read(['mode' => 'settle', 'q' => $q, 'limit' => '1']);
                $activityQueries = array_filter($store->db->getQueryLog(), static fn ($entry) => str_contains($entry['query'], 'activity_place'));
                expect(array_column($page['rows'], 'key'))->toBe($ids)
                    ->and($page['nextCursor'])->toBeNull()
                    ->and(count($activityQueries))->toBeLessThanOrEqual(1);
            }
        } finally {
            $store->db->disableQueryLog();
            $store->db->flushQueryLog();
        }
    });
});

test('M7IR-S05 native allocations and operator picker keep query counts fixed across the page', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::ADMIN, ['manage_people']);
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'settle']]);
    $activity = uid(1960);
    $type = uid(1961);
    $label = 'Synthetic checkout snapshot';
    post('/activities/types', ['id' => $type, 'label' => 'Synthetic type', 'position' => 0, 'active' => true]);
    post('/activities', ['id' => $activity, 'label' => $label, 'typeId' => $type, 'startsOn' => null,
        'endsOn' => null, 'archived' => false, 'placeIds' => [uid(A), uid(B)]]);
    post('/receipts', receipt(A, qty: '6'), BASELINE);
    post('/receipts', receipt(B), BASELINE);
    $nativeRows = $pickerRows = [];
    foreach (range(0, 5) as $index) {
        $allocation = uid(1970 + $index);
        $lines = [line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [$allocation]]];
        if ($index === 4) {
            $lines[] = line(ITEM, '1') + ['from' => uid(B), 'loanAllocationIds' => [uid(1976)]];
        }
        $checkout = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'activityId' => $activity, 'lines' => $lines], BASELINE)['eventId'];
        $nativeRows[$index] = get('/loans/eligible', ['allocationId' => $allocation], $actor)['rows'][0];
        $pickerRows[$index] = get(PICKER, ['mode' => 'settle', 'allocationId' => $allocation], $actor)['rows'][0];
        $expectedCheckout = $index === 4 ? null : $checkout;
        expect($nativeRows[$index]['checkoutId'])->toBe($expectedCheckout)
            ->and($pickerRows[$index]['checkoutId'])->toBe($expectedCheckout);
    }
    $fixture->sql('DELETE FROM activity_place WHERE activity_id = ? AND place_id = ?', [$activity, uid(A)]);
    $fixture->sql("UPDATE activity SET label = 'Synthetic current activity' WHERE id = ?", [$activity]);
    expect($nativeRows[5]['activity'])->toBe(['id' => $activity, 'label' => $label]);
    expect($pickerRows[5])->not->toHaveKey('activity');

    $store = new Store;
    $store->db->transaction(function () use ($store, $actor, $nativeRows, $pickerRows): void {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $access = Access::principal($store, uid($actor));
        $native = new LoanBrowse($store, $access, NOW);
        $picker = new OperatorPicker($store, $access, NOW);
        $pageFilter = ['allocationId' => null, 'placeId' => null, 'q' => null, 'cursor' => null];
        $store->db->enableQueryLog();
        try {
            $counts = [];
            foreach ([1, 5] as $limit) {
                $store->db->flushQueryLog();
                $nativePage = $native->eligible($pageFilter + ['limit' => $limit]);
                $nativeCount = count($store->db->getQueryLog());
                $store->db->flushQueryLog();
                $pickerPage = $picker->read(['mode' => 'settle', 'limit' => (string) $limit]);
                $counts[] = [$nativeCount, count($store->db->getQueryLog())];
                expect($nativePage['rows'])->toBe(array_slice(array_reverse($nativeRows), 0, $limit))
                    ->and($nativePage['nextCursor'])->toBeString()
                    ->and($pickerPage['rows'])->toBe(array_slice(array_reverse($pickerRows), 0, $limit))
                    ->and($pickerPage['nextCursor'])->toBeString();
            }
            expect($counts[1])->toBe($counts[0]);
        } finally {
            $store->db->disableQueryLog();
            $store->db->flushQueryLog();
        }
    });
});

test('M7IR-R05 settlement editor partial pages retain native borrower and lot captions with scoped cursors', function (): void {
    seed();
    $actor = Fixture::GRANTEE;
    grants($actor, [A => ['read', 'settle']]);
    post('/lots', lot(1950, null, null, 'unknown'));
    post('/receipts', receipt(A, LOT_ITEM, '4', [allocation('4', 1950)]), BASELINE);
    $member = uid(Fixture::MEMBER);
    $checkout = post('/loans', ['memberId' => $member, 'lines' => [
        line(LOT_ITEM, '2', [allocation('2', 1950)]) + ['from' => uid(A), 'loanAllocationIds' => [uid(1951)]],
        line(LOT_ITEM, '2', [allocation('2', 1950)]) + ['from' => uid(A), 'loanAllocationIds' => [uid(1952)]],
    ]], BASELINE)['eventId'];
    $draft = post('/drafts', ['id' => uid(1953), 'kind' => 'settlement', 'input' => ['lines' => [[
        'loanAllocationId' => uid(1951), 'memberId' => $member, 'lotId' => uid(1950), 'unitId' => null,
        'qty' => '1', 'outcome' => 'returned', 'to' => uid(A),
    ]]]], actor: $actor);
    $native = get('/loans/eligible', ['allocationId' => uid(1952)], $actor)['rows'][0];
    $picker = get(PICKER, ['mode' => 'settle', 'allocationId' => uid(1952)], $actor)['rows'][0];
    expect(array_keys($picker))->toBe(['key', 'item', 'place', 'baseUnit', 'entryUnits', 'remaining', 'thumbnail', 'eligibility', 'checkoutId']);
    $headers = clock() + ['X-Inertia' => 'true', 'X-Inertia-Partial-Data' => 'settlementCandidates'];
    $filter = ['q' => $native['lotCode'], 'placeId' => uid(A), 'limit' => '1'];
    foreach (['/settlements/new' => 'DraftReview', '/drafts/'.$draft['id'] => 'DraftReview', '/loans/'.$checkout.'/settle' => 'LoanSettlement'] as $url => $component) {
        $partial = $headers + ['X-Inertia-Partial-Component' => $component];
        [$status, $body, $responseHeaders] = \sendRaw('GET', path($url, $filter), actor: $actor, headers: $partial);
        $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
        expect($status)->toBe(200)->and($props)->toHaveKey('settlementCandidates')
            ->and(strtolower(implode("\n", $responseHeaders)))->toMatch('/^cache-control: [^\n]*\bprivate\b/m')
            ->toMatch('/^cache-control: [^\n]*\bno-store\b/m')->toContain('vary: x-inertia');
        $page = $props['settlementCandidates'];
        expect($page['rows'])->toBe([array_intersect_key($native, array_flip(['id', 'memberName', 'itemName', 'origin', 'lotCode', 'assetTag']))])
            ->and($page['nextCursor'])->toBeString();
        [$status, $body] = \sendRaw('GET', path($url, $filter + ['cursor' => $page['nextCursor']]), actor: $actor, headers: $partial);
        $next = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props']['settlementCandidates'];
        expect($status)->toBe(200)->and(array_column($next['rows'], 'id'))->toBe([uid(1951)])
            ->and($next['nextCursor'])->toBeNull();
    }
    [$status, $body] = \sendRaw('GET', path('/drafts/'.$draft['id'], $filter), actor: Fixture::WEST,
        headers: $headers + ['X-Inertia-Partial-Component' => 'DraftReview']);
    expect($status)->toBe(404)->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error']['code'])->toBe('NOT_FOUND');

    $partial = $headers + ['X-Inertia-Partial-Component' => 'DraftReview'];
    [$status, $body] = \sendRaw('GET', '/settlements/new?q=first&q=second', actor: $actor, headers: $partial);
    expect($status)->toBe(422)->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error'])
        ->toBe(['code' => 'INVALID_FIELD', 'field' => '/q']);
    [$status, , $responseHeaders] = \sendRaw('GET', '/settlements/new', actor: $actor, headers: $partial + ['Cookie' => '']);
    expect($status)->toBe(409)->and(strtolower(implode("\n", $responseHeaders)))->toContain('x-inertia-location: /login');
    [$status, , $responseHeaders] = \sendRaw('GET', '/settlements/new', actor: $actor,
        headers: $partial + ['X-Inertia-Version' => 'old-assets']);
    expect($status)->toBe(409)->and(strtolower(implode("\n", $responseHeaders)))->toContain('x-inertia-location: /settlements/new');
});

test('R13 pins count baseline and full scope while display selectors only narrow rows', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/receipts', receipt(B, qty: '3'), BASELINE);
    $scope = ['mode' => 'count', 'placeIds' => uid(A).','.uid(B), 'limit' => '1'];
    $first = get(PICKER, $scope);
    expect($first['nextCursor'])->toBeString()->and($first['observedAt'])->toBe(NOW);
    post('/receipts', receipt(B, qty: '6'), '2026-10-15T17:00:00.000000Z');
    $second = get(PICKER, $scope + ['cursor' => $first['nextCursor']], time: '2026-10-15T18:00:00.000000Z');
    expect($second['observedAt'])->toBe($first['observedAt'])
        ->and($second['rows'][0]['key']['placeId'])->toBe(uid(B))
        ->and($second['rows'][0]['remaining'])->toBe('3');
    expect(get(PICKER, $scope + ['placeId' => uid(A), 'itemId' => uid(LOT_ITEM)])['rows'])->toBe([]);
    error(request('GET', path(PICKER, $scope + ['placeId' => uid(Fixture::COMMISSIONING)]), headers: clock()), 422, 'INVALID_FIELD', '/placeId');
    error(request('GET', path(PICKER, array_replace($scope, ['placeIds' => uid(A).','.uid(A)])), headers: clock()), 422, 'INVALID_FIELD', '/placeIds/1');
    error(request('GET', path(PICKER, $scope + ['observedAt' => 'not-a-time']), headers: clock()), 422, 'INVALID_FIELD', '/observedAt');
    error(request('GET', path(PICKER, $scope + ['cursor' => 'fake']), actor: Fixture::WEST, headers: clock()), 404, 'NOT_FOUND');
    error(request('GET', PICKER.'?mode=count&limit=1&limit=2&placeIds='.uid(A), headers: clock()), 422, 'INVALID_FIELD', '/limit');
});
