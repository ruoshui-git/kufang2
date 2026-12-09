<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;
use const Tests\Feature\M4Blackbox\LOT_ITEM;
use const Tests\Feature\M4Blackbox\WEIGHT;

use App\Domain\Access\Access;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\Store;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\quantities;
use function Tests\Feature\M4Blackbox\seed;
use function Tests\Feature\M4Blackbox\weightedItem;

require_once __DIR__.'/../M4Blackbox/Support.php';

uses(ProjectionTestCase::class);

test('initial posted browser lists include their display columns in the authorized result', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    post('/transfers', ['lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]]);
    post('/loans', ['memberId' => uid(Fixture::MEMBER), 'dueOn' => null, 'lines' => [
        line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(1890)]],
    ]]);
    $headers = clock() + ['X-Inertia' => 'true'];
    foreach (['movements' => ['sourcePlace', 'destinationPlace'], 'loans' => ['activity', 'origin']] as $view => $fields) {
        $url = '/browse/'.$view;
        foreach (['records', 'lines'] as $grain) {
            $query = ['profile' => 'operator', 'layout' => $grain, 'limit' => '1'];
            $default = get($url, $query);
            expect(array_intersect($fields, $default['query']['columns']))->toBe([]);
            [$status, $body] = \sendRaw('GET', path($url, $query), actor: Fixture::ADMIN, headers: $headers);
            $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $expected = $grain === 'records' ? [...$fields, 'itemCount'] : $fields;
            $columns = [...$default['query']['columns'], ...$expected];
            $expanded = get($url, $query + ['columns' => implode(',', $columns)]);
            expect($status)->toBe(200)
                ->and($page['component'])->toBe('OperatorBrowse')
                ->and($page['props']['data'])->toBe($expanded);

            [$status, $body] = \sendRaw('GET', path($url, $query + ['columns' => 'recordId']), actor: Fixture::ADMIN, headers: $headers);
            $explicit = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            expect($status)->toBe(200)->and($explicit['props']['data']['query']['columns'])->toBe(['recordId']);
        }
    }
});

test('operator movements fence whole records then group and total matched child effects', function (): void {
    $fixture = seed();
    weightedItem($fixture);
    post('/receipts', receipt(A, qty: '9'), BASELINE);
    post('/receipts', ['lines' => [line(WEIGHT, '3', entryUnit: 'm4kg') + ['to' => uid(A)]]], BASELINE);
    $transfer = post('/transfers', ['lines' => [
        line(ITEM, '4') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
        line(WEIGHT, '2', entryUnit: 'm4kg') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]])['eventId'];
    $query = ['profile' => 'operator', 'layout' => 'lines', 'kinds' => 'transfer', 'searchFields' => 'place',
        'q' => 'Ｐ２２１', 'groupBy' => 'destinationPlace,siteMonth', 'limit' => '1',
        'columns' => 'recordId,sourcePlace,destinationPlace,touched,netAvailable,availableIn,availableOut,itemCount'];
    $first = get('/browse/movements', $query);
    expect($first['rows'][0]['cells'])->toMatchArray([
        'recordId' => $transfer, 'itemCount' => '1', 'netAvailable' => '0', 'availableIn' => '0', 'availableOut' => '0',
    ])->and($first['rows'][0]['cells']['destinationPlace'])->toBe([[
        'role' => 'place', 'placeId' => uid(B), 'codePath' => 'P220/P221', 'label' => 'M2 place 221',
        'conditionFrom' => null, 'conditionTo' => null,
    ]])->and($first['operator']['matchedItemCount'])->toBe('2')
        ->and($first['totals']['recordCount'])->toBe('1')
        ->and($first['operator']['prefixGroups'][1]['totals']['lineCount'])->toBe('2')
        ->and($first['operator']['prefixGroups'][1]['childCount'])->toBe('2');
    $next = get('/browse/movements', $query + ['cursor' => $first['nextCursor']]);
    expect($next['rows'][0]['id'])->not->toBe($first['rows'][0]['id'])
        ->and($next['totals'])->toBe($first['totals']);
    $crossGroup = get('/browse/movements', array_replace($query, ['groupBy' => 'baseUnit,siteMonth', 'limit' => '2']));
    expect(array_column(array_column($crossGroup['groups'], 'totals'), 'recordCount'))->toBe(['1', '1'])
        ->and($crossGroup['totals']['recordCount'])->toBe('1');

    $local = get('/browse/movements', [
        'profile' => 'operator', 'kind' => 'transfer', 'placeIds' => uid(A), 'itemId' => uid(ITEM),
        'columns' => 'sourcePlace,destinationPlace,itemCount,availableIn,availableOut',
    ]);
    expect($local['rows'][0]['cells']['itemCount'])->toBe('1')
        ->and(quantities($local['totals'])['m2ea'])->toMatchArray([
            'touched' => '4', 'netAvailable' => '-4', 'availableIn' => '0', 'availableOut' => '4',
        ])->and(array_column($local['operator']['facets']['kinds'], 'count', 'key'))->toMatchArray(['transfer' => '1', 'receipt' => '1']);

    $hidden = get('/browse/movements', array_diff_key($query, ['q' => true, 'searchFields' => true]), Fixture::WEST);
    expect($hidden['rows'])->toBe([])->and($hidden['operator']['prefixGroups'])->toBe([])
        ->and(array_column($hidden['operator']['facets']['kinds'], 'count', 'key')['transfer'])->toBe('0');
    error(request('GET', path('/browse/movements', ['profile' => 'operator', 'recordId' => $transfer]), actor: Fixture::WEST), 404, 'NOT_FOUND');
});

