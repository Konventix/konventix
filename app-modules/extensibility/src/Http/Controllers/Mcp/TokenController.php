<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Extensibility\OAuth\ClientDirectory;
use Konventix\Extensibility\OAuth\McpOAuth;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\OperatorContext;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The token endpoint (RFC 6749 §3.2, OAuth 2.1): the authorization-code grant
 * with mandatory PKCE, and the refresh-token grant with rotation (the old
 * refresh token dies when used). The grant itself is league/oauth2-server's
 * through Passport; this controller only decides what may reach it:
 *
 * - only those two grant types — implicit, password and client-credentials are
 *   refused here before the library sees them, whatever the library is
 *   configured with;
 * - only a client of THIS operator, not revoked (the audience rule on the way
 *   in; `PassportTokenVerifier` repeats it on the way out);
 * - the client id is read from the request BODY, exactly where the library
 *   reads it, and HTTP Basic credentials are refused: what this controller
 *   checks and what the library uses are the same client (review item 3);
 * - a `resource` (RFC 8707), when the client sends one, must name this server
 *   (`invalid_target`). The authorization endpoint holds the request to the
 *   same rule, and this server is the only resource it issues tokens for, so
 *   what was asked there and what is asked here cannot differ;
 * - FAILED requests per client AND address are limited — a success never
 *   counts and another address never shares the bucket, so naming someone's
 *   client id cannot lock that client out. The per-address ceiling in front of
 *   this controller (`mcp-token`) bounds everything else;
 * - the whole grant runs in one transaction in which the library's code and
 *   refresh-token rows are read `FOR UPDATE`: two requests redeeming one
 *   credential run one after the other, and the second is a replay
 *   (`GuardedAuthCodeRepository`, `GuardedRefreshTokenRepository`).
 */
final class TokenController
{
    private const array GRANTS = ['authorization_code', 'refresh_token'];

    public function __invoke(Request $request, AccessTokenController $passport, ServerRequestInterface $psr, ResponseInterface $psrResponse): Response
    {
        $grant = $request->post('grant_type');
        $clientId = $request->post('client_id');

        if (! is_string($grant) || ! in_array($grant, self::GRANTS, true)) {
            return $this->error('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.', 400);
        }

        $operator = app(OperatorContext::class)->current();
        $client = app(ClientDirectory::class)->find($clientId);

        if ($client === null || $client->revoked || $operator === null || $client->operator_id !== (string) $operator->getKey()) {
            app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'token_refused']);

            return $this->error('invalid_client', 'Unknown or revoked client.', 401);
        }

        // A public client authenticates with PKCE, never a secret: one that sends a secret is confused or probing.
        if ($request->filled('client_secret') || $request->filled('client_assertion') || str_starts_with(strtolower((string) $request->headers->get('Authorization')), 'basic ')) {
            return $this->error('invalid_client', 'This client is public and takes no client secret.', 401);
        }

        $resource = $request->post('resource');

        if ($resource !== null && ! McpOAuth::isThisResource($resource, $operator)) {
            return $this->error('invalid_target', 'The resource is not this server.', 400);
        }

        $key = 'mcp-token-failures:'.$client->getKey().'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, (int) config('extensibility.mcp.token_failures_per_minute'))) {
            return $this->error('slow_down', 'Too many failed token requests from this address for this client.', 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        // Passport throws a refused grant as an HttpResponseException; it is caught INSIDE the transaction, which
        // must commit: a replay ends the grant (a write) and then refuses, and a rollback would undo the revocation.
        $response = DB::transaction(function () use ($passport, $psr, $psrResponse): Response {
            try {
                return $passport->issueToken($psr, $psrResponse);
            } catch (HttpResponseException $e) {
                return $e->getResponse();
            }
        });

        if ($response->getStatusCode() !== 200) {
            RateLimiter::hit($key, 60);
        }

        app(Metrics::class)->increment('extensibility_mcp_oauth_total', [
            'event' => $response->getStatusCode() === 200 ? ($grant === 'refresh_token' ? 'token_refreshed' : 'token_issued') : 'token_refused',
        ]);

        return $response;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function error(string $error, string $description, int $status, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'error_description' => $description], $status, $headers);
    }
}
