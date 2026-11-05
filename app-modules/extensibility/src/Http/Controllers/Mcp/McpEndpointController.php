<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Extensibility\Mcp\McpServer;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Streamable HTTP endpoint (MCP 2025-11-25): one JSON-RPC message per
 * POST, answered as JSON. `laravel/mcp` runs the protocol; the guards the
 * specification asks of a server are here, ahead of it:
 *
 * - `Origin`: a request carrying an Origin header comes from a browser page,
 *   and no browser page is a legitimate MCP client of this host (the
 *   connectors call server to server, the desktop clients are not
 *   browsers). Refused — the DNS-rebinding defence the transport section
 *   requires, in its strictest form.
 * - a bounded body.
 */
final class McpEndpointController
{
    private const int MAX_BODY_BYTES = 1_048_576;

    public function __invoke(Request $request): Response
    {
        if ($request->headers->has('Origin')) {
            return new JsonResponse(['error' => 'forbidden_origin', 'error_description' => 'Browser requests are not accepted on the MCP endpoint.'], 403);
        }

        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return new JsonResponse(['error' => 'payload_too_large'], 413);
        }

        $transport = new HttpTransport($request, (string) $request->header('MCP-Session-Id'));

        /** @var McpServer $server */
        $server = app(McpServer::class, ['transport' => $transport]);
        $server->start();

        return $transport->run();
    }

    public function notAllowed(): Response
    {
        return new Response('', 405, ['Allow' => 'POST']);
    }
}
