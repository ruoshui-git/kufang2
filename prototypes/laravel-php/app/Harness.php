<?php

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use PDOException;

final class Harness
{
    public const CLOCK = '2026-10-15T16:00:00.000000Z';

    public function __construct(private readonly Store $store, private readonly Request $request) {}

    public function now(bool $authenticated = true): string
    {
        if (config('kufang.test_hooks')) {
            $input = $authenticated ? $this->request->header('X-P3A-Clock') : null;
            if ($input === null) {
                return self::CLOCK;
            }
            $normalized = Wire::normalize($input, 'instant');
            ApiError::require($normalized === $input, 'INVALID_FIELD');

            return $normalized;
        }

        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(Wire::INSTANT);
    }

    public function gate(string $checkpoint): void
    {
        if (! config('kufang.test_hooks')) {
            return;
        }
        $key = $this->request->header('X-P3A-Gate-'.$checkpoint);
        if ($key === null) {
            return;
        }
        ApiError::require(preg_match('/\A[1-9][0-9]{0,9}\z/', $key) === 1
            && (int) $key <= 2147483647, 'INVALID_FIELD');
        if ($checkpoint === 'After-Commit') {
            $this->waitOutside((int) $key);

            return;
        }
        $this->wait((int) $key);
    }

    public static function cli(Store $store, string $name, bool $inside = false): void
    {
        $value = getenv($name);
        if (! config('kufang.test_hooks') || $value === false || $value === '') {
            return;
        }
        ApiError::require(preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1
            && (int) $value <= 2147483647, 'INVALID_FIELD');
        $hook = new self($store, new Request);
        if ($inside) {
            $hook->wait((int) $value);
        } else {
            $hook->waitOutside((int) $value);
        }
    }

    private function waitOutside(int $key): void
    {
        // A gate belongs to the original backend. Avoid Laravel's automatic
        // retry of a lost autocommit connection when the harness kills it.
        $pdo = $this->store->db->getPdo();
        $pdo->exec("SET lock_timeout = '20s'");
        try {
            $pdo->prepare('SELECT pg_advisory_lock(1345536257, ?::integer)')->execute([$key]);
            $pdo->prepare('SELECT pg_advisory_unlock(1345536257, ?::integer)')->execute([$key]);
        } finally {
            try {
                $pdo->exec('RESET lock_timeout');
            } catch (PDOException) {
                // The terminated backend has no session settings left to reset.
            }
        }
    }

    private function wait(int $key): void
    {
        // ADV-30 can stage a thousand-line peer while this test transaction waits.
        $this->store->db->statement("SET LOCAL lock_timeout = '20s'");
        $this->store->db->select('SELECT pg_advisory_xact_lock(1345536257, ?::integer)', [$key]);
        $this->store->db->statement("SET LOCAL lock_timeout = '10s'");
    }

    public function fault(int $attempt): void
    {
        if (! config('kufang.test_hooks')) {
            return;
        }
        $value = $this->request->header('X-P3A-Fault');
        ApiError::require($value !== 'rollback-before-commit', 'RETRYABLE');
        $state = match ($value) {
            'serialization-once-before-commit' => $attempt === 0 ? '40001' : null,
            'deadlock-once-before-commit' => $attempt === 0 ? '40P01' : null,
            'serialization-always-before-commit' => '40001',
            default => null,
        };
        if ($state !== null) {
            $this->store->db->unprepared("DO \$\$ BEGIN RAISE EXCEPTION 'test posting fault' USING ERRCODE = '$state'; END \$\$");
        }
    }
}
