<?php

namespace Tests\Feature\M8;

use App\Domain\Reports\DateRange;
use App\Domain\Shared\Wire;
use PDOException;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M3Blackbox\deny;
use function Tests\Feature\M3Blackbox\nativeReplay;
use function Tests\Feature\M3Blackbox\onlyRead;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\pageProps;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M5Blackbox\accept;

require_once __DIR__.'/../M3Blackbox/Support.php';
require_once __DIR__.'/../M4Blackbox/Support.php';
require_once __DIR__.'/../M5Blackbox/Http.php';

const DATE = '/operator/preferences/date-range';

const DISPLAY = '/operator/preferences/display';

const NATIVE = '/preferences/display';

const OPERATOR = ['profile' => 'operator'];

test('000019 converts both legacy text sizes in place and preserves four densities in PostgreSQL', function (): void {
    $fixture = new Intake;
    $fixture->db->beginTransaction();
    try {
        $fixture->db->exec(<<<'SQL'
            ALTER TABLE display_preference DROP COLUMN default_date_range,
                DROP CONSTRAINT display_preference_text_size_check,
                ALTER text_size DROP DEFAULT,
                ALTER text_size TYPE text USING (CASE text_size WHEN 100 THEN 'normal' ELSE 'large' END),
                ADD CHECK (text_size IN ('normal', 'large'))
            SQL);
        $actors = [Fixture::ADMIN, Fixture::WEST, Fixture::EAST, Fixture::OTHER_ADMIN];
        foreach (['xcompact', 'compact', 'balanced', 'spacious'] as $index => $density) {
            $fixture->sql('INSERT INTO display_preference VALUES (?, ?, ?, ?)',
                [uid($actors[$index]), $index < 2 ? 'comfortable' : 'compact', $index % 2 ? 'large' : 'normal', $density]);
        }
        $migration = file_get_contents(__DIR__.'/../../../database/migrations/sql/000019_m8_account_preferences.sql');
        $fixture->db->exec($migration);

        expect($fixture->sql('SELECT density, text_size, display_density, default_date_range FROM display_preference ORDER BY display_density'))
            ->toBe([
                ['density' => 'compact', 'text_size' => 100, 'display_density' => 'balanced', 'default_date_range' => null],
                ['density' => 'comfortable', 'text_size' => 125, 'display_density' => 'compact', 'default_date_range' => null],
                ['density' => 'compact', 'text_size' => 125, 'display_density' => 'spacious', 'default_date_range' => null],
                ['density' => 'comfortable', 'text_size' => 100, 'display_density' => 'xcompact', 'default_date_range' => null],
            ])->and($fixture->sql('SELECT pg_typeof(text_size)::text AS type FROM display_preference LIMIT 1')[0]['type'])->toBe('smallint');
        $fixture->db->exec('SET LOCAL ROLE kufang_app');
        foreach (['text_size = 126', "default_date_range = '7'", "default_date_range = 'null'"] as $invalid) {
            $fixture->db->exec('SAVEPOINT invalid_preference');
            expect(fn () => $fixture->db->exec('UPDATE display_preference SET '.$invalid))->toThrow(PDOException::class, 'SQLSTATE[23514]');
            $fixture->db->exec('ROLLBACK TO SAVEPOINT invalid_preference');
        }
    } finally {
        $fixture->db->rollBack();
    }

    expect($fixture->count('display_preference'))->toBe(0)
        ->and(onlyRead(DATE))->toBe(['defaultDateRange' => null])
        ->and(onlyRead(DISPLAY))->toEqual(['displayDensity' => 'balanced', 'textSize' => 100])
        ->and(onlyRead(NATIVE))->toEqual(['density' => 'comfortable', 'textSize' => 'normal']);
});

