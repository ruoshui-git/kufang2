<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use Throwable;

final class ExportDeadline
{
    private readonly int $expires;

    public function __construct(float $seconds = 120, ?int $expires = null)
    {
        $this->expires = $expires ?? hrtime(true) + (int) ($seconds * 1_000_000_000);
    }

    public function expires(): int
    {
        return $this->expires;
    }

    public function remaining(): float
    {
        $seconds = ($this->expires - hrtime(true)) / 1_000_000_000;
        ApiError::require($seconds > 0, 'LIMIT');

        return $seconds;
    }

    public function constrain(Store $store): void
    {
        $milliseconds = max(1, (int) floor($this->remaining() * 1000));
        // transaction_timeout also applies when several individually short
        // statements, cursor batches or lock waits consume the SQL budget.
        $store->db->statement("SET LOCAL transaction_timeout = '{$milliseconds}ms'");
        $store->db->statement("SET LOCAL statement_timeout = '{$milliseconds}ms'");
    }

    public function wasExceeded(Throwable $error): bool
    {
        if (in_array((string) $error->getCode(), ['57014', '25P04'], true)) {
            return true;
        }
        // libpq can lose the server's terminal SQLSTATE. Laravel's rollback
        // may then surface PDO's connection error instead of the first query.
        $message = $error->getMessage();

        return hrtime(true) + 1_000_000 >= $this->expires
            && (str_contains($message, 'server closed the connection') || str_contains($message, 'no connection to the server'));
    }
}
