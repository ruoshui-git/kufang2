<?php

namespace App\Http\Controllers;

use App\Domain\Access\Access;
use App\Domain\Catalog\ReceiptOptions;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Http\ApiResponse;
use App\Http\InventoryQueries;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class PageController
{
    public function show(Request $request, string $component, ?string $query): Response
    {
        $store = new Store;
        $context = ExecutionContext::for($store, $request);
        try {
            $props = $store->db->transaction(function () use ($request, $component, $query, $store, $context): array {
                $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $store->db->statement('SET LOCAL ROLE kufang_app');
                try {
                    $access = Access::authenticate($store, $request, $context, false);
                } catch (ApiError $error) {
                    if ($query !== null || $error->error !== 'UNAUTHENTICATED') {
                        throw $error;
                    }
                    $access = null;
                }
                if ($access === null || $query === null) {
                    return ['session' => $access?->session(), 'data' => null];
                }
                $target = [];
                foreach ($request->route()?->parameters() ?? [] as $key => $value) {
                    $target[$key] = Wire::normalize($value, $key === 'E' ? 'event' : 'uuid', '/'.$key);
                }
                $now = $context->now();
                $props = [
                    'session' => $access->session(),
                    'data' => $component === 'Holdings'
                        ? InventoryQueries::pageHoldings($store, $access, $request, $now)
                        : InventoryQueries::read($store, $access, $query, $target, $request, $now),
                ];
                if ($component === 'DraftReview' && $props['data']['kind'] === 'receipt'
                    && $request->header('X-Inertia') === 'true'
                    && $request->header('X-Inertia-Partial-Component') === 'DraftReview') {
                    $requested = explode(',', (string) $request->header('X-Inertia-Partial-Data'));
                    $except = explode(',', (string) $request->header('X-Inertia-Partial-Except'));
                    $options = new ReceiptOptions($store, $access);
                    foreach (array_diff($requested, $except) as $prop) {
                        if ($prop === 'itemOptions') {
                            $props[$prop] = $options->items(Wire::normalize(InventoryQueries::query($request)['itemQ'] ?? null, '?query', '/itemQ'));
                        } elseif ($prop === 'placeOptions') {
                            $props[$prop] = $options->places();
                        }
                    }
                }

                return $props;
            });
        } catch (ApiError $error) {
            if ($error->error === 'UNAUTHENTICATED') {
                return $request->header('X-Inertia') === 'true'
                    ? Inertia::location('/login')
                    : new Response('', 302, ['Location' => '/login']);
            }

            return ApiResponse::error($error);
        }

        Inertia::encryptHistory();

        return Inertia::render($component, $props)->toResponse($request);
    }
}