test('typed account date preferences resolve all named presets and preserve wire values', function (string $preset, ?string $from, ?string $through): void {
    new Intake;
    // Sunday after the spring DST change, already Monday in UTC.
    $instant = '2026-03-09T02:30:00Z';
    $today = Wire::siteDate($instant);
    expect($today)->toBe('2026-03-08');
    $range = ['kind' => 'preset', 'preset' => $preset];
    $input = ['defaultDateRange' => $range];
    expect(ok(request('PUT', DATE, $input), 200))->toEqual($input)
        ->and(onlyRead(DATE))->toEqual($input)
        ->and(DateRange::resolve($range, $today))->toBe($from === null ? [] : ['from' => $from, 'through' => $through]);
})->with([
    'all' => ['all', null, null],
    'today' => ['today', '2026-03-08', '2026-03-08'],
    'this week' => ['this_week', '2026-03-02', '2026-03-08'],
    'this month' => ['this_month', '2026-03-01', '2026-03-08'],
    'this quarter' => ['this_quarter', '2026-01-01', '2026-03-08'],
    'last quarter' => ['last_quarter', '2025-10-01', '2025-12-31'],
    'this year' => ['this_year', '2026-01-01', '2026-03-08'],
    'last year' => ['last_year', '2025-01-01', '2025-12-31'],
    'q1' => ['q1', '2026-01-01', '2026-03-31'],
    'q2' => ['q2', '2026-04-01', '2026-06-30'],
    'q3' => ['q3', '2026-07-01', '2026-09-30'],
    'q4' => ['q4', '2026-10-01', '2026-12-31'],
    'last 7 days' => ['last_7_days', '2026-03-02', '2026-03-08'],
    'last 30 days' => ['last_30_days', '2026-02-07', '2026-03-08'],
    'last 90 days' => ['last_90_days', '2025-12-09', '2026-03-08'],
    'last 365 days' => ['last_365_days', '2025-03-09', '2026-03-08'],
]);

test('civil ranges cross year, leap and DST boundaries using calendar days', function (): void {
    expect(DateRange::resolve(['kind' => 'preset', 'preset' => 'this_week'], '2024-12-30'))
        ->toBe(['from' => '2024-12-30', 'through' => '2024-12-30'])
        ->and(DateRange::resolve(['kind' => 'preset', 'preset' => 'this_week'], '2025-01-01'))
        ->toBe(['from' => '2024-12-30', 'through' => '2025-01-01'])
        ->and(DateRange::resolve(['kind' => 'preset', 'preset' => 'last_year'], '2025-01-01'))
        ->toBe(['from' => '2024-01-01', 'through' => '2024-12-31'])
        ->and(DateRange::resolve(['kind' => 'rolling', 'days' => 366], '2024-03-01'))
        ->toBe(['from' => '2023-03-02', 'through' => '2024-03-01'])
        ->and(Wire::siteDate('2026-11-01T05:30:00Z'))->toBe(Wire::siteDate('2026-11-01T06:30:00Z'))
        ->and(DateRange::resolve(['kind' => 'rolling', 'days' => 1], Wire::siteDate('2026-11-01T06:30:00Z')))
        ->toBe(['from' => '2026-11-01', 'through' => '2026-11-01']);
});

