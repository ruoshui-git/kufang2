<?php

namespace App\Http\Controllers;

use App\Http\ApiRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiController
{
    public const READS = [
        '/items/{id}', '/scan', '/places/{id}', '/loans/{E}', '/events/{E}',
        '/balances', '/fefo', '/losses', '/holdings', '/session',
        '/counts/{id}', '/drafts/{id}', '/approvals/{id}', '/reports/{id}', '/jobs/{E}',
        '/attachments/{id}/original', '/attachments/{id}/thumbnail',
    ];

    public const WRITES = [
        'POST /items', 'PUT /items/{id}', 'POST /lots', 'PUT /lots/{id}', 'POST /units/tracked',
        'POST /places/{id}/retire', 'POST /receipts', 'POST /issues', 'POST /transfers',
        'POST /loans', 'POST /settlements', 'POST /damage', 'POST /repairs',
        'POST /custody-recoveries', 'POST /events/{E}/corrections', 'POST /counts',
        'POST /counts/{id}/confirm', 'POST /openings/replace', 'POST /rooms/{id}/go-live',
        'PUT /admin/grants', 'POST /session', 'DELETE /session',
        'POST /drafts', 'PUT /drafts/{id}', 'DELETE /drafts/{id}',
        'POST /drafts/{id}/confirm', 'POST /drafts/{id}/queue',
        'POST /approvals', 'POST /approvals/{id}/approve', 'POST /uploads', 'POST /reports',
    ];

    public function handle(Request $request, string $command, ApiRequest $action): Response
    {
        return $action->handle($request, $command);
    }
}
