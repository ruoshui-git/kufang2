<?php

namespace Tests\Feature\M5Blackbox;

use PDO;
use RuntimeException;

final class Http
{
    /**
     * @param  array<string,mixed>  $body
     * @param  array<string,string>  $headers
     * @return array{string,string,string,array<string,string>}
     */
    public static function native(string $method, string $path, array $body, int $actor = Intake::ADMIN, array $headers = []): array
    {
        $bytes = json_encode((object) $body, JSON_THROW_ON_ERROR);
        $native = \httpOptions($method, $bytes, $actor, $headers)['http'];
        $headerLines = explode("\r\n", $native['header']);
        $credentials = [];
        foreach ($headerLines as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $credentials[$name] = $value;
        }

        return [$method, '/api/v1'.$path, $bytes, $credentials];
    }

    /**
     * @param  array{string,string,?string,array<string,string>}  $request
     * @param  array<string,string>  $headers
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    public static function send(array $request, array $headers = []): array
    {
        $socket = self::dispatch($request, $headers);
        try {
            return self::read($socket);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param  array{string,string,?string,array<string,string>}  $request
     * @param  array<string,string>  $headers
     * @return resource
     */
    public static function dispatch(array $request, array $headers = [])
    {
        [$method, $path, $bytes, $requestHeaders] = $request;
        $headers += $requestHeaders + ['Content-Type' => 'application/json', 'Connection' => 'close',
            'Host' => \testHost(), 'Content-Length' => (string) strlen($bytes ?? '')];
        $lines = ["$method $path HTTP/1.0"];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $wire = implode("\r\n", $lines)."\r\n\r\n".($bytes ?? '');
        $socket = stream_socket_client(\testSocket(), timeout: 5);
        if ($socket === false) {
            throw new RuntimeException('Could not connect to the disposable HTTP server.');
        }
        stream_set_timeout($socket, 15);
        if (fwrite($socket, $wire) !== strlen($wire)) {
            fclose($socket);
            throw new RuntimeException("Could not submit $method $path.");
        }

        return $socket;
    }

    /**
     * @param  resource  $socket
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    public static function read($socket): array
    {
        $wire = stream_get_contents($socket);
        $parts = is_string($wire) ? explode("\r\n\r\n", $wire, 2) : [];
        if (! isset($parts[1]) || stream_get_meta_data($socket)['timed_out']) {
            throw new RuntimeException('The scheduled HTTP response did not complete.');
        }
        $lines = explode("\r\n", $parts[0]);
        $status = (int) explode(' ', array_shift($lines), 3)[1];
        $headers = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower($name)] = trim($value);
        }
        $body = json_decode($parts[1], true);
        if (! is_array($body)) {
            throw new RuntimeException("HTTP $status did not return a JSON envelope.");
        }

        return [$status, $body, $headers];
    }
}

final class Barrier
{
    public const LOCK_CLASS = 1345536257;

    private readonly PDO $controller;

    public function __construct(private readonly int $gate)
    {
        $this->controller = \fixtureDb();
    }

    public function hold(callable $operation): mixed
    {
        $lock = self::LOCK_CLASS.', '.$this->gate;
        $this->controller->exec("SELECT pg_advisory_lock($lock)");
        try {
            return $operation();
        } finally {
            $this->controller->exec("SELECT pg_advisory_unlock($lock)");
        }
    }

    public function pid(int $waitSeconds = 5): int
    {
        return $this->observe('SELECT pid FROM pg_locks WHERE locktype = \'advisory\' AND classid = '.self::LOCK_CLASS.
            ' AND objid = ? AND NOT granted', $this->gate, 'writer reaching its gate', $waitSeconds);
    }

    public function blockedBy(int $pid): int
    {
        return $this->observe('SELECT pid FROM pg_stat_activity WHERE ?::integer = ANY(pg_blocking_pids(pid))',
            $pid, 'second writer waiting on the first');
    }

    private function observe(string $sql, int $parameter, string $checkpoint, int $waitSeconds = 5): int
    {
        $query = $this->controller->prepare($sql);
        $until = hrtime(true) + $waitSeconds * 1_000_000_000;
        do {
            $query->execute([$parameter]);
            $pid = $query->fetchColumn();
            if ($pid !== false) {
                return (int) $pid;
            }
            usleep(10_000);
        } while (hrtime(true) < $until);

        throw new RuntimeException("PostgreSQL did not observe $checkpoint.");
    }

    /**
     * Receive after the writer's transaction guard has been released.
     *
     * @param  array{string,string,?string,array<string,string>}  $first
     * @param  array{string,string,?string,array<string,string>}  $second
     * @return list<array{int,array<string,mixed>,array<string,string>}>
     */
    public function compete(array $first, array $second, callable $checkHeld): array
    {
        $firstSocket = $secondSocket = null;
        try {
            $this->hold(function () use ($first, $second, $checkHeld, &$firstSocket, &$secondSocket): void {
                $firstSocket = Http::dispatch($first, ['X-P3A-Gate-Before-Commit' => (string) $this->gate]);
                $firstPid = $this->pid();
                $secondSocket = Http::dispatch($second);
                \expect($this->blockedBy($firstPid))->not->toBe($firstPid);
                $checkHeld();
            });

            return [Http::read($firstSocket), Http::read($secondSocket)];
        } finally {
            foreach ([$firstSocket, $secondSocket] as $socket) {
                if (is_resource($socket)) {
                    fclose($socket);
                }
            }
        }
    }
}

/**
 * @param  array{int,array<string,mixed>,array<string,string>}  $response
 * @return array<string,mixed>
 */
function accept(array $response, int $status = 201): array
{
    \expect($response[0])->toBe($status, json_encode($response[1], JSON_THROW_ON_ERROR));
    \expect($response[2]['cache-control'] ?? '')->toContain('private')->toContain('no-store');

    return $response[1]['data'];
}

/** @param array{int,array<string,mixed>,array<string,string>} $response */
function reject(array $response, int $status, string $code, ?string $field = null): void
{
    \expect($response[0])->toBe($status, json_encode($response[1], JSON_THROW_ON_ERROR));
    \expect($response[1])->toEqual(['error' => ['code' => $code, 'field' => $field]]);
    \expect($response[2]['cache-control'] ?? '')->toContain('private')->toContain('no-store');
}

/**
 * @param  array{int,array<string,mixed>,array<string,string>}  $response
 * @param  array<string,mixed>  $original
 */
function replayed(array $response, array $original, int $status = 201): void
{
    \expect(canonical(accept($response, $status)))->toBe(canonical($original));
    \expect($response[2]['idempotency-replayed'] ?? null)->toBe('true');
}

/**
 * @param  array<mixed>  $actual
 * @param  array<mixed>  $expected
 */
function sameValue(array $actual, array $expected): void
{
    \expect(canonical($actual))->toBe(canonical($expected));
}
