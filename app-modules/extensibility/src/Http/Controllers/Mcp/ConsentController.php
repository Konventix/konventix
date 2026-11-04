<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Konventix\Extensibility\OAuth\ConsentRequest;
use Konventix\Extensibility\OAuth\RedirectUriPolicy;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Laravel\Passport\Bridge\User as BridgeUser;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Response as PsrResponse;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * The consent screen (D-MCP-02, D-MCP-03), on the operator's console host
 * behind the normal Konventix sign-in. A person sees WHO is asking — the
 * client's self-chosen name, which is untrusted, with the host they will be
 * sent back to beside it — and WHAT approving means: the client acts with
 * the person's own rights, on this operator's data. Every request shows the
 * screen: a previous grant never skips it (stricter than Passport's default).
 *
 * The authorization request is validated when the screen is shown and again,
 * from the parameters kept in the person's session, when they decide; the
 * session entry is single-use, bound to the signed-in person, and expires.
 * Declining answers the client `access_denied`. An invalid client or redirect
 * URI never redirects: the person sees an error page instead.
 */
final class ConsentController
{
    private const string SESSION_KEY = 'mcp_consent';

    private const int TTL_SECONDS = 600;

    public function show(Request $request, ConsentRequest $consent): Response
    {
        $operator = app(OperatorContext::class)->current() ?? abort(404);
        $user = $this->user();

        try {
            [$authRequest, $client] = $consent->validate($request->query(), $operator);
        } catch (OAuthServerException $e) {
            return $this->failure($e);
        }

        if (! $this->mayConnect($user, $operator)) {
            return $this->refusal('You do not hold a role at this organisation, so there is nothing a client could act with.');
        }

        $nonce = Str::random(40);
        $request->session()->put(self::SESSION_KEY, [
            'nonce' => hash('sha256', $nonce),
            'query' => $request->query(),
            'user' => (string) $user->getAuthIdentifier(),
            'at' => time(),
        ]);

        $redirectUri = (string) $authRequest->getRedirectUri();

        return Inertia::render('auth/McpConsent', [
            'client' => ['name' => $client->name, 'firstConnection' => ! $client->tokens()->exists()],
            'redirectHost' => RedirectUriPolicy::host($redirectUri),
            'redirectLoopback' => RedirectUriPolicy::isLoopback($redirectUri),
            'organisation' => $operator->name,
            'person' => ['name' => $this->attribute($user, 'name'), 'email' => $this->attribute($user, 'email')],
            'nonce' => $nonce,
            'decideUrl' => route('mcp.consent.decide'),
        ])->toResponse($request);
    }

    public function decide(Request $request, ConsentRequest $consent, AuthorizationServer $server): Response
    {
        $operator = app(OperatorContext::class)->current() ?? abort(404);
        $user = $this->user();
        $stored = $request->session()->pull(self::SESSION_KEY);
        $nonce = $request->input('nonce');

        if (! is_array($stored) || ! is_string($nonce) || ! hash_equals((string) $stored['nonce'], hash('sha256', $nonce))
            || $stored['user'] !== (string) $user->getAuthIdentifier() || time() - (int) $stored['at'] > self::TTL_SECONDS) {
            return $this->refusal('This request expired or was already answered. Start the connection again from your application.');
        }

        try {
            [$authRequest] = $consent->validate((array) $stored['query'], $operator);
        } catch (OAuthServerException $e) {
            return $this->failure($e);
        }

        if (! $this->mayConnect($user, $operator)) {
            return $this->refusal('You do not hold a role at this organisation, so there is nothing a client could act with.');
        }

        if ($request->input('decision') !== 'approve') {
            app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'consent_denied']);
            // The state travels back with the refusal (RFC 6749 §4.1.2.1); the library only adds the error.
            $redirect = (string) $authRequest->getRedirectUri();
            $state = $authRequest->getState();
            $redirect .= $state === null ? '' : (str_contains($redirect, '?') ? '&' : '?').http_build_query(['state' => $state]);
            $denied = OAuthServerException::accessDenied('The person declined.', $redirect);

            return $this->location($denied->generateHttpResponse(new PsrResponse));
        }

        $authRequest->setUser(new BridgeUser((string) $user->getAuthIdentifier() ?: abort(403)));
        $authRequest->setAuthorizationApproved(true);

        try {
            $response = $server->completeAuthorizationRequest($authRequest, new PsrResponse);
        } catch (OAuthServerException $e) {
            return $this->failure($e);
        }

        app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'code_issued']);

        return $this->location($response);
    }

    /**
     * The person must hold at least one role at this operator: a client acting
     * for someone with no rights could do nothing, and consenting for it would
     * only create a grant that starts working the day a role is given.
     */
    private function mayConnect(Authenticatable $user, Operator $operator): bool
    {
        $scope = app(ConsoleScope::class);
        $scope->resolve($operator, $user);

        return $scope->isResolved();
    }

    private function attribute(Authenticatable $user, string $name): string
    {
        return $user instanceof Model ? (string) $user->getAttribute($name) : '';
    }

    private function user(): Authenticatable
    {
        return Auth::user() ?? abort(403);
    }

    /**
     * The client's own redirect (with `code` or `error`). Sent as an Inertia
     * location visit: the page's CSP allows form posts to this site only, and
     * the browser must navigate to the client's host itself.
     */
    private function location(ResponseInterface $psr): Response
    {
        $response = (new HttpFoundationFactory)->createResponse($psr);
        $target = $response->headers->get('Location');

        if ($target === null || $target === '') {
            return $this->refusal('The client could not be answered.');
        }

        return Inertia::location($target);
    }

    private function failure(OAuthServerException $e): Response
    {
        // A request whose client or redirect cannot be trusted is answered here, never by redirecting to it,
        // and never with the library's wording (it names parameters an attacker is probing).
        report_if(config('app.debug'), $e);

        return $this->refusal('The connection request is invalid. Start it again from your application.');
    }

    private function refusal(string $message): Response
    {
        return Inertia::render('auth/McpConsent', ['error' => __($message)])->toResponse(request())->setStatusCode(400);
    }
}
