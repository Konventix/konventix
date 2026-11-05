<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Extensibility\OAuth\ClientDirectory;
use Konventix\Extensibility\OAuth\GrantRevoker;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\OperatorContext;

/**
 * RFC 7009 token revocation for a public client: it presents the token and its
 * own client id. The answer is 200 whatever the token was (unknown, expired,
 * someone else's) so the endpoint tells nothing about which tokens exist; a
 * token is revoked only when it belongs to the client that asks, and
 * revoking either half of a pair kills both.
 */
final class RevokeController
{
    public function __invoke(Request $request, GrantRevoker $revoker): JsonResponse
    {
        $token = $request->input('token');
        $clientId = $request->input('client_id');
        $operator = app(OperatorContext::class)->current();
        $client = app(ClientDirectory::class)->find($clientId);

        if (! is_string($token) || $token === '' || $client === null || $operator === null || $client->operator_id !== (string) $operator->getKey()) {
            return new JsonResponse([], 200);
        }

        if ($revoker->revokeByPresentedToken($token, $client)) {
            app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'revoked']);
        }

        return new JsonResponse([], 200);
    }
}
