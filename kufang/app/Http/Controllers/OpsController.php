<?php

namespace App\Http\Controllers;

use App\Domain\Ops\OpsStatus;
use App\Domain\Shared\ApiError;
use App\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OpsController
{
    public function ready(): JsonResponse
    {
        return OpsStatus::readiness()['ready']
            ? ApiResponse::data(['ready' => true])
            : ApiResponse::error(new ApiError('RETRYABLE'));
    }

    public function status(Request $request): JsonResponse
    {
        // SERVER_PORT is set by FastCGI, never by a caller-supplied header.
        if ((string) $request->server('SERVER_PORT') !== '8321' || $request->ip() !== '127.0.0.1') {
            return ApiResponse::error(new ApiError('NOT_FOUND'));
        }
        if (! OpsStatus::accepts($request->bearerToken())) {
            return ApiResponse::error(new ApiError('UNAUTHENTICATED'));
        }

        return new JsonResponse(OpsStatus::snapshot(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