test('date settings reject malformed discriminated inputs without claiming a receipt', function (array $body, string $pointer): void {
    $fixture = new Intake;
    deny($fixture, 'PUT', DATE, $body, 422, 'INVALID_FIELD', $pointer);
    expect($fixture->count('display_preference'))->toBe(0)->and($fixture->count('request_receipt'))->toBe(0);
})->with([
    'missing dto member' => [[], '/defaultDateRange'],
    'scalar' => [['defaultDateRange' => 'all'], '/defaultDateRange'],
    'array' => [['defaultDateRange' => ['all']], '/defaultDateRange'],
    'bad kind' => [['defaultDateRange' => ['kind' => 'custom']], '/defaultDateRange/kind'],
    'missing kind' => [['defaultDateRange' => ['preset' => 'all']], '/defaultDateRange/kind'],
    'bad preset' => [['defaultDateRange' => ['kind' => 'preset', 'preset' => 'next_month']], '/defaultDateRange/preset'],
    'missing preset' => [['defaultDateRange' => ['kind' => 'preset']], '/defaultDateRange/preset'],
    'zero' => [['defaultDateRange' => ['kind' => 'rolling', 'days' => 0]], '/defaultDateRange/days'],
    'over cap' => [['defaultDateRange' => ['kind' => 'rolling', 'days' => 367]], '/defaultDateRange/days'],
    'number string' => [['defaultDateRange' => ['kind' => 'rolling', 'days' => '7']], '/defaultDateRange/days'],
    'fraction' => [['defaultDateRange' => ['kind' => 'rolling', 'days' => 2.5]], '/defaultDateRange/days'],
    'mixed variants' => [['defaultDateRange' => ['kind' => 'rolling', 'days' => 7, 'preset' => 'all']], '/defaultDateRange/preset'],
    'unknown key' => [['defaultDateRange' => ['kind' => 'preset', 'preset' => 'all', 'x/~' => true]], '/defaultDateRange/x~1~0'],
    'target account' => [['defaultDateRange' => null, 'accountId' => 'elsewhere'], '/accountId'],
    'bad date' => [['defaultDateRange' => ['kind' => 'fixed', 'from' => '2025-02-29', 'through' => '2025-03-01']], '/defaultDateRange/from'],
    'missing through' => [['defaultDateRange' => ['kind' => 'fixed', 'from' => '2024-02-29']], '/defaultDateRange/through'],
    'reversed dates' => [['defaultDateRange' => ['kind' => 'fixed', 'from' => '2024-02-29', 'through' => '2024-02-28']], '/defaultDateRange/through'],
    'oversized dates' => [['defaultDateRange' => ['kind' => 'fixed', 'from' => '2024-01-01', 'through' => '2025-01-01']], '/defaultDateRange/through'],
]);

test('date settings are private, keyed and independent of display writes', function (): void {
    $fixture = new Intake;
    $clear = ['defaultDateRange' => null];
    deny($fixture, 'GET', DATE, null, 401, 'UNAUTHENTICATED', headers: ['Cookie' => '']);
    deny($fixture, 'PUT', DATE, $clear, 401, 'UNAUTHENTICATED', headers: ['Cookie' => '']);
    deny($fixture, 'GET', DATE.'?accountId='.uid(Fixture::WEST), null, 422, 'INVALID_FIELD', '/accountId');
    deny($fixture, 'PUT', DATE, $clear, 403, 'CSRF', headers: ['X-CSRF-Token' => '']);

    $native = ['density' => 'compact', 'textSize' => 'large'];
    $fixed = ['defaultDateRange' => ['kind' => 'fixed', 'from' => '2024-01-01', 'through' => '2024-12-31']];
    $rolling = ['defaultDateRange' => ['kind' => 'rolling', 'days' => 366]];
    $operator = ['displayDensity' => 'spacious', 'textSize' => 200];

    expect(ok(request('PUT', NATIVE, $native, headers: key(7150)), 200))->toEqual($native)
        ->and(onlyRead(DISPLAY))->toEqual(['displayDensity' => 'compact', 'textSize' => 125]);
    $receipt = $fixture->sql('SELECT digest, response FROM request_receipt WHERE request_key = ?', [key(7150)['Idempotency-Key']])[0];
    $preimage = '{"command":"PUT /preferences/display","contractVersion":1,"input":{"density":"compact","textSize":"large"},"target":{}}';
    expect($receipt['digest'])->toBe(hash('sha256', $preimage))
        ->and(json_decode($receipt['response'], true, flags: JSON_THROW_ON_ERROR))->toEqual(['data' => $native]);
    expect(ok(request('PUT', DATE, $fixed, headers: key(7151)), 200))->toEqual($fixed);
    expect(ok(request('PUT', DISPLAY, $operator), 200))->toEqual($operator)
        ->and(onlyRead(DATE))->toEqual($fixed);
    expect(ok(request('PUT', DATE, $rolling), 200))->toEqual($rolling)
        ->and(onlyRead(DATE, Fixture::OTHER_ADMIN))->toEqual($clear);
    deny($fixture, 'PUT', DATE, $rolling, 409, 'KEY_CONFLICT', headers: key(7151));
    nativeReplay(request('PUT', DATE, $fixed, headers: key(7151)), $fixed, 200);
    nativeReplay(request('PUT', NATIVE, $native, headers: key(7150)), $native, 200);
    expect(onlyRead(DATE))->toEqual($rolling)->and(onlyRead(DISPLAY))->toEqual($operator);
    expect(ok(request('PUT', DATE, $clear), 200))->toEqual($clear)->and(onlyRead(DISPLAY))->toEqual($operator);
});

