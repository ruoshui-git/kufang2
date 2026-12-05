<?php

namespace App\Http;

use App\Domain\Shared\ApiError;
use Illuminate\Http\JsonResponse;
use stdClass;

final class ApiResponse
{
    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public static function data(array|stdClass $data, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, $headers + ['Cache-Control' => 'private, no-store']);
    }

    public static function error(ApiError $error): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => $error->error, 'field' => $error->field]],
            $error->status(), ['Cache-Control' => 'private, no-store']);
    }
}
