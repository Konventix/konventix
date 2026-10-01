<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Announces the rate limit under the IETF names. Laravel's throttle sets
 * `X-RateLimit-*`; sitting before it in the group, this wraps its response.
 */
final class AddRateLimitHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (['Limit', 'Remaining'] as $part) {
            if ($response->headers->has('X-RateLimit-'.$part)) {
                $response->headers->set('RateLimit-'.$part, (string) $response->headers->get('X-RateLimit-'.$part));
            }
        }

        $response->headers->set('RateLimit-Reset', (string) ($response->headers->get('Retry-After') ?? 60));

        return $response;
    }
}
