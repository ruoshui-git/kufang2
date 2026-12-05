<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

final class PrivateInertia extends Middleware
{
    public function version(Request $request): ?string
    {
        $manifest = public_path('build/manifest.json');

        return is_file($manifest) ? hash_file('xxh128', $manifest) ?: null : parent::version($request);
    }

    public function share(Request $request): array
    {
        return [];
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setVary('X-Inertia');

        return $response;
    }

    public function onVersionChange(Request $request, Response $response): Response
    {
        if ($request->headers->has('X-Inertia-Version') && $response->isSuccessful()) {
            return Inertia::location($request->getRequestUri());
        }

        return $response;
    }
}
