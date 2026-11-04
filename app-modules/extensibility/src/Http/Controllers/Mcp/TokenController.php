<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Extensibility\OAuth\ClientDirectory;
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
 * - a per-client allowance on top of the per-address one, so a stolen code is
 *   not guessable against one client from many addresses.
 */
final class TokenController
{
    private const array GRANTS = ['authorization_code', 'refresh_token'];

    public function __invoke(Request $request, AccessTokenController $passport, ServerRequestInterface $psr, ResponseInterface $psrResponse): Response
    {
        $grant = $request->input('grant_type');
        $clientId = $request->input('client_id');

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
        if ($request->filled('client_secret') || $request->filled('client_assertion')) {
            return $this->error('invalid_client', 'This client is public and takes no client secret.', 401);
        }

        $key = 'mcp-token-client:'.$client->getKey();

        if (RateLimiter::tooManyAttempts($key, (int) config('extensibility.mcp.token_per_minute'))) {
            return $this->error('slow_down', 'Too many token requests for this client.', 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        RateLimiter::hit($key, 60);

        $response = $passport->issueToken($psr, $psrResponse);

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
