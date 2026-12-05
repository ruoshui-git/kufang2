<?php

namespace Tests\Feature\M2Blackbox;

use RuntimeException;

/** @param array<string,mixed>|null $body
 * @param  array<string,string>  $headers
 * @return array{int, array<string,mixed>, list<string>}
 */
function request(string $method, string $path, ?array $body = null, int $actor = Fixture::ADMIN, array $headers = []): array
{
    [$status, $bytes, $responseHeaders] = \sendRaw($method, '/api/v1'.$path,
        $body === null ? null : json_encode((object) $body, JSON_THROW_ON_ERROR), $actor, $headers);
    $json = json_decode($bytes, true);
    if (! is_array($json)) {
        throw new RuntimeException("$method $path returned HTTP $status without a JSON envelope.");
    }

    return [$status, $json, $responseHeaders];
}

/** @param array{int, array<string,mixed>, list<string>} $response
 * @return array<string,mixed>
 */
function ok(array $response, int $status = 201): array
{
    \expect($response[0])->toBe($status, json_encode($response[1], JSON_THROW_ON_ERROR));

    return $response[1]['data'];
}

/** @param array{int, array<string,mixed>, list<string>} $response */
function error(array $response, int $status, string $code, ?string $field = null): void
{
    \expect($response[0])->toBe($status, json_encode($response[1], JSON_THROW_ON_ERROR));
    \expect($response[1])->toBe(['error' => ['code' => $code, 'field' => $field]]);
}

/** @param array<string,mixed>|null $input
 * @param  array<string,string>  $headers
 */
function denied(Fixture $fixture, string $method, string $path, ?array $input, int $status, string $code,
    ?string $field = null, int $actor = Fixture::ADMIN, array $headers = []): void
{
    $before = $fixture->snapshot();
    error(request($method, $path, $input, $actor, $headers), $status, $code, $field);
    \expect($fixture->snapshot())->toBe($before);
}

/** @return array{lotId:?string,unitId:?string,qty:string} */
function allocation(string $qty, ?int $lot = null, ?int $unit = null): array
{
    return ['lotId' => $lot === null ? null : \uid($lot), 'unitId' => $unit === null ? null : \uid($unit), 'qty' => $qty];
}

/** @param list<array<string,mixed>>|null $allocations
 * @return array<string,mixed>
 */
function line(int $item, string $qty, ?array $allocations = null, string $entryUnit = 'm2ea'): array
{
    return ['itemId' => \uid($item), 'entryUnit' => $entryUnit, 'qty' => $qty, 'allocations' => $allocations ?? [allocation($qty)]];
}

/** @param list<array<string,mixed>>|null $allocations
 * @return array<string,mixed>
 */
function receipt(int $place, int $item = Fixture::PLAIN, string $qty = '1', ?array $allocations = null): array
{
    return ['lines' => [line($item, $qty, $allocations) + ['to' => \uid($place)]]];
}

/** @param list<array<string,mixed>>|null $allocations
 * @return array<string,mixed>
 */
function opening(int $place, int $item = Fixture::PLAIN, string $qty = '1', ?array $allocations = null): array
{
    return ['itemId' => \uid($item), 'placeId' => \uid($place), 'qty' => $qty, 'condition' => 'fit',
        'effectiveAt' => Fixture::NOW, 'allocations' => $allocations ?? [allocation($qty)]];
}

/** @return array<string,mixed> */
function lot(int $id, ?string $first, ?string $last, string $precision = 'day'): array
{
    return ['id' => \uid($id), 'itemId' => \uid(Fixture::LOT), 'code' => 'M2-LOT-'.$id, 'manufacturedOn' => null,
        'precision' => $precision, 'first' => $first, 'last' => $last, 'sourceNote' => null];
}

/** @return array<string,mixed> */
function reverse(string $event): array
{
    return ok(request('POST', '/events/'.$event.'/corrections', ['mode' => 'reverse', 'reason' => 'M2 fixture reversal']));
}

/** @param array<string,string> $query
 * @return list<array<string,mixed>>
 */
function holdings(array $query, int $actor = Fixture::ADMIN): array
{
    return ok(request('GET', '/holdings?'.http_build_query($query), actor: $actor), 200)['rows'];
}

/** @return array<string,mixed> */
function currentPlace(int $place, int $actor = Fixture::ADMIN): array
{
    return ok(request('GET', '/places/'.\uid($place), actor: $actor), 200);
}

/** @return array{Idempotency-Key:string} */
function key(int $id): array
{
    return ['Idempotency-Key' => \uid($id)];
}
