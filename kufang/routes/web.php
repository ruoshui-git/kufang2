<?php

use App\Http\Controllers\PageController;
use App\Http\LegacyBrowseRedirect;
use App\Http\M4\Endpoints;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

Route::get('/', static fn () => new Response('', 302, ['Location' => '/dashboard']));
Route::get('/admin/places', [PageController::class, 'redirectPlaces'])->name('admin.places');

foreach ([
    '/holdings' => ['holdings.index', 'stock'],
    '/events' => ['events.index', 'movements'],
    '/loans' => ['loans.index', 'loans'],
    '/damage' => ['damage.index', 'damage'],
] as $route => [$name, $view]) {
    Route::get($route, static fn (Request $request) => LegacyBrowseRedirect::to($request, $view))->name($name);
}

foreach ([
    '/login' => ['login', 'Login', null],
    '/admin' => ['admin.index', 'AdminIndex', ''],
    '/admin/catalog' => ['admin.catalog', 'AdminCatalog', 'GET /catalog/items'],
    '/admin/catalog/items/{id}' => ['admin.items.show', 'AdminItem', 'GET /catalog/items/{id}'],
    '/admin/places/rooms/{id}/go-live' => ['rooms.go-live', 'RoomGoLive', 'GET /rooms/{id}/go-live-status'],
    '/places/{id}' => ['places.show', 'OperatorPlace', 'GET /places/{id}'],
    '/lots/{id}' => ['lots.show', 'OperatorTrace', 'GET /lots/{id}'],
    '/units/tracked/{id}' => ['units.show', 'OperatorTrace', 'GET /units/tracked/{id}'],
    '/admin/people' => ['admin.people', 'AdminPeople', 'GET /people/members'],
    '/admin/activities' => ['admin.activities', 'AdminActivities', 'GET /activities'],
    '/admin/access' => ['admin.access', 'AdminAccess', 'GET /admin/accounts'],
    '/admin/access/{id}' => ['admin.accounts.show', 'AdminAccount', 'GET /admin/accounts/{id}'],
    '/more' => ['more', 'More', ''],
    '/settings' => ['settings', 'Settings', ''],
    '/operations' => ['operations.index', 'Operations', ''],
    '/movements/new/receipt' => ['movements.receipt', 'DraftReview', ''],
    '/movements/new/transfer' => ['movements.transfer', 'MovementDraft', ''],
    '/movements/new/issue' => ['movements.issue', 'MovementDraft', ''],
    '/movements/new/damage' => ['movements.damage', 'MovementDraft', ''],
    '/approvals' => ['approvals.index', 'ApprovalList', 'GET /approvals'],
    '/approvals/{id}' => ['approvals.show', 'ApprovalReview', 'GET /approvals/{id}'],
    '/drafts/{id}' => ['drafts.show', 'DraftReview', 'GET /drafts/{id}'],
    '/drafts/{id}/print' => ['drafts.print', 'PrintableRecord', 'GET /drafts/{id}'],
    '/counts/new' => ['counts.create', 'DraftReview', ''],
    '/counts/{id}' => ['counts.show', 'CountReview', 'GET /counts/{id}'],
    '/counts/{id}/print' => ['counts.print', 'PrintableRecord', 'GET /counts/{id}'],
    '/loans/new' => ['loans.create', 'DraftReview', ''],
    '/loans/{E}' => ['loans.show', 'LoanDetail', 'GET /loans/{E}'],
    '/loans/{E}/settle' => ['loans.settle', 'LoanSettlement', 'GET /loans/{E}'],
    '/settlements/new' => ['settlements.create', 'DraftReview', ''],
    '/events/{E}' => ['events.show', 'EventDetail', 'GET /events/{E}/record'],
    '/events/{E}/correct' => ['events.correct', 'CorrectionReview', 'GET /events/{E}/record'],
    '/events/{E}/print' => ['events.print', 'PrintableRecord', 'GET /events/{E}'],
    '/reports/{id}' => ['reports.show', 'Report', 'GET /reports/{id}'],
] as $route => [$name, $component, $query]) {
    Route::get($route, static fn (Request $request, PageController $controller) => $controller->show($request, $component, $query))
        ->name($name);
}

foreach (Endpoints::available() as $endpoint) {
    foreach ($endpoint::PAGES as $route => [$name, $component, $query]) {
        Route::get($route, static fn (Request $request, PageController $controller) => $controller->show($request, $component, $query))
            ->name($name);
    }
}