test('operator endpoint projection preserves typed browse cells and provides scalar report export cells', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '3'), BASELINE);
    $event = post('/transfers', ['lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]])['eventId'];
    $store = new Store;
    $store->db->transaction(function () use ($store, $event): void {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $access = Access::principal($store, uid(Fixture::ADMIN));
        $query = ['profile' => 'operator', 'layout' => 'lines', 'recordId' => $event,
            'columns' => ['sourcePlace', 'destinationPlace', 'netAvailable'], 'groupBy' => ['sourcePlace', 'destinationPlace']];
        $scope = ['places' => [uid(A)], 'documentPlaces' => [uid(A), uid(B)]];
        $preview = ReportBrowse::result($store, $access, 'movements', $query, Fixture::NOW, $scope);
        $rendered = ReportBrowse::result($store, $access, 'movements', $query, Fixture::NOW, $scope + ['rowMode' => 'export'], true);
        $cells = ['sourcePlace' => 'P210/P211 M2 place 211', 'destinationPlace' => 'P220/P221 M2 place 221', 'netAvailable' => '-2'];
        expect($preview['rows'][0]['cells'])->toBe($cells)
            ->and($rendered['rows'][0]['cells'])->toBe($cells)
            ->and($rendered['rows'][0]['groupKey'])->toBe($preview['rows'][0]['groupKey']);
        $browse = ReportBrowse::result($store, $access, 'movements', $query + ['placeId' => uid(A)], Fixture::NOW);
        expect($browse['rows'][0]['cells']['sourcePlace'][0]['placeId'])->toBe(uid(A))
            ->and($browse['totals'])->toBe($rendered['totals']);
    });
});

