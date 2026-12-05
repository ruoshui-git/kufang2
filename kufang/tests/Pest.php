<?php

use App\Domain\Shared\Wire;

function uid(int $number): string
{
    return sprintf('00000000-0000-4000-8000-%012d', $number);
}

function testDsn(): string
{
    return sprintf('pgsql:host=%s;port=%s;dbname=%s',
        getenv('DB_HOST') ?: 'db', getenv('DB_PORT') ?: '5432', getenv('DB_DATABASE') ?: 'kufang');
}

function fixtureDb(): PDO
{
    return new PDO(testDsn(), 'fixture_owner', (string) getenv('KUFANG_FIXTURE_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function testOrigin(): string
{
    return rtrim((string) (getenv('KUFANG_PUBLIC_ORIGIN') ?: testBaseUrl()), '/');
}

function testBaseUrl(): string
{
    return rtrim((string) (getenv('KUFANG_TEST_BASE_URL') ?: getenv('KUFANG_PUBLIC_ORIGIN') ?: 'http://127.0.0.1:8300'), '/');
}

function testSocket(): string
{
    $url = parse_url(testBaseUrl());

    return 'tcp://'.$url['host'].':'.($url['port'] ?? 80);
}

function testHost(): string
{
    $url = parse_url(testOrigin());

    return $url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
}

/** @return list<string> */
function workerCommand(?string $id = null): array
{
    $launcher = getenv('KUFANG_TEST_ENGINE_RUN');
    $command = $launcher === false || $launcher === ''
        ? [PHP_BINARY, 'artisan', 'kufang:worker-once']
        : [$launcher, 'worker-once'];

    return $id === null ? $command : [...$command, $id];
}

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function workerEnvironment(array $overrides = []): array
{
    if (getenv('KUFANG_TEST_ENGINE_RUN')) {
        return $overrides + getenv();
    }

    return $overrides + [
        'DB_USERNAME' => 'kufang_worker_runtime',
        'DB_PASSWORD' => (string) getenv('KUFANG_TEST_WORKER_DB_PASSWORD'),
    ] + getenv();
}

/** @return array{string, string} */
function tokens(int $actor): array
{
    return [str_repeat(chr($actor), 32), str_repeat(chr($actor + 1), 32)];
}

/**
 * @param  array<string, string>  $headers
 * @return array{http: array{method: string, ignore_errors: bool, timeout: int, follow_location: int, header: string, content: string}}
 */
function httpOptions(string $method, ?string $body, int $actor, array $headers): array
{
    [$session, $csrf] = tokens($actor);
    $base = [
        'Cookie' => 'kufang_session='.Wire::base64url($session),
        'X-CSRF-Token' => Wire::base64url($csrf),
        'Content-Type' => 'application/json',
        'Idempotency-Key' => sprintf('a0000000-0000-4000-8000-%012x', random_int(1, 0xFFFFFFFFFFFF)),
        'Connection' => 'close',
    ];

    return ['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 18, 'follow_location' => 0,
        'header' => implode("\r\n", array_map(static fn ($k, $v) => "$k: $v", array_keys($headers + $base), $headers + $base)),
        'content' => $body ?? '',
    ]];
}

/**
 * @param  array<string, mixed>|string|null  $body
 * @param  array<string, string>  $headers
 * @return array{int, array<string, mixed>, list<string>}
 */
function send(string $method, string $path, array|string|null $body = null, int $actor = 80, array $headers = []): array
{
    $bytes = is_array($body) ? Wire::canonical((object) $body) : $body;
    [$status, $response, $headers] = sendRaw($method, '/api/v1'.$path, $bytes, $actor, $headers);
    try {
        $json = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException($response, previous: $exception);
    }

    return [$status, $json, $headers];
}

/**
 * @param  array<string, string>  $headers
 * @return array{int, string, list<string>}
 */
function sendRaw(string $method, string $path, ?string $bytes = null, int $actor = 80, array $headers = [], ?string $source = null): array
{
    $context = stream_context_create(httpOptions($method, $bytes, $actor, $headers)
        + ($source === null ? [] : ['socket' => ['bindto' => $source.':0']]));
    $stream = fopen(testBaseUrl().$path, 'r', false, $context);
    $response = stream_get_contents($stream);
    $metadata = stream_get_meta_data($stream);
    fclose($stream);
    $status = (int) explode(' ', $metadata['wrapper_data'][0], 3)[1];

    return [$status, $response, $metadata['wrapper_data']];
}

/** @param array{0: int, 1: array<string, mixed>, 2?: list<string>} $result */
function assertError(array $result, int $status, string $code, ?string $pointer = null): void
{
    expect($result[0])->toBe($status)->and($result[1])->toBe(['error' => ['code' => $code, 'field' => $pointer]]);
}

/**
 * @param  array{int, array<string, mixed>, list<string>}  $result
 * @return array<string, mixed>
 */
function data(array $result, int $status = 201): array
{
    expect($result[0])->toBe($status, json_encode($result[1]));

    return $result[1]['data'];
}
