<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Http\Request;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Platform\Models\Operator;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

/**
 * Validates one authorization request (RFC 6749 §4.1.1 with OAuth 2.1's
 * tightenings) for the consent screen, and again, from the stored parameters,
 * when the person decides. Nothing about the request is trusted from the
 * second round trip: the parameters come from the session, the validation runs
 * again, so a client blocked or a switch turned off in between is honoured.
 *
 * The library validates the client, the redirect URI (exact match), the
 * scopes and PKCE for public clients. On top of that, here:
 *
 * - the client must belong to this operator, and the operator's MCP server must
 *   be on (client ids from another operator are indistinguishable from unknown);
 * - `response_type=code` only (the library would also accept `token` if the
 *   implicit grant were enabled; it is not);
 * - PKCE with `S256` only — `plain` is refused, and a challenge is mandatory;
 * - `redirect_uri` is mandatory, though the library would fall back to the
 *   client's single registered URI: the consent screen must name the place the
 *   person is sent to, and a request that does not say is not shown (review
 *   item 1; OAuth 2.1 §4.1.1 asks for it too);
 * - every parameter is a plain string: `scope[]=x` is a refused request, not a
 *   server error;
 * - `resource` (RFC 8707), when sent, must name this operator's MCP endpoint:
 *   a request for a token for another resource is refused.
 */
final class ConsentRequest
{
    public function __construct(private readonly AuthorizationServer $server) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array{0: AuthorizationRequestInterface, 1: McpClient}
     *
     * @throws OAuthServerException
     */
    public function validate(array $query, Operator $operator): array
    {
        foreach (['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource'] as $name) {
            if (isset($query[$name]) && ! is_string($query[$name])) {
                throw OAuthServerException::invalidRequest($name, 'The parameter must be a single value.');
            }
        }

        if (! is_string($query['redirect_uri'] ?? null) || $query['redirect_uri'] === '') {
            throw OAuthServerException::invalidRequest('redirect_uri', 'The redirect URI is required.');
        }

        if (! (bool) $operator->mcp_enabled || ! is_string($operator->mcp_host) || $operator->mcp_host === '') {
            throw OAuthServerException::invalidRequest('client_id', 'The MCP server is not enabled.');
        }

        if (($query['response_type'] ?? null) !== 'code') {
            throw OAuthServerException::invalidRequest('response_type', 'Only the authorization code flow is supported.');
        }

        $psr = (new PsrHttpFactory)->createRequest(Request::create('/oauth/mcp/authorize', 'GET', $query));
        $authRequest = $this->server->validateAuthorizationRequest($psr);

        $client = McpClient::query()->find($authRequest->getClient()->getIdentifier());

        if ($client === null || $client->revoked || $client->operator_id !== (string) $operator->getKey()) {
            throw OAuthServerException::invalidClient($psr);
        }

        if ($authRequest->getCodeChallenge() === null || $authRequest->getCodeChallengeMethod() !== 'S256') {
            throw OAuthServerException::invalidRequest('code_challenge_method', 'PKCE with the S256 method is required.');
        }

        $scopes = array_map(static fn ($scope): string => $scope->getIdentifier(), $authRequest->getScopes());

        if ($scopes !== [McpOAuth::SCOPE]) {
            throw OAuthServerException::invalidScope(implode(' ', $scopes));
        }

        $resource = $query['resource'] ?? null;

        if ($resource !== null && ! McpOAuth::isThisResource($resource, $operator)) {
            throw OAuthServerException::invalidRequest('resource', 'The resource is not this server.');
        }

        return [$authRequest, $client];
    }
}
