<?php

use App\Domain\Shared\DatabaseFailure;
use App\Http\ApiFailure;
use App\Http\ApiResponse;
use App\Http\Controllers\OpsController;
use App\Http\Middleware\PrivateInertia;
use App\Http\Middleware\PublicWebOrigin;
use Illuminate\Database\LostConnectionException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
        then: static function (): void {
            Route::get('/ready', [OpsController::class, 'ready']);
            Route::get('/api/v1/ops/status', [OpsController::class, 'status']);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->remove([TrimStrings::class, ConvertEmptyStringsToNull::class, ValidatePostSize::class]);
        $middleware->preventRequestsDuringMaintenance(except: ['up', 'ready', 'api/v1/ops/status']);
        $middleware->encryptCookies(except: ['kufang_session']);
        $middleware->web(prepend: [PublicWebOrigin::class], append: [PrivateInertia::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $error): ?bool {
            if (app()->bound('request') && ApiFailure::appliesTo(request())) {
                ApiFailure::report(request(), $error);

                return false;
            }
            if ($error instanceof PDOException || $error instanceof LostConnectionException) {
                DatabaseFailure::report($error, 'database');

                return false;
            }

            return null;
        });
        $exceptions->respond(function (Response $response, Throwable $error, Request $request): Response {
            if ($response->getStatusCode() === 500 && ApiFailure::appliesTo($request)) {
                return ApiResponse::internal(ApiFailure::report($request, $error));
            }

            return $response;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
