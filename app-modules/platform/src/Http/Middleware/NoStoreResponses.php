<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared by the machine APIs (entrance device API, token API /v1): every
 * response is specific to one caller and some carry names, so none may be
 * kept by a cache. Outermost in the route
 * group, so the 401 from the authenticating middleware, the 429 from the throttle and
 * validation errors carry it too, not only the 200.
 */
final class NoStoreResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
