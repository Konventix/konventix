<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Konventix\Extensibility\Mcp\McpPrincipal;
use Konventix\Extensibility\Mcp\McpTokenVerifier;
use Konventix\Platform\Accounts\OpenAccountLookup;
use Konventix\Platform\Models\Operator;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

/**
 * An OAuth access token → the person who consented (ADR-0096). Every check
 * that can fail answers the same `null`:
 *
 * 1. the JWT: signature, expiry, and that its token row is not revoked
 *    (league's resource server; revocation is a database read per call, so
 *    it takes effect at once);
 * 2. the scope `mcp:use`;
 * 3. the token row, still there, not revoked, not expired;
 * 4. the client: exists, not revoked (the operator's block), and registered
 *    for THIS operator — the audience check: a token issued on one
 *    operator's MCP host does not work on another's, whatever its signature;
 * 5. the person: exists and holds an open account.
 *
 * The `mcp` guard is the only guard this verifier feeds; the API-token guard,
 * the session guards and `/v1` never see an OAuth token, and this verifier
 * never accepts an API token (it is not a JWT of this server's key).
 */
final class PassportTokenVerifier implements McpTokenVerifier
{
    public function __construct(private readonly ResourceServer $server, private readonly OpenAccountLookup $accounts, private readonly ClientDirectory $clients) {}

    public function verify(Request $request, Operator $operator): ?McpPrincipal
    {
        try {
            $psr = $this->server->validateAuthenticatedRequest((new PsrHttpFactory)->createRequest($request));
        } catch (OAuthServerException) {
            return null;
        }

        $tokenId = (string) $psr->getAttribute('oauth_access_token_id');
        $clientId = (string) $psr->getAttribute('oauth_client_id');
        $userId = (string) $psr->getAttribute('oauth_user_id');
        $scopes = (array) $psr->getAttribute('oauth_scopes');

        if ($tokenId === '' || $clientId === '' || $userId === '' || ! in_array(McpOAuth::SCOPE, $scopes, true)) {
            return null;
        }

        $token = Passport::tokenModel()::query()->find($tokenId);

        $expiresAt = $token?->getAttribute('expires_at');

        if ($token === null || $token->getAttribute('revoked') || $token->getAttribute('client_id') !== $clientId
            || ($expiresAt !== null && Carbon::parse($expiresAt)->isPast()) || (string) $token->getAttribute('user_id') !== $userId) {
            return null;
        }

        $client = $this->clients->find($clientId);

        if ($client === null || $client->revoked || $client->operator_id !== (string) $operator->getKey()) {
            return null;
        }

        $user = $this->accounts->find($userId);

        if ($user === null) {
            return null;
        }

        $lastUsed = $token->getAttribute('last_used_at');

        if ($lastUsed === null || Carbon::parse($lastUsed)->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return new McpPrincipal($user, $clientId, $client->name, $tokenId);
    }
}
