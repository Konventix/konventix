<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The authorization endpoint the discovery document advertises lives on the
 * MCP host, but a person signs in and consents on the operator's console host
 * (ADR-0096): that is where the normal Konventix sign-in, the console OIDC
 * and the session cookie are. This hands the request over, parameters
 * untouched. It decides nothing and validates nothing: the console host
 * validates the whole authorization request (client, redirect URI, PKCE)
 * before it shows anything, and the target is fixed to the operator's own
 * console host, so it is not an open redirect.
 */
final class AuthorizeRedirectController
{
    public function __invoke(Request $request): Response
    {
        $adminHost = app(OperatorContext::class)->current()?->admin_host;

        if (! is_string($adminHost) || $adminHost === '') {
            return new JsonResponse(['error' => 'server_error', 'error_description' => 'This operator has no console host to sign in on.'], 503);
        }

        $query = (string) $request->server->get('QUERY_STRING', '');

        if (strlen($query) > 4000) {
            return new JsonResponse(['error' => 'invalid_request', 'error_description' => 'The authorization request is too long.'], 414);
        }

        return new RedirectResponse($request->getScheme().'://'.$adminHost.'/oauth/mcp/authorize'.($query === '' ? '' : '?'.$query), 302);
    }
}
