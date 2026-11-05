<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Extensibility\Events\McpClientRegistered;
use Konventix\Extensibility\OAuth\ClientRegistrar;
use Konventix\Extensibility\OAuth\InvalidClientMetadata;
use Konventix\Extensibility\OAuth\McpOAuth;
use Konventix\Extensibility\OAuth\RedirectUriPolicy;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\OperatorContext;

/**
 * RFC 7591 dynamic client registration. Anyone who can reach the MCP host may
 * register — that is how an MCP client connects without a hand-copied secret —
 * and it buys them nothing: see `ClientRegistrar`. Limited per address and
 * hour (`mcp-register`) and per operator and hour (`mcp-register-operator`). The client's name is untrusted text.
 */
final class RegisterClientController
{
    public function __invoke(Request $request, ClientRegistrar $registrar): JsonResponse
    {
        $metadata = $request->json()->all();

        try {
            $client = $registrar->register(app(OperatorContext::class)->current() ?? abort(404), $metadata);
        } catch (InvalidClientMetadata $e) {
            return new JsonResponse(['error' => $e->error, 'error_description' => $e->getMessage()], $e->status);
        }

        app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'client_registered']);
        // Review item 6: nobody is signed in, so the entry has no actor; it says which client asked to be sent where.
        event(new McpClientRegistered((string) $client->getKey(), $client->name, RedirectUriPolicy::host((string) ($client->redirect_uris[0] ?? ''))));

        return new JsonResponse([
            'client_id' => $client->getKey(),
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => $client->grant_types,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => McpOAuth::SCOPE,
        ], 201);
    }
}
