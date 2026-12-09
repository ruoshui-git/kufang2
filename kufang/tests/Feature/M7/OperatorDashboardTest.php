<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\ITEM;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\clock;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('operator dashboard shares whole-report predicates and excludes hidden places and records', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO category (id,label) VALUES (?, 'Synthetic dashboard category')", [uid(823)]);
    $fixture->sql('UPDATE item SET category_id = ? WHERE id = ?', [uid(823), uid(ITEM)]);
    $visible = post('/receipts', receipt(A, qty: '5'))['eventId'];
    $hidden = post('/receipts', receipt(B, qty: '9'))['eventId'];
    $crossing = post('/transfers', ['lines' => [line(ITEM, '1') + [
        'from' => uid(A), 'to' => uid(B), 'condition' => 'fit',
    ]]], Fixture::LATER)['eventId'];
    $query = ['profile' => 'operator', 'categoryIds' => uid(823), 'from' => '2026-10-15', 'through' => '2026-10-15'];
    $legacy = get('/dashboard', actor: Fixture::WEST, time: Fixture::LATER);
    $dashboard = get('/dashboard', $query, actor: Fixture::WEST, time: Fixture::LATER);
    expect($dashboard['actions'])->toBe($legacy['actions'])
        ->and(array_keys($legacy))->not->toContain('operator');
    $panels = $dashboard['operator'];
    expect(array_column($panels['recentEvents'], 'id'))->toBe([$visible])
        ->and($panels['recentEvents'][0]['byUnit'][0]['quantities']['touched'])->toBe('5')
        ->and($panels['recentEvents'][0])->not->toHaveKey('movement')
        ->and(array_column($panels['kindCounts'], 'count', 'kind'))->toMatchArray(['receipt' => '1', 'transfer' => '0']);
    [$status, $body] = \sendRaw('GET', path('/dashboard', $query), actor: Fixture::WEST,
        headers: clock(Fixture::LATER) + ['X-Inertia' => 'true']);
    $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props']['data']['operator']['recentEvents'];
    expect($status)->toBe(200)
        ->and($page)->toBe([$panels['recentEvents'][0] + ['movement' => [
            'kind' => 'receipt', 'itemCount' => '1',
            'itemName' => get('/items/'.uid(ITEM), actor: Fixture::WEST)['name'],
        ]]]);
    $receipts = array_column($panels['kindCounts'], 'href', 'kind')['receipt'];
    $browse = get($receipts, actor: Fixture::WEST, time: Fixture::LATER);
    expect(array_column($browse['rows'], 'id'))->toBe([$visible]);
    $distribution = array_column($panels['distribution'], 'buckets', 'dimension');
    $category = $distribution['category'][0];
    $stock = get($category['href'], actor: Fixture::WEST, time: Fixture::LATER);
    expect($category['itemCount'])->toBe($stock['totals']['itemCount'])
        ->and($category['quantities'][0]['quantities']['available'])->toBe('4')
        ->and($category['quantities'][0]['quantities'])->toBe($stock['totals']['byUnit'][0]['quantities']);
    expect(array_column($panels['emptyPlaces']['rows'], 'placeId'))->toContain(uid(Fixture::SHELF))
        ->and(array_column($panels['emptyPlaces']['rows'], 'placeId'))->not->toContain(uid(B));
    $admin = get('/dashboard', $query, time: Fixture::LATER);
    expect(array_column($admin['operator']['recentEvents'], 'id'))->toBe([$crossing, $hidden, $visible]);
    error(request('GET', '/dashboard?profile=operator&placeId='.uid(B), actor: Fixture::WEST), 404, 'NOT_FOUND');
    error(request('GET', '/dashboard?profile=operator&from=2026-10-15'), 422, 'INVALID_FIELD', '/through');
});
