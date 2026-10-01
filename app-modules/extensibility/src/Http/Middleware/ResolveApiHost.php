<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Operators\OperatorContext;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API host names the operator (ADR-0073). Sets the operator context and
 * spatie's team id on EVERY request: the team id is process state that
 * ResolveBrand sets only for web requests, and an Octane worker must never
 * answer this request with the previous one's team.
 */
final class ResolveApiHost
{
    public const string ATTRIBUTE = 'konventix.api';

    public function __construct(private readonly BrandHostResolver $hosts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $operator = $this->hosts->operatorForApiHost($request->getHost());

        // Marked as an API request only once the host is the operator's API host: a brand or admin
        // host asking for /v1/* gets that host's normal 404, not a problem document.
        abort_if($operator === null, 404);

        $request->attributes->set(self::ATTRIBUTE, true);

        app(OperatorContext::class)->set($operator);
        app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

        return $next($request);
    }
}
