<?php

namespace App\Domain\Shared;

use RuntimeException;

final class ApiError extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly ?string $field = null)
    {
        parent::__construct($error);
    }

    public function status(): int
    {
        return match ($this->error) {
            'BAD_JSON' => 400,
            'UNAUTHENTICATED' => 401,
            'FORBIDDEN', 'CSRF' => 403,
            'NOT_FOUND' => 404,
            'LIMIT' => 413,
            'UNSUPPORTED_MEDIA' => 415,
            'INVALID_FIELD', 'UNREPRESENTABLE_QTY', 'ALLOCATION_MISMATCH', 'INVALID_TIME' => 422,
            'THROTTLED' => 429,
            'INTERNAL' => 500,
            'RETRYABLE' => 503,
            default => 409,
        };
    }

    public static function require(bool $condition, string $error, ?string $field = null): void
    {
        if (! $condition) {
            throw new self($error, $field);
        }
    }
}