test('operator facets lift only their own filters and apply syntax before hidden selectors', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '8'), BASELINE);
    $member = uid(Fixture::MEMBER);
    $checkout = post('/loans', ['memberId' => $member, 'dueOn' => null, 'lines' => [
        line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(1800)]],
    ]], BASELINE)['eventId'];
    post('/loans', ['memberId' => $member, 'dueOn' => null, 'lines' => [
        line(ITEM, '2') + ['from' => uid(A), 'loanAllocationIds' => [uid(1801)]],
    ]], BASELINE);
    post('/settlements', ['lines' => [
        ['loanAllocationId' => uid(1801), 'memberId' => $member, 'lotId' => null, 'unitId' => null,
            'qty' => '2', 'outcome' => 'returned', 'to' => uid(A)],
    ]]);
    $query = ['profile' => 'operator', 'columns' => 'recordId,origin,itemCount', 'groupBy' => 'member,siteMonth'];
    $loans = get('/browse/loans', $query);
    expect(array_column(array_column($loans['rows'], 'cells'), 'recordId'))->toBe([$checkout])
        ->and($loans['rows'][0]['groupKey'][0])->toBe($member)
        ->and($loans['rows'][0]['cells']['origin'][0]['placeId'])->toBe(uid(A))
        ->and($loans['operator']['facets']['states'])->toBe([
            ['key' => 'outstanding', 'count' => '1'], ['key' => 'settled', 'count' => '1'],
        ]);
    $onlyRecord = get('/browse/loans', $query + ['searchFields' => 'record', 'q' => $checkout]);
    expect(array_column($onlyRecord['operator']['facets']['states'], 'count', 'key'))->toBe(['outstanding' => '1', 'settled' => '0']);

    foreach ([
        ['kind' => 'issue', 'kinds' => 'issue', 'expected' => '/kinds'],
        ['kinds' => 'issue,receipt', 'purpose' => 'distribution', 'expected' => '/purpose'],
        ['categoryIds' => uid(1899).',no', 'expected' => '/categoryIds/1'],
        ['searchFields' => 'item,item', 'q' => 'needle', 'expected' => '/searchFields/1'],
    ] as $case) {
        $field = $case['expected'];
        unset($case['expected']);
        error(request('GET', path('/browse/movements', $case + ['profile' => 'operator', 'placeId' => uid(B)]),
            actor: Fixture::WEST), 422, 'INVALID_FIELD', $field);
    }
});

test('operator children use current lot and category authorization for matching, projection and groups', function (): void {
    $fixture = seed();
    $fixture->grant(Fixture::GRANTEE, ['read'], A);
    post('/catalog/categories', ['id' => uid(1881), 'parentId' => null, 'label' => 'Synthetic parent']);
    post('/catalog/categories', ['id' => uid(1882), 'parentId' => uid(1881), 'label' => 'Synthetic child']);
    $fixture->sql('UPDATE item SET category_id = ? WHERE id = ?', [uid(1882), uid(LOT_ITEM)]);
    post('/lots', lot(1883, null, null, 'unknown'), BASELINE);
    $allocations = [allocation('2', 1883)];
    $id = post('/receipts', receipt(A, LOT_ITEM, '2', $allocations), BASELINE)['eventId'];
    post('/issues', ['purpose' => 'distribution', 'lines' => [
        line(LOT_ITEM, '2', $allocations) + ['from' => uid(A), 'condition' => 'fit'],
    ]]);
    $path = '/browse/movements';
    $query = ['profile' => 'operator', 'recordId' => $id, 'layout' => 'lines', 'columns' => 'lot,category', 'groupBy' => 'kind,category'];
    $authorized = get($path, $query + ['categoryIds' => uid(1881), 'searchFields' => 'lot', 'q' => 'LOT-1883']);
    expect($authorized['rows'][0]['cells'])->toBe(['lot' => 'M2-LOT-1883', 'category' => 'Synthetic child'])
        ->and($authorized['operator']['prefixGroups'][1]['key'])->toBe(['receipt', uid(1882)]);
    $restricted = get($path, $query, Fixture::GRANTEE);
    expect($restricted['rows'][0]['cells'])->toBe(['lot' => null, 'category' => null])
        ->and($restricted['rows'][0]['groupKey'])->toBe(['receipt'])
        ->and($restricted['groups'])->toBe([])
        ->and($restricted['operator']['prefixGroups'][0]['childCount'])->toBe('0');
    expect(get($path, $query + ['searchFields' => 'lot', 'q' => 'LOT-1883'], Fixture::GRANTEE)['rows'])->toBe([]);
    error(request('GET', path($path, $query + ['lotId' => uid(1883)]), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', path($path, $query + ['categoryIds' => uid(1881)]), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
});