test('concurrent date and display preferences each preserve the other fields', function (string $displayPath, array $display, bool $dateFirst): void {
    new Intake;
    $date = ['defaultDateRange' => ['kind' => 'rolling', 'days' => 1]];
    $writes = [$displayPath => $display, DATE => $date];
    [$first, $second] = $dateFirst ? [DATE, $displayPath] : [$displayPath, DATE];
    $barrier = new Barrier(random_int(1, 2_147_483_647));
    [$firstResponse, $secondResponse] = $barrier->compete(
        Http::native('PUT', $first, $writes[$first]),
        Http::native('PUT', $second, $writes[$second]),
        static function (): void {
            expect(onlyRead(DATE))->toEqual(['defaultDateRange' => null]);
        },
    );
    expect(accept($firstResponse, 200))->toEqual($writes[$first]);
    expect(accept($secondResponse, 200))->toEqual($writes[$second]);
    expect(onlyRead(DATE))->toEqual($date)->and(onlyRead($displayPath))->toEqual($display);
})->with([
    [NATIVE, ['density' => 'compact', 'textSize' => 'large'], true],
    [NATIVE, ['density' => 'compact', 'textSize' => 'large'], false],
    [DISPLAY, ['displayDensity' => 'spacious', 'textSize' => 175], true],
    [DISPLAY, ['displayDensity' => 'spacious', 'textSize' => 175], false],
]);

test('live pages inherit resolved bounds before querying, with explicit, historical, saved and reconciliation precedence', function (): void {
    new Intake;
    $range = ['kind' => 'rolling', 'days' => 7];
    expect(ok(request('PUT', DATE, ['defaultDateRange' => $range]), 200))->toEqual(['defaultDateRange' => $range]);
    $day = '2026-10-15';
    $bounds = ['from' => '2026-10-09', 'through' => $day];
    $dash = pageProps('/dashboard');
    expect($dash['inheritedRange'])->toEqual($range)
        ->and(array_column($dash['data']['operator']['restrictions'], 'value', 'key')['movementPeriod'])
        ->toBe('2026-10-09 至 '.$day);
    foreach (['movements', 'loans', 'counts', 'activities'] as $lens) {
        $href = '/browse/'.$lens;
        $live = pageProps(path($href, OPERATOR + ['periodMode' => 'default']));
        expect($live['inheritedRange'])->toEqual($range)
            ->and($live['data']['query'])->toMatchArray($bounds)
            ->and($live['data']['query'])->not->toHaveKey('periodMode')
            ->and(get($href, OPERATOR)['query'])->toMatchArray(['from' => null, 'through' => null]);

        $partial = pageProps(path($href, OPERATOR + ['through' => $day]));
        expect($partial['inheritedRange'])->toBeNull()
            ->and($partial['data']['query'])->toMatchArray(['from' => null, 'through' => $day]);

        foreach ([['asOfDay' => $day], ['asOf' => Fixture::NOW], ['periodMode' => 'explicit']] as $selector) {
            $props = pageProps(path($href, OPERATOR + $selector));
            expect($props['inheritedRange'])->toBeNull()
                ->and($props['data']['query'])->toMatchArray(['from' => null, 'through' => null]);
        }
    }
    $reconcile = pageProps(path('/browse/reconciliation', OPERATOR));
    expect($reconcile['inheritedRange'])->toBeNull()
        ->and($reconcile['data']['query'])->toMatchArray(['from' => '2026-09-16', 'through' => $day]);

    $saved = post('/saved-views', ['name' => 'Unbounded synthetic view', 'view' => 'movements',
        'query' => OPERATOR, 'relativePeriod' => null]);
    expect(get('/saved-views/'.$saved['id'].'/run')['query'])->toMatchArray(['from' => null, 'through' => null]);
    expect(pageProps('/settings')['defaultDateRange'])->toEqual($range);
    error(request('GET', '/browse/movements?profile=operator&periodMode=explicit'), 422, 'INVALID_FIELD', '/periodMode');
});

