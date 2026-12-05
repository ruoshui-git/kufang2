<?php

use App\Http\Controllers\PageController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

Route::get('/', static fn () => new Response('', 302, ['Location' => '/holdings']));

foreach ([
    '/login' => ['login', 'Login', null],
    '/holdings' => ['holdings.index', 'Holdings', 'GET /holdings'],
    '/drafts/{id}' => ['drafts.show', 'DraftReview', 'GET /drafts/{id}'],
    '/counts/{id}' => ['counts.show', 'CountReview', 'GET /counts/{id}'],
    '/loans/{E}/settle' => ['loans.settle', 'LoanSettlement', 'GET /loans/{E}'],
    '/events/{E}/print' => ['events.print', 'PrintableRecord', 'GET /events/{E}'],
    '/reports/{id}' => ['reports.show', 'Report', 'GET /reports/{id}'],
] as $route => [$name, $component, $query]) {
    Route::get($route, static fn (Request $request, PageController $controller) => $controller->show($request, $component, $query))
        ->name($name);
}
