<?php

use App\Domain\Access\AccountQueries;
use App\Domain\Intake\IntakePlans;
use App\Http\ApiRequest;
use App\Http\Controllers\ApiController;
use App\Http\IntakeRequest;
use App\Http\M4\Endpoints;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

foreach (AccountQueries::ROUTES as $route) {
    Route::get($route, static fn (Request $request, ApiRequest $action) => $action->handle($request, 'GET '.$route, AccountQueries::read(...)));
}
foreach (ApiController::READS as $route) {
    Route::get($route, static fn (Request $request, ApiController $controller, ApiRequest $action) => $controller->handle($request, 'GET '.$route, $action));
}
foreach (ApiController::WRITES as $command) {
    [$method, $route] = explode(' ', $command, 2);
    Route::match([$method], $route, static fn (Request $request, ApiController $controller, ApiRequest $action) => $controller->handle($request, $command, $action));
}

foreach ([
    'POST /intake/basis',
    'POST /intake/preview',
    IntakeRequest::EVIDENCE,
    IntakePlans::APPLY,
    IntakeRequest::STATUS,
    IntakeRequest::GO_LIVE,
] as $command) {
    [$method, $route] = explode(' ', $command, 2);
    Route::match([$method], $route, static fn (Request $request, IntakeRequest $action) => $action->handle($request, $command));
}

foreach (Endpoints::available() as $endpoint) {
    foreach (array_merge($endpoint::READS, $endpoint::WRITES) as $command) {
        [$method, $route] = explode(' ', $command, 2);
        Route::match([$method], $route, static fn (Request $request, ApiRequest $action) => $action->handle($request, $command));
    }
}
