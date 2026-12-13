<?php

namespace App\Http\Controllers;

use App\Http\ApiRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiController
{
    public const READS = [
        '/catalog/items', '/catalog/items/{id}', '/catalog/categories', '/catalog/unit-categories', '/catalog/units',
        '/places', '/people/members', '/people/attributions', '/activities/types', '/activities',
        '/events/{E}/attribution', '/lots', '/lots/{id}', '/units/tracked', '/units/tracked/{id}/history', '/units/tracked/{id}',
        '/scan/candidates', '/preferences/destinations/{kind}',
        '/loans', '/loans/eligible', '/counts/holdings', '/checkout/holdings',
        '/items/{id}', '/scan', '/places/{id}', '/loans/{E}', '/events/{E}',
        '/balances', '/fefo', '/losses', '/holdings', '/session',
        '/counts/{id}', '/drafts/{id}', '/approvals/{id}', '/reports/{id}', '/jobs/{E}',
        '/attachments/{id}/original', '/attachments/{id}/thumbnail',
        '/drafts', '/events', '/events/{E}/record', '/print-jobs/{id}', '/print-jobs/{id}/pdf',
        '/preferences/display', '/operator/preferences/display', '/operator/preferences/date-range',
        '/damage/pending', '/approvals', '/rooms/{id}/go-live-status',
    ];

    public const WRITES = [
        'PUT /operator/catalog/categories/{id}/archive',
        'DELETE /items/{id}', 'POST /catalog/categories', 'PUT /catalog/categories/{id}', 'DELETE /catalog/categories/{id}',
        'POST /catalog/unit-categories', 'PUT /catalog/unit-categories/{code}', 'POST /catalog/units', 'PUT /catalog/units/{code}',
        'POST /places', 'PUT /places/{id}', 'DELETE /places/{id}',
        'POST /people/members', 'PUT /people/members/{id}', 'POST /people/attributions', 'PUT /people/attributions/{id}',
        'POST /activities/types', 'PUT /activities/types/{id}', 'DELETE /activities/types/{id}',
        'POST /activities', 'PUT /activities/{id}', 'DELETE /activities/{id}',
        'PUT /units/tracked/{id}', 'POST /drafts/{id}/receipt-lots', 'POST /openings/declare',
        'PUT /identifiers/{kind}/{id}/barcodes', 'PUT /preferences/destinations/{kind}',
        'POST /items', 'PUT /items/{id}', 'POST /lots', 'PUT /lots/{id}', 'POST /units/tracked',
        'POST /places/{id}/retire', 'POST /receipts', 'POST /issues', 'POST /transfers',
        'POST /loans', 'POST /settlements', 'POST /damage', 'POST /repairs',
        'POST /custody-recoveries', 'POST /events/{E}/corrections', 'POST /counts',
        'POST /counts/{id}/confirm', 'POST /openings/replace', 'POST /rooms/{id}/go-live',
        'PUT /admin/grants', 'POST /session', 'POST /session/logout-token', 'DELETE /session',
        'POST /drafts', 'PUT /drafts/{id}', 'DELETE /drafts/{id}',
        'POST /drafts/{id}/confirm', 'POST /drafts/{id}/queue',
        'POST /approvals', 'POST /approvals/{id}/approve', 'POST /uploads', 'POST /reports',
        'POST /drafts/{id}/review', 'POST /events/{E}/signed-evidence', 'POST /print-jobs',
        'PUT /preferences/display', 'PUT /operator/preferences/display', 'PUT /operator/preferences/date-range',
    ];

    public function handle(Request $request, string $command, ApiRequest $action): Response
    {
        return $action->handle($request, $command);
    }
}
