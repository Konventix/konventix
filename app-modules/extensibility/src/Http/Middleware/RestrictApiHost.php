<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Brands\BrandHostResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API host serves nothing but /v1 (ADR-0073): health probes, webhooks,
 * the entrance API and web pages all 404 there. Global and prepended, so it
 * runs before route matching and covers unmatched paths too. Cost: one
 * indexed lookup (api_host is unique) per non-/v1 request; /v1 requests skip
 * it because ResolveApiHost resolves the host itself. No cache: a stale entry
 * would keep serving a host the operator just removed.
 */
final class RestrictApiHost
{
    public function __construct(private readonly BrandHostResolver $hosts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path();

        if ($path !== 'v1' && ! str_starts_with($path, 'v1/')) {
            abort_if($this->hosts->isApiHost($request->getHost()), 404);
        }

        return $next($request);
    }
}
