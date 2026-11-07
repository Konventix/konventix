<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Extensibility\Events\ApiPersonalDataRead;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Models\Brand;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records a read of personal data through `/v1` (#735). A route that returns
 * people's data declares it with `->defaults('personalData', true)`, next to
 * `dryRunSafe`; this middleware, in the `api-v1` group, then leaves one
 * `extensibility.api.personal-data-read` audit entry per successful call:
 * the token, the person who issued it, the endpoint and how many records came
 * back. Never the data. An MCP call is recorded by `EndpointCaller` instead
 * (the `mcp-v1` group does not carry this middleware), so nothing counts twice.
 *
 * Only a successful answer counts: a refused call returned nothing.
 */
final class AuditPersonalDataRead
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $route = $request->route();

        if (! ($route?->defaults['personalData'] ?? false) || $response->getStatusCode() >= 300) {
            return $response;
        }

        $principal = $request->user('api');

        if ($principal === null) {
            return $response;
        }

        $actor = Actor::fromPrincipal($principal);
        $brand = $request->attributes->get('brand');

        event(new ApiPersonalDataRead(
            $actor->id,
            $actor->type === ActorType::ApiToken ? $actor->onBehalfOfUserId() : $actor->id,
            (string) $route->getName(),
            $brand instanceof Brand ? (string) $brand->getKey() : null,
            $this->count($response),
        ));

        return $response;
    }

    /** The records in a list answer (`data`), one for a single record. */
    private function count(Response $response): int
    {
        if (! $response instanceof JsonResponse) {
            return 1;
        }

        $data = $response->getData(true);

        return is_array($data) && is_array($data['data'] ?? null) && array_is_list($data['data']) ? count($data['data']) : 1;
    }
}
