<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Extensibility\OAuth\McpOAuth;

/**
 * The discovery documents an MCP client starts from (D-MCP-02):
 *
 * - RFC 9728 protected resource metadata: this host's MCP endpoint is a
 *   protected resource, and its authorization server is the same host;
 * - RFC 8414 authorization server metadata: the endpoints, PKCE (S256 only),
 *   public clients only (`token_endpoint_auth_methods_supported: none`),
 *   the authorization-code and refresh-token grants only, and the `iss`
 *   authorization-response parameter (RFC 9207). No implicit, no
 *   password, no client-credentials grant is offered, because none is served.
 *
 * Every URL is built from the request's own host: the operator's MCP host.
 */
final class DiscoveryController
{
    public const string SCOPE = McpOAuth::SCOPE;

    public function resource(Request $request): JsonResponse
    {
        $origin = $request->getSchemeAndHttpHost();

        return $this->json([
            'resource' => $origin.'/mcp',
            'authorization_servers' => [$origin],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Konventix',
        ]);
    }

    public function authorizationServer(Request $request): JsonResponse
    {
        $origin = $request->getSchemeAndHttpHost();

        return $this->json([
            'issuer' => $origin,
            'authorization_endpoint' => $origin.'/oauth/authorize',
            'token_endpoint' => $origin.'/oauth/token',
            'registration_endpoint' => $origin.'/oauth/register',
            'revocation_endpoint' => $origin.'/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [self::SCOPE],
            // RFC 9207: the authorization response carries `iss`, which the client checks against this issuer.
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function json(array $document): JsonResponse
    {
        return new JsonResponse($document, 200, ['Cache-Control' => 'public, max-age=300']);
    }
}