test('dashboard all-time reads and drill-downs bypass target defaults and respect historical cutoff', function (): void {
    new Intake;
    $range = ['kind' => 'preset', 'preset' => 'all'];
    ok(request('PUT', DATE, ['defaultDateRange' => $range]), 200);
    $before = post('/receipts', receipt(Fixture::ROOM), '2026-09-01T16:00:00.000000Z')['eventId'];
    post('/receipts', receipt(Fixture::ROOM), Fixture::LATER);

    $dashboard = pageProps('/dashboard');
    expect($dashboard['inheritedRange'])->toEqual($range)
        ->and(array_column($dashboard['data']['operator']['recentEvents'], 'id'))->toBe([$before]);
    $historical = get('/dashboard', OPERATOR + ['movementPeriod' => 'all', 'asOfDay' => '2026-10-15']);
    expect(array_column($historical['operator']['restrictions'], 'value', 'key')['movementPeriod'])->toBe('全部时间')
        ->and(array_column($historical['operator']['recentEvents'], 'id'))->toBe([$before]);
    ok(request('PUT', DATE, ['defaultDateRange' => ['kind' => 'preset', 'preset' => 'today']]), 200);
    $liveKind = array_column($dashboard['data']['operator']['kindCounts'], 'href', 'kind')['receipt'];
    foreach ([$liveKind, $historical['operator']['recentEvents'][0]['href']] as $link) {
        expect($link)->toContain('periodMode=explicit');
        expect($link)->not->toContain('from=');
        expect($link)->not->toContain('through=');
        $props = pageProps($link);
        expect($props['inheritedRange'])->toBeNull()
            ->and($props['data']['query'])->toMatchArray(['from' => null, 'through' => null])
            ->and(array_column($props['data']['rows'], 'id'))->toBe([$before]);
    }
    error(request('GET', '/dashboard?profile=operator&movementPeriod=all&from=2026-10-15&through=2026-10-15'),
        422, 'INVALID_FIELD', '/movementPeriod');
    error(request('GET', '/dashboard?profile=operator&movementPeriod=weekly'), 422, 'INVALID_FIELD', '/movementPeriod');
    error(request('GET', '/dashboard?movementPeriod=all'), 422, 'INVALID_FIELD', '/movementPeriod');
    expect(pageProps('/dashboard?periodMode=explicit')['data']['operator']['recentEvents'])->toBe([]);
});

test('inherited movement pagination keeps sampled bounds while a new visit resamples the account range', function (): void {
    new Intake;
    ok(request('PUT', DATE, ['defaultDateRange' => ['kind' => 'rolling', 'days' => 2]]), 200);
    $earlier = post('/receipts', receipt(Fixture::ROOM), '2026-10-14T16:00:00.000000Z')['eventId'];
    $later = post('/receipts', receipt(Fixture::ROOM))['eventId'];
    $href = '/browse/movements';
    $first = pageProps(path($href, OPERATOR + ['limit' => 1]))['data'];
    expect(array_column($first['rows'], 'id'))->toBe([$later])
        ->and($first['query'])->toMatchArray(['from' => '2026-10-14', 'through' => '2026-10-15'])
        ->and($first['nextCursor'])->toBeString();

    $query = [];
    foreach ($first['query'] as $field => $value) {
        if ($value !== null && $value !== []) {
            $query[$field] = match (true) {
                is_array($value) => implode(',', $value),
                is_bool($value) => $value ? 'true' : 'false',
                default => $value,
            };
        }
    }
    $nextDay = '2026-10-16T16:00:00.000000Z';
    $next = get($href, $query + ['cursor' => $first['nextCursor'], 'limit' => 1], time: $nextDay);
    expect(array_column($next['rows'], 'id'))->toBe([$earlier])
        ->and($next['query'])->toMatchArray(['from' => '2026-10-14', 'through' => '2026-10-15']);
    $revisit = pageProps(path($href, OPERATOR + ['periodMode' => 'default']), time: $nextDay)['data'];
    expect($revisit['query'])->toMatchArray(['from' => '2026-10-15', 'through' => '2026-10-16'])
        ->and(array_column($revisit['rows'], 'id'))->toBe([$later]);
});
