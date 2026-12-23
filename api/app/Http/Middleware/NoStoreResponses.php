<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every answer from the API is private to the signed-in user, and some carry credentials (the
 * two-factor secret and QR code, recovery codes, a new user's temporary password). Laravel's
 * default "no-cache, private" still lets a browser write them to its disk cache; "no-store" does
 * not. A response that sets its own caching (max-age or public) keeps it.
 * Runs on the "web" and "api" groups.
 */
class NoStoreResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = $response->headers;

        if (! $headers->hasCacheControlDirective('max-age') && ! $headers->hasCacheControlDirective('public')) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
