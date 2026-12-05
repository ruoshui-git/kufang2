<?php

use App\Http\ApiRequest;
use App\Http\Controllers\ApiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

foreach (ApiController::READS as $route) {
    Route::get($route, static fn (Request $request, ApiController $controller, ApiRequest $action) => $controller->handle($request, 'GET '.$route, $action));
}
foreach (ApiController::WRITES as $command) {
    [$method, $route] = explode(' ', $command, 2);
    Route::match([$method], $route, static fn (Request $request, ApiController $controller, ApiRequest $action) => $controller->handle($request, $command, $action));
}
