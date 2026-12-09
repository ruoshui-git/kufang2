<?php

namespace Tests\Feature\M7;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('operator drafts summarize visible distinct items in submitted order and search literal names or codes before paging', function (): void {
    $fixture = seed();
    $fixture->sql("UPDATE item SET name = 'Synthetic % label' WHERE id = ?", [uid(Fixture::PLAIN)]);
    $other = \Tests\Feature\M2Blackbox\lot(1781, null, null, 'unknown');
    post('/lots', $other);
    $source = receipt(Fixture::ROOM);
    $second = receipt(Fixture::SHELF, Fixture::LOT, '1', [
        ['lotId' => $other['id'], 'unitId' => null, 'qty' => '1'],
    ])['lines'][0];
    $body = ['lines' => [...$source['lines'], $second, ...$source['lines']]];
    foreach ([1782, 1783] as $id) {
        post('/drafts', ['id' => uid($id), 'kind' => 'receipt', 'input' => $body], actor: Fixture::WEST);
    }
    $native = get('/drafts', actor: Fixture::WEST);
    $operator = '/operator/drafts';
    $filter = ['kind' => 'receipt', 'status' => 'draft', 'q' => 'item '.Fixture::LOT, 'limit' => 1];
    $result = get($operator, $filter, Fixture::WEST);
    expect($result['rows'])->toBe([$native['rows'][0] + ['summary' => [
        'firstItem' => 'Synthetic % label', 'otherItemCount' => 1, 'place' => 'P'.Fixture::ROOM, 'source' => 'server',
    ]]])->and($result['nextCursor'])->not->toBeNull()
        ->and($result['rows'][0])->not->toHaveKey('input');
    $secondPage = ['cursor' => $result['nextCursor']] + $filter;
    expect(array_column(get($operator, $secondPage, Fixture::WEST)['rows'], 'id'))->toBe([uid(1782)])
        ->and(get($operator, ['q' => '%'], Fixture::WEST)['rows'])->toHaveCount(2)
        ->and(get($operator, ['q' => 'p'.Fixture::SHELF], Fixture::WEST)['rows'])->toHaveCount(2)
        ->and(get($operator, ['q' => 'unmatched'], Fixture::WEST)['rows'])->toBe([])
        ->and(get($operator, ['status' => 'posted'], Fixture::WEST)['rows'])->toBe([])
        ->and(get($operator, ['kind' => 'issue'], Fixture::WEST)['rows'])->toBe([])
        ->and(get($operator)['rows'])->toBe([]);
    error(request('GET', path($operator, array_replace($secondPage, ['q' => '%'])), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/cursor');
    error(request('GET', path('/drafts', ['limit' => 1, 'cursor' => $result['nextCursor']]), actor: Fixture::WEST), 422, 'INVALID_FIELD', '/cursor');
    foreach (['kind=nope' => '/kind', 'status=nope' => '/status', 'q=a&q=b' => '/q'] as $query => $field) {
        error(request('GET', $operator.'?'.$query, actor: Fixture::WEST), 422, 'INVALID_FIELD', $field);
    }

    $fixture->sql("INSERT INTO capability (account_id, name, mode, place_id) VALUES (?, 'read', 'deny', ?)",
        [uid(Fixture::WEST), uid(Fixture::SHELF)]);
    expect(get($operator, ['q' => '%'], Fixture::WEST))->toBe(['rows' => [], 'nextCursor' => null]);
    error(request('GET', '/drafts/'.uid(1783), actor: Fixture::WEST), 404, 'NOT_FOUND');
});

test('operator draft status links to the native posted record and omits removed drafts', function (): void {
    seed();
    foreach ([1784, 1785] as $id) {
        post('/drafts', ['id' => uid($id), 'kind' => 'receipt', 'input' => receipt(Fixture::ROOM)]);
    }
    $posted = post('/drafts/'.uid(1784).'/confirm', ['expectedVersion' => 1]);
    ok(request('DELETE', '/drafts/'.uid(1785), ['expectedVersion' => 1]), 200);
    $rows = get('/operator/drafts', ['status' => 'posted'])['rows'];
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['id' => uid(1784), 'eventId' => $posted['eventId'], 'status' => 'posted'])
        ->and(get('/operator/drafts', ['status' => 'draft'])['rows'])->toBe([]);
});
