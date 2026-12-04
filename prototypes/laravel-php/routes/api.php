<?php

use App\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

foreach (Api::READS as $route) {
    Route::get('/api/v1'.$route, static fn (Request $request) => (new Api)->handle($request, 'GET '.$route));
}
foreach (Api::WRITES as $command) {
    [$method, $route] = explode(' ', $command, 2);
    Route::match([$method], '/api/v1'.$route, static fn (Request $request) => (new Api)->handle($request, $command));
}
