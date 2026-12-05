<?php

namespace Tests\Feature\M2Blackbox;

use PDO;
use RuntimeException;

final class Schedule
{
    // The existing M1 provider parks successful transactions in this namespace.
    private const GATE_CLASS = 1345536257;

    private const GATE = 7021;

    /**
     * Park the first request before commit and require PostgreSQL to show the
     * second waiting on that backend before releasing the gate.
     *
     * @param  array{string,string,array<string,mixed>,int}  $first
     * @param  array{string,string,array<string,mixed>,int}  $second
     * @return array{array{int,array<string,mixed>,list<string>},array{int,array<string,mixed>,list<string>}}
     */
    public static function run(Fixture $fixture, array $first, array $second): array
    {
        $controller = \fixtureDb();
        $lock = self::GATE_CLASS.', '.self::GATE;
        $before = $fixture->snapshot();
        $firstSocket = $secondSocket = null;
        $controller->exec("SELECT pg_advisory_lock($lock)");
        try {
            try {
                $firstSocket = self::dispatch($first, ['X-P3A-Gate-Before-Commit' => (string) self::GATE]);
                $firstPid = self::awaitBackend($fixture->db,
                    "SELECT pid FROM pg_locks WHERE locktype = 'advisory' AND classid = ".self::GATE_CLASS.
                    ' AND objid = ? AND NOT granted', self::GATE, $first[0].' '.$first[1].' before-commit gate');
                $secondSocket = self::dispatch($second);
                $secondPid = self::awaitBackend($fixture->db,
                    'SELECT pid FROM pg_stat_activity WHERE ?::integer = ANY(pg_blocking_pids(pid))',
                    $firstPid, $second[0].' '.$second[1].' waiting on first writer');
                \expect($secondPid)->not->toBe($firstPid);
                \expect($fixture->snapshot())->toBe($before);
            } finally {
                $controller->exec("SELECT pg_advisory_unlock($lock)");
            }

            return [self::response($firstSocket), self::response($secondSocket)];
        } finally {
            foreach ([$firstSocket, $secondSocket] as $socket) {
                if (is_resource($socket)) {
                    fclose($socket);
                }
            }
        }
    }

    /** @param array{string,string,array<string,mixed>,int} $request
     * @param  array<string,string>  $headers
     * @return resource
     */
    private static function dispatch(array $request, array $headers = [])
    {
        [$method, $path, $body, $actor] = $request;
        $bytes = json_encode((object) $body, JSON_THROW_ON_ERROR);
        $options = \httpOptions($method, $bytes, $actor, $headers)['http'];
        $socket = stream_socket_client(\testSocket());
        if ($socket === false) {
            throw new RuntimeException('Could not connect to the test HTTP server.');
        }
        stream_set_timeout($socket, 10);
        $wire = "$method /api/v1$path HTTP/1.0\r\nHost: ".\testHost()."\r\n".$options['header']
            ."\r\nContent-Length: ".strlen($bytes)."\r\n\r\n".$bytes;
        if (fwrite($socket, $wire) !== strlen($wire)) {
            fclose($socket);
            throw new RuntimeException("Could not submit $method $path to the test HTTP server.");
        }

        return $socket;
    }

    private static function awaitBackend(PDO $db, string $sql, int $value, string $checkpoint): int
    {
        $query = $db->prepare($sql);
        $until = hrtime(true) + 4_000_000_000;
        do {
            $query->execute([$value]);
            $pid = $query->fetchColumn();
            if ($pid !== false) {
                return (int) $pid;
            }
            usleep(5_000);
        } while (hrtime(true) < $until);

        throw new RuntimeException("PostgreSQL did not observe $checkpoint.");
    }

    /** @param resource $socket
     * @return array{int,array<string,mixed>,list<string>}
     */
    private static function response($socket): array
    {
        $wire = stream_get_contents($socket);
        $parts = is_string($wire) ? explode("\r\n\r\n", $wire, 2) : [];
        if (! isset($parts[1]) || stream_get_meta_data($socket)['timed_out']) {
            throw new RuntimeException('The scheduled HTTP request did not complete.');
        }
        $headers = explode("\r\n", $parts[0]);
        $status = (int) explode(' ', $headers[0], 3)[1];

        return [$status, json_decode($parts[1], true, 512, JSON_THROW_ON_ERROR), $headers];
    }
}
