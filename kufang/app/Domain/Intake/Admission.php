<?php

namespace App\Domain\Intake;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use DateTimeImmutable;
use PDO;
use PDOException;

final class Admission
{
    public const BODY_LIMIT = 16 * 1024 * 1024;

    public static function retryAfter(string $now): string
    {
        return (string) (60 - ((new DateTimeImmutable($now))->getTimestamp() % 60));
    }

    public static function authorize(Store $store, ExecutionContext $hooks, ?string $digest, string $now): string
    {
        $address = inet_pton($hooks->sourceAddress() ?: '127.0.0.1') ?: "\0\0\0\0";
        if (str_starts_with($address, str_repeat("\0", 10)."\xff\xff")) {
            $address = substr($address, 12);
        }
        $network = bin2hex(substr($address, 0, strlen($address) === 4 ? 3 : 8));
        $minute = intdiv((new DateTimeImmutable($now))->getTimestamp(), 60);
        try {
            // The ingress's FPM pool shares these counters on tmpfs. One SQLite
            // transaction admits both buckets or neither, across all workers.
            $counters = new PDO('sqlite:/dev/shm/kufang-intake-admission.sqlite');
            $counters->exec('PRAGMA busy_timeout = 250');
            $counters->exec('CREATE TABLE IF NOT EXISTS bucket (
                minute INTEGER NOT NULL, key TEXT NOT NULL, calls INTEGER NOT NULL, failures INTEGER NOT NULL,
                PRIMARY KEY (minute, key)
            ) WITHOUT ROWID');
            $counters->exec('BEGIN IMMEDIATE');
            [$total, $failed] = self::count($counters, $minute, 'network:'.$network);
            ApiError::require($total < 300, 'THROTTLED');
            $credential = Token::credential($store, $digest, $now);
            if ($credential === null) {
                ApiError::require($failed < 10, 'THROTTLED');
                self::increment($counters, $minute, 'network:'.$network, true);
            } else {
                $key = 'token:'.$credential->id;
                [$calls] = self::count($counters, $minute, $key);
                ApiError::require($calls < 120, 'THROTTLED');
                self::increment($counters, $minute, $key, false);
                self::increment($counters, $minute, 'network:'.$network, false);
            }
            $counters->prepare('DELETE FROM bucket WHERE minute < ?')->execute([$minute - 1]);
            $counters->exec('COMMIT');
        } catch (PDOException $error) {
            // PostgreSQL errors retain their original SQLSTATE for API handling.
            if (! isset($counters) || str_starts_with((string) $error->getCode(), 'HY')) {
                throw new ApiError('RETRYABLE');
            }
            throw $error;
        }
        ApiError::require($credential !== null, 'UNAUTHENTICATED');

        return $credential->account_id;
    }

    /** @return array{int,int} */
    private static function count(PDO $counters, int $minute, string $key): array
    {
        $statement = $counters->prepare('SELECT calls, failures FROM bucket WHERE minute = ? AND key = ?');
        $statement->execute([$minute, $key]);

        return $statement->fetch(PDO::FETCH_NUM) ?: [0, 0];
    }

    private static function increment(PDO $counters, int $minute, string $key, bool $failure): void
    {
        $counters->prepare('INSERT INTO bucket VALUES (?, ?, 1, ?)
            ON CONFLICT (minute, key) DO UPDATE SET calls = calls + 1, failures = failures + excluded.failures')
            ->execute([$minute, $key, (int) $failure]);
    }
}
