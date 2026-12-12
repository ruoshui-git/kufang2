<?php

namespace Tests\Feature\M4Blackbox;

use RuntimeException;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/../M2Blackbox/Requests.php';

const GROUP = 'm4-blackbox';

const A = Fixture::ROOM;

const B = Fixture::OTHER_ROOM;

const ADMIN = Fixture::ADMIN;

const WEST = Fixture::WEST;

const EAST = Fixture::EAST;

const READER = Fixture::OTHER_ADMIN;

const ITEM = Fixture::PLAIN;

const LOT_ITEM = Fixture::LOT;

const WEIGHT = 234;

const BASELINE = '2026-10-14T16:00:00.000000Z';

const NOW = Fixture::NOW;

const LATER = '2026-10-16T12:00:00.000000Z';

function seed(): Fixture
{
    $fixture = new Fixture;
    $fixture->reset();

    return $fixture;
}

/** @return array<string, string> */
function clock(string $time = NOW): array
{
    return ['X-P3A-Clock' => $time];
}

/**
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function post(string $path, array $body, string $time = NOW, int $actor = ADMIN, int $status = 201): array
{
    return ok(request('POST', $path, $body, $actor, clock($time)), $status);
}

/**
 * @param  array<string, scalar>  $query
 * @return array<string, mixed>
 */
function get(string $path, array $query = [], int $actor = ADMIN, string $time = NOW): array
{
    $response = request('GET', path($path, $query), actor: $actor, headers: clock($time));
    $result = ok($response, 200);
    $cacheHeaders = strtolower(implode("\n", $response[2]));
    expect($cacheHeaders)->toMatch('/^cache-control: [^\n]*\bprivate\b/m')
        ->toMatch('/^cache-control: [^\n]*\bno-store\b/m');

    return $result;
}

/** @param array<string, scalar> $query */
function path(string $path, array $query): string
{
    return $query === [] ? $path : $path.'?'.http_build_query($query, arg_separator: '&', encoding_type: PHP_QUERY_RFC3986);
}

/**
 * @param  array<string, mixed>  $totals
 * @return array<string, array<string, string>>
 */
function quantities(array $totals): array
{
    return array_column($totals['byUnit'], 'quantities', 'baseUnit');
}

function weightedItem(Fixture $fixture, string $name = 'Synthetic weight'): void
{
    $fixture->sql("INSERT INTO unit (code,label,quantity_scale) VALUES ('m4kg','m4kg',6)");
    $fixture->sql("INSERT INTO item (id,name,base_unit,tracking) VALUES (?,?,'m4kg','none')", [uid(WEIGHT), $name]);
    $fixture->sql("INSERT INTO item_code (code,item_id,canonical) VALUES ('M4-WEIGHT',?,true)", [uid(WEIGHT)]);
}

/**
 * @param  list<array<string, mixed>>  $observations
 * @param  list<int>  $places
 * @return array<string, mixed>
 */
function countAt(int $id, array $observations, array $places, string $time): array
{
    $review = post('/counts', ['id' => uid($id), 'placeIds' => array_map(uid(...), $places),
        'observedAt' => $time, 'observations' => $observations], $time);

    return post('/counts/'.uid($id).'/confirm', ['reviewDigest' => $review['reviewDigest']], $time);
}

/** @return array{key: array<string, string|null>, qty: string} */
function observation(int $place, string $qty, int $item = ITEM): array
{
    return [
        'key' => ['placeId' => uid($place), 'itemId' => uid($item), 'lotId' => null, 'unitId' => null, 'condition' => 'fit'],
        'qty' => $qty,
    ];
}

/** @param array<int, list<string>> $scopes */
function grants(int $actor, array $scopes): void
{
    $grants = [];
    foreach ($scopes as $place => $names) {
        foreach ($names as $name) {
            $grants[] = ['name' => $name, 'placeId' => $place === 0 ? null : uid($place), 'mode' => 'direct'];
        }
    }
    ok(request('PUT', '/admin/grants', ['accountId' => uid($actor), 'grants' => $grants], headers: clock()), 200);
}

