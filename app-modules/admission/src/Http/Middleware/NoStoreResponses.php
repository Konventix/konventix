<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every response of the entrance device API is specific to one device and
 * some carry names, so none may be kept by a cache. Outermost in the route
 * group, so the 401 from EnsureEntranceDevice, the 429 from the throttle and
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
