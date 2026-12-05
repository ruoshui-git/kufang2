<?php

namespace App\Domain\Shared;

use Illuminate\Database\LostConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;

final class DatabaseFailure
{
    public static function report(PDOException|LostConnectionException $error, string $operation, ?string $correlationId = null): string
    {
        $state = $error instanceof PDOException ? (string) ($error->errorInfo[0] ?? $error->getCode()) : '';
        $correlationId ??= (string) Str::uuid();
        // PostgreSQL diagnostics can include row values even when Laravel masks bindings.
        Log::error('Database operation failed', [
            'sqlstate' => preg_match('/\A[A-Z0-9]{5}\z/', $state) === 1 ? $state : null,
            'operation' => $operation,
            'correlation_id' => $correlationId,
        ]);

        return $correlationId;
    }
}