/** @param array<string, string> $environment */
function worker(string $time = NOW, array $environment = []): void
{
    [$process, $log] = startWorker($time, $environment);
    finishWorker($process, $log);
}

/**
 * @param  array<string, string>  $environment
 * @return array{resource, resource}
 */
function startWorker(string $time, array $environment = [], ?string $jobId = null): array
{
    $log = tmpfile();
    if ($log === false) {
        throw new RuntimeException('Could not create a worker log.');
    }
    $process = proc_open(workerCommand($jobId), [1 => $log, 2 => $log], $pipes,
        env_vars: workerEnvironment(['P3B_WORKER_CLOCK' => $time] + $environment));
    if (! is_resource($process)) {
        fclose($log);
        throw new RuntimeException('Could not start the test worker.');
    }

    return [$process, $log];
}

/**
 * @param  resource  $process
 * @param  resource  $log
 */
function finishWorker($process, $log): void
{
    try {
        $status = proc_close($process);
        rewind($log);
        expect($status)->toBe(0, stream_get_contents($log));
    } finally {
        fclose($log);
    }
}

/**
 * @param  callable(): array<string, mixed>  $read
 * @param  callable(array<string, mixed>): bool  $done
 * @return array<string, mixed>
 */
function workUntil(callable $read, callable $done, string $time = NOW): array
{
    // worker-once claims one job. Fan-out and native jobs may precede the target.
    $result = $read();
    for ($attempt = 0; $attempt < 24 && ! $done($result); $attempt++) {
        worker($time);
        $result = $read();
    }
    if ($done($result)) {
        return $result;
    }

    throw new RuntimeException('The target HTTP state did not become visible after 24 worker claims.');
}

function privateBytes(string $path, int $actor = ADMIN, string $time = NOW): string
{
    [$status, $body, $headers] = sendRaw('GET', '/api/v1'.$path, actor: $actor, headers: clock($time));
    expect($status)->toBe(200);
    expect(strtolower(implode("\n", $headers)))->toMatch('/^cache-control: [^\n]*\bprivate\b/m')
        ->toMatch('/^cache-control: [^\n]*\bno-store\b/m');

    return $body;
}

/**
 * Adapter for the disposable scheduler, sweep and mock provider controls.
 * The executable belongs to the integration harness and returns JSON on stdout.
 * No production route or database table is used as a substitute for these controls.
 *
 * sweep <clock> <horizonSeconds> and digest <clock> return an empty JSON object.
 * push-reset <clock> <label>... returns a label-to-mock-endpoint map.
 * push-deliveries <clock> returns the provider's recorded requests as {endpoint} rows.
 *
 * @return array<array-key, mixed>
 */
function fixtureControl(string $operation, string $time, string ...$args): array
{
    $command = getenv('KUFANG_M4_S0_CONTROL');
    if ($command === false || ! is_executable($command)) {
        throw new RuntimeException("S0 requires a disposable test control for $operation (KUFANG_M4_S0_CONTROL).");
    }

    $log = tmpfile();
    $output = tmpfile();
    $process = proc_open([$command, $operation, $time, ...$args], [1 => $output, 2 => $log], $pipes);
    if (! is_resource($process)) {
        fclose($log);
        fclose($output);
        throw new RuntimeException("Could not start the disposable test control for $operation.");
    }
    try {
        $status = proc_close($process);
        rewind($log);
        rewind($output);
        expect($status)->toBe(0, stream_get_contents($log));

        return json_decode(stream_get_contents($output), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        fclose($log);
        fclose($output);
    }
}

/** @return array<string,mixed> */
function pageProps(string $href, int $actor = ADMIN, string $time = NOW, int $expected = 200): array
{
    [$status, $body] = \sendRaw('GET', $href, actor: $actor, headers: clock($time) + ['X-Inertia' => 'true']);
    expect($status)->toBe($expected);

    return json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props'];
}
