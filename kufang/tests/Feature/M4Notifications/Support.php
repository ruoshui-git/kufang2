<?php

namespace Tests\Feature\M4Notifications;

use App\Domain\Shared\Wire;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/../M2Blackbox/Requests.php';

function worker(string $id, string $clock = Fixture::NOW): void
{
    run(workerCommand($id), $clock);
}

/** @param list<string> $command
 * @param  array<string, string>  $extra
 */
function run(array $command, string $clock = Fixture::NOW, array $extra = []): Process
{
    $process = new Process($command, null, workerEnvironment(['P3B_WORKER_CLOCK' => $clock] + $extra));
    $process->mustRun();

    return $process;
}

/** @return array<string, mixed> */
function inbox(int $actor, string $query = ''): array
{
    return ok(request('GET', '/inbox'.$query, actor: $actor), 200);
}

function job(Fixture $fixture, string $topic, string $key): string
{
    $rows = $fixture->sql('SELECT id FROM outbox WHERE topic = ? AND effect_key = ?', [$topic, $key]);
    expect($rows)->toHaveCount(1);

    return (string) $rows[0]['id'];
}

/** @return list<array<string,mixed>> */
function deliveries(): array
{
    return mock('GET', '/deliveries');
}

/** @param array<string, mixed>|null $body
 * @return list<array<string, mixed>>
 */
function mock(string $method, string $path, ?array $body = null): array
{
    $options = ['method' => $method, 'timeout' => 2, 'follow_location' => 0];
    if ($body !== null) {
        $options += ['content' => Wire::canonical($body), 'header' => 'Content-Type: application/json'];
    }
    $response = file_get_contents('http://push-mock:8081'.$path, context: stream_context_create(['http' => $options]));
    if ($response === false) {
        throw new RuntimeException('Local mock push failed.');
    }

    return $response === '' ? [] : json_decode($response, true, 512, JSON_THROW_ON_ERROR);
}

function noMock(): bool
{
    return getenv('KUFANG_PUSH_TEST_MOCK') !== '1' || getenv('KUFANG_PUSH_VAPID_PUBLIC_KEY') === false;
}
