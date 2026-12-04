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

foreach (\App\Pages::ROUTES as $route => [$component, $query]) {
    Route::get($route, static fn (Request $request) => (new \App\Pages)->show($request, $component, $query));
}
Route::get('/build/{file}', static fn (string $file) => (new \App\Pages)->asset($file))
    ->where('file', '[a-zA-Z0-9_.\/-]+');
