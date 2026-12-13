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
use function Tests\Feature\M4Blackbox\pageProps;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('M7IR-12 dashboard checks range syntax before place visibility, and time after visibility', function (array $range, int $status, string $code, ?string $field): void {
    seed();
    error(request('GET', path('/dashboard', ['profile' => 'operator', 'placeId' => uid(B)] + $range),
        actor: Fixture::WEST, headers: clock()), $status, $code, $field);
})->with([
    'reversed' => [['from' => '2026-10-15', 'through' => '2026-10-14'], 422, 'INVALID_FIELD', '/through'],
    'unpaired' => [['from' => '2026-10-15'], 422, 'INVALID_FIELD', '/through'],
    'more than 366 dates' => [['from' => '2025-10-14', 'through' => '2026-10-15'], 422, 'INVALID_FIELD', '/through'],
    'valid format in the future' => [['from' => '2026-10-15', 'through' => '2026-10-16'], 404, 'NOT_FOUND', null],
]);

test('M8 dashboard accepts a bounded full-quarter period without sampling events after the cutoff', function (): void {
    seed();
    $before = post('/receipts', receipt(A, qty: '5'))['eventId'];
    post('/receipts', receipt(A, qty: '9'), Fixture::LATER);
    $period = ['from' => '2026-10-01', 'through' => '2026-12-31'];
    $dash = get('/dashboard', ['profile' => 'operator', 'placeId' => uid(A), 'asOfDay' => '2026-10-15'] + $period,
        Fixture::WEST, Fixture::NOW);
    expect(array_column($dash['operator']['recentEvents'], 'id'))->toBe([$before])
        ->and(array_column($dash['operator']['restrictions'], 'value', 'key')['movementPeriod'])->toBe('2026-10-01 至 2026-12-31');
    // M8-02 browser drill-downs carry a presentation marker that the page consumes.
    $movements = pageProps($dash['operator']['recentEvents'][0]['href'], Fixture::WEST, Fixture::LATER)['data'];
    expect($movements['query'])->toMatchArray($period + ['asOf' => Fixture::NOW])
        ->and(array_column($movements['rows'], 'id'))->toBe([$before]);
});

test('operator dashboard shares whole-report predicates and excludes hidden places and records', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO category (id,label) VALUES (?, 'Synthetic dashboard category') ON CONFLICT (id) DO NOTHING", [uid(823)]);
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
    $recent = [[
        'id' => $visible, 'title' => '入库 · '.$visible, 'href' => '/events/'.$visible,
        'effectiveAt' => Fixture::NOW, 'dueOn' => null, 'expiryLast' => null,
        'byUnit' => [['baseUnit' => 'm2ea', 'quantities' => [
            'touched' => '5', 'netAvailable' => '5', 'availableIn' => '5', 'availableOut' => '0',
        ]]],
        'thumbnail' => null,
    ]];
    expect($panels['recentEvents'])->toBe($recent)
        ->and($dashboard)->not->toHaveKey('dashboardUi')
        ->and($panels)->not->toHaveKey('recentMovementDisplay')
        ->and(array_column($panels['kindCounts'], 'count', 'kind'))->toMatchArray(['receipt' => '1', 'transfer' => '0']);
    [$status, $body] = \sendRaw('GET', path('/dashboard', $query), actor: Fixture::WEST,
        headers: clock(Fixture::LATER) + ['X-Inertia' => 'true']);
    $props = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
    expect($status)->toBe(200)
        ->and($props['data'])->toBe($dashboard)
        ->and($props['dashboardUi']['recentMovementDisplay'])->toBe([[
            'eventId' => $visible, 'kind' => 'receipt', 'itemCount' => '1',
            'itemName' => get('/items/'.uid(ITEM), actor: Fixture::WEST)['name'], 'thumbnail' => null,
        ]]);
    $receipts = array_column($panels['kindCounts'], 'href', 'kind')['receipt'];
    $browse = pageProps($receipts, Fixture::WEST, Fixture::LATER)['data'];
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
