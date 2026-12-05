<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

final class PublicWebOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = (string) config('kufang.public_origin');
        $parts = parse_url($origin);
        if (isset($parts['host'], $parts['scheme'])) {
            $authority = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
            // StartSession records Request::fullUrl() independently of the URL generator.
            $request->headers->set('host', $authority);
            $request->server->set('HTTPS', $parts['scheme'] === 'https' ? 'on' : 'off');
            URL::useOrigin($origin);
            URL::forceScheme($parts['scheme']);
        }

        return $next($request);
    }
}
