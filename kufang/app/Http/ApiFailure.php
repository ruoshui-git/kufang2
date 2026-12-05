<?php

namespace App\Http;

use App\Domain\Shared\DatabaseFailure;
use Illuminate\Database\LostConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

final class ApiFailure
{
    public static function appliesTo(Request $request): bool
    {
        return $request->is('api/v1', 'api/v1/*');
    }

    public static function report(Request $request, Throwable $error): string
    {
        $id = $request->attributes->get(self::class);
        if (is_string($id)) {
            return $id;
        }

        $id = (string) Str::uuid();
        $request->attributes->set(self::class, $id);
        $operation = $request->route()?->uri() ?? 'api/v1';
        if ($error instanceof PDOException || $error instanceof LostConnectionException) {
            DatabaseFailure::report($error, $operation, $id);
        } else {
            Log::error('API operation failed', ['operation' => $operation, 'correlation_id' => $id]);
        }

        return $id;
    }
}
