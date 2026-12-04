<?php

namespace App;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class Pages
{
    public const ROUTES = [
        '/login' => ['Login', null],
        '/holdings' => ['Holdings', 'GET /holdings'],
        '/drafts/{id}' => ['DraftReview', 'GET /drafts/{id}'],
        '/loans/{E}/settle' => ['LoanSettlement', 'GET /loans/{E}'],
        '/counts/{id}' => ['CountReview', 'GET /count-review'],
        '/events/{E}/print' => ['PrintableRecord', 'GET /events/{E}'],
        '/reports/{id}' => ['Report', 'GET /reports/{id}'],
    ];

    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Vary' => 'X-Inertia'];

    public function show(Request $request, string $component, ?string $query): Response
    {
        $inertia = $request->header('X-Inertia') === 'true';
        $store = new Store;
        $hooks = new Harness($store, $request);
        try {
            $props = $store->db->transaction(function () use ($request, $query, $store, $hooks): array {
                $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $store->db->statement('SET LOCAL ROLE kufang_app');
                try {
                    $access = Access::authenticate($store, $request, $hooks, false);
                } catch (ApiError $error) {
                    if ($query !== null || $error->error !== 'UNAUTHENTICATED') {
                        throw $error;
                    }
                    $access = null;
                }
                $target = [];
                foreach ($request->route()->parameters() as $key => $value) {
                    $target[$key] = Wire::normalize($value, $key === 'E' ? 'event' : 'uuid', '/'.$key);
                }
                $data = $query === null ? null : (new Api)->read($store, $access, $query, $target, $request, $hooks->now());

                return ['session' => $access?->session(), 'data' => $data];
            });
        } catch (ApiError $error) {
            if ($error->error === 'UNAUTHENTICATED') {
                return $inertia
                    ? new Response('', 409, self::HEADERS + ['X-Inertia-Location' => '/login'])
                    : new Response('', 302, self::HEADERS + ['Location' => '/login']);
            }

            return new JsonResponse(['error' => ['code' => $error->error, 'field' => $error->field]], $error->status(), self::HEADERS);
        }

        $versionFile = public_path('build/version.txt');
        $version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : 'p3b';
        if ($inertia) {
            $received = $request->header('X-Inertia-Version');
            if ($received !== null && $received !== $version) {
                return new Response('', 409, self::HEADERS + ['X-Inertia-Location' => $request->getRequestUri()]);
            }
            if ($request->header('X-Inertia-Partial-Component') === $component) {
                $only = $request->header('X-Inertia-Partial-Data');
                if ($only !== null) {
                    $props = array_intersect_key($props, array_fill_keys(explode(',', $only), true));
                }
                $except = (string) $request->header('X-Inertia-Partial-Except');
                $props = array_diff_key($props, array_fill_keys(explode(',', $except), true));
            }
        }
        $page = [
            'component' => $component, 'props' => (object) $props, 'url' => $request->getRequestUri(),
            'version' => $version, 'encryptHistory' => true,
        ];
        if ($inertia) {
            return new JsonResponse($page, 200, self::HEADERS + ['X-Inertia' => 'true']);
        }

        $data = htmlspecialchars(Wire::canonical($page), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Kufang</title>'
            .'<link rel="stylesheet" href="/build/p3b.css"><script type="module" src="/build/p3b.js"></script></head>'
            .'<body><div id="app" data-page="'.$data.'"></div></body></html>';

        return new Response($html, 200, self::HEADERS + ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function asset(string $file): Response
    {
        // The shared build publishes its entry points and relative chunks in this directory.
        ApiError::require(preg_match('/\A[a-zA-Z0-9_\/-][a-zA-Z0-9_.\/-]*\z/', $file) === 1 && ! str_contains($file, '..'), 'NOT_FOUND');
        $path = public_path('build/'.$file);
        $type = match (pathinfo($file, PATHINFO_EXTENSION)) {
            'js' => 'text/javascript',
            'css' => 'text/css',
            'txt' => 'text/plain',
            default => null,
        };
        abort_unless($type !== null && is_file($path), 404);

        return new Response(file_get_contents($path), 200, ['Content-Type' => $type, 'Cache-Control' => 'no-cache']);
    }
}
