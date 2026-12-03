<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Extensibility\Mcp\McpPrincipal;
use Konventix\Extensibility\Mcp\McpTokenVerifier;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * OAuth access token → the consenting person (D-MCP-04), or a 401 that points
 * the client at the protected-resource metadata (RFC 9728), which is how an
 * MCP client discovers the authorization server.
 *
 * Failed authentications are counted per client address and an address past
 * its allowance is refused BEFORE the token is looked at (#383, the same
 * `api-auth-failures:<ip>` bucket as the token API). Only failures count, so a
 * correct client is never throttled by this.
 *
 * The verifier is resolved when a token is actually checked, never in a
 * constructor: the kernel instantiates every middleware of the matched route
 * again to terminate it, also when `mcp-host` already answered 404. On an
 * instance without MCP (no Passport keys) that built the resource server,
 * threw `Invalid key supplied` after the response and logged an error for
 * every stray `POST /mcp`.
 */
final class AuthenticateMcpToken
{
    public const string PRINCIPAL = 'konventix.mcp.principal';

    public function handle(Request $request, Closure $next): Response
    {
        $failuresKey = 'api-auth-failures:'.$request->ip();

        if (RateLimiter::tooManyAttempts($failuresKey, (int) config('extensibility.api.auth_failures_per_minute'))) {
            return new JsonResponse(['error' => 'rate_limited', 'error_description' => 'Too many requests.'], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($failuresKey),
            ]);
        }

        $operator = app(OperatorContext::class)->current();
        $principal = $operator === null || ($request->bearerToken() ?? '') === '' ? null : app(McpTokenVerifier::class)->verify($request, $operator);

        if (! $principal instanceof McpPrincipal) {
            RateLimiter::hit($failuresKey, 60);
            app(Metrics::class)->increment('extensibility_mcp_requests_total', ['outcome' => 'refused']);

            return new JsonResponse(['error' => 'invalid_token', 'error_description' => 'The access token is missing, unknown, expired or revoked.'], 401, [
                'WWW-Authenticate' => sprintf(
                    'Bearer realm="mcp", resource_metadata="%s/.well-known/oauth-protected-resource"',
                    $request->getSchemeAndHttpHost(),
                ),
            ]);
        }

        app(Metrics::class)->increment('extensibility_mcp_requests_total', ['outcome' => 'authenticated']);
        $request->attributes->set(self::PRINCIPAL, $principal);

        Auth::shouldUse('mcp');
        Auth::guard('mcp')->setUser($principal->user);
        app(ActingClient::class)->set('mcp', $principal->clientId);

        return $next($request);
    }
}
