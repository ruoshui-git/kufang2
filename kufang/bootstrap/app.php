<?php

use App\Domain\Shared\DatabaseFailure;
use App\Http\Middleware\PrivateInertia;
use Illuminate\Database\LostConnectionException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->remove([TrimStrings::class, ConvertEmptyStringsToNull::class, ValidatePostSize::class]);
        $middleware->encryptCookies(except: ['kufang_session']);
        $middleware->web(append: [PrivateInertia::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(fn (PDOException|LostConnectionException $error) => DatabaseFailure::report($error, 'database'))->stop();
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
