<?php

namespace Tests\Feature\M3Blackbox;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M5Blackbox\canonical;

require_once __DIR__.'/../M5Blackbox/Intake.php';

const NATIVE = 'm3-native';

const WORKFLOWS = 'm3-workflows';

const INTAKE_V2 = 'm3-intake-v2';

const TRIALS = 5;

const BEFORE = '2026-10-15T15:59:00.000000Z';

const NEXT = '2026-10-15T16:01:00.000000Z';

const BAD_DIGEST = '0000000000000000000000000000000000000000000000000000000000000000';

/** @param array<string,mixed>|null $body
 * @param  array<string,string>  $headers
 */
function deny(Intake $fixture, string $method, string $path, ?array $body, int $status, string $code,
    ?string $pointer = null, int $actor = Fixture::ADMIN, array $headers = []): void
{
    $before = $fixture->snapshot();
    error(request($method, $path, $body, $actor, $headers), $status, $code, $pointer);
    expect($fixture->snapshot())->toBe($before);
}

/** @return array<string,mixed> */
function onlyRead(string $path, int $actor = Fixture::ADMIN): array
{
    $response = request('GET', $path, actor: $actor);
    $data = ok($response, 200);
    $headers = strtolower(implode("\n", $response[2]));
    expect($headers)->toMatch('/^cache-control: [^\n]*\bprivate\b/m')
        ->toMatch('/^cache-control: [^\n]*\bno-store\b/m');

    return $data;
}

/** @return array<string,mixed> */
function issue(int $place, string $quantity, int $item = Fixture::PLAIN, ?int $lot = null): array
{
    return ['purpose' => 'distribution', 'lines' => [
        line($item, $quantity, [allocation($quantity, $lot)]) + ['from' => uid($place), 'condition' => 'fit'],
    ]];
}

/** @return array<string,mixed> */
function transfer(int $from, int $to, string $quantity, int $item = Fixture::PLAIN, ?int $unit = null): array
{
    return ['lines' => [line($item, $quantity, [allocation($quantity, unit: $unit)]) + [
        'from' => uid($from), 'to' => uid($to), 'condition' => 'fit',
    ]]];
}

/** @return array<string,mixed> */
function checkout(int $place, string $quantity, int $allocationId, ?string $due = null): array
{
    return ['memberId' => uid(Fixture::MEMBER), 'dueOn' => $due, 'lines' => [
        line(Fixture::PLAIN, $quantity) + ['from' => uid($place), 'loanAllocationIds' => [uid($allocationId)]],
    ]];
}

/** @param list<int> $places
 * @param  list<array<string,mixed>>  $observations
 * @return array<string,mixed>
 */
function countInput(array $places, array $observations = [], ?string $observedAt = null): array
{
    return ['placeIds' => array_map(uid(...), $places), 'observations' => $observations, 'observedAt' => $observedAt];
}

/** @return array<string,string> */
function clock(string $instant): array
{
    return ['X-P3A-Clock' => $instant];
}

/** @return array<string,mixed> */
function balance(int $place, int $item = Fixture::PLAIN): array
{
    return onlyRead('/balances?'.http_build_query(['placeId' => uid($place), 'itemId' => uid($item)]));
}

/** @param array{int,array<string,mixed>,list<string>} $response
 * @param  array<string,mixed>  $expected
 */
function nativeReplay(array $response, array $expected, int $status = 201): void
{
    expect(canonical(ok($response, $status)))->toBe(canonical($expected))
        ->and(array_map(strtolower(...), $response[2]))->toContain('idempotency-replayed: true');
}

/** @return array<string,int> */
function totals(Intake $fixture): array
{
    $tables = ['event', 'stock_delta', 'loan_delta', 'request_receipt', 'retained_reference', 'outbox'];

    return array_combine($tables, array_map($fixture->count(...), $tables));
}

/** @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function createDraft(int $id, string $kind, array $input): array
{
    return ok(request('POST', '/drafts', ['id' => uid($id), 'kind' => $kind, 'input' => $input]));
}

/** @param array<string,mixed> $input */
function saveDraft(string $path, array $input, int $version, int $requestKey): void
{
    $saved = ok(request('PUT', $path, ['expectedVersion' => $version, 'input' => $input], headers: key($requestKey)), 200);
    expect($saved['version'])->toBe($version + 1);
}

/** @return array{uploadId:string,filename:string} */
function upload(int $width, int $actor, int $requestKey): array
{
    ob_start();
    imagepng(imagecreatetruecolor($width, 1));
    $bytes = (string) ob_get_clean();
    [$status, $json] = send('POST', '/uploads', $bytes, $actor, key($requestKey) + [
        'Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $bytes),
    ]);
    expect($status)->toBe(201)->and($json['data']['digest'])->toBe(hash('sha256', $bytes));

    return ['uploadId' => $json['data']['uploadId'], 'filename' => "fixture-$width.png"];
}

function assertOriginal(string $attachment, int $width, int $actor): void
{
    [$status, $bytes, $headers] = sendRaw('GET', '/api/v1/attachments/'.$attachment.'/original', actor: $actor);
    expect($status)->toBe(200)->and(getimagesizefromstring($bytes)[0] ?? null)->toBe($width);
    $private = strtolower(implode("\n", $headers));
    expect($private)->toMatch('/^cache-control: [^\n]*\bprivate\b/m')
        ->toMatch('/^cache-control: [^\n]*\bno-store\b/m');
}
