<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Konventix\Extensibility\Events\McpConsentDecided;
use Konventix\Extensibility\OAuth\ClientDirectory;
use Konventix\Extensibility\OAuth\ConsentRequest;
use Konventix\Extensibility\OAuth\McpOAuth;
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
 *
 * Against a look-alike client (review item 5): the redirect host is shown in
 * its punycode form beside the decoded one, an internationalised or
 * mixed-script host and a mixed-script client name are flagged, and so is a
 * redirect host this person has not approved before. A person with an
 * operator-level role, whose client would act on the whole instance, must
 * have confirmed their sign-in in the last fifteen minutes: with their password
 * (Fortify's `password.confirm`), or, when they sign in through the console's
 * single sign-on and have no password, by signing in at the identity provider
 * again (`prompt=login`). A person with neither way — a social-login-only
 * account — is not locked out of the consent, since a gate nobody can pass is
 * not a stronger gate; their role check and the screen itself still apply.
 * There is deliberately no allowlist of domains: that is the operator's
 * product decision.
 *
 * Every decision, approve or decline, is recorded (`McpConsentDecided`), and
 * the code is returned with the issuer (`iss`, RFC 9207).
 */
final class ConsentController
{
    private const string SESSION_KEY = 'mcp_consent';

    private const int TTL_SECONDS = 600;

    /** How recent an operator-level person's sign-in confirmation must be. */
    private const int CONFIRMATION_SECONDS = 900;

    /** Set by Fortify when a password is confirmed; by the console SSO callback after a fresh sign-in. */
    private const string PASSWORD_CONFIRMED = 'auth.password_confirmed_at';

    private const string OIDC_SIGNED_IN = 'auth.console_oidc_at';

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

        if (($confirm = $this->confirmation($request, $user)) !== null) {
            return $confirm;
        }

        $nonce = Str::random(40);
        $request->session()->put(self::SESSION_KEY, [
            'nonce' => hash('sha256', $nonce),
            'query' => $request->query(),
            'user' => (string) $user->getAuthIdentifier(),
            'at' => time(),
        ]);

        $redirectUri = (string) $authRequest->getRedirectUri();
        $host = RedirectUriPolicy::host($redirectUri);
        $display = RedirectUriPolicy::displayHost($redirectUri);

        return Inertia::render('auth/McpConsent', [
            'client' => [
                'name' => $client->name,
                'firstConnection' => ! $client->tokens()->exists(),
                'nameMixesScripts' => RedirectUriPolicy::mixesScripts($client->name),
            ],
            'redirectHost' => $host,
            'redirectHostDisplay' => $display,
            'redirectInternational' => RedirectUriPolicy::isInternational($redirectUri),
            'redirectMixesScripts' => RedirectUriPolicy::mixesScripts($display),
            'redirectNewForYou' => ! $this->hasApprovedHost($user, $operator, $host),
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
            [$authRequest, $client] = $consent->validate((array) $stored['query'], $operator);
        } catch (OAuthServerException $e) {
            return $this->failure($e);
        }

        if (! $this->mayConnect($user, $operator)) {
            return $this->refusal('You do not hold a role at this organisation, so there is nothing a client could act with.');
        }

        if ($this->confirmationDue($request, $user)) {
            return $this->refusal('Your sign-in confirmation expired. Start the connection again from your application.');
        }

        $approved = $request->input('decision') === 'approve';
        event(new McpConsentDecided((string) $user->getAuthIdentifier(), (string) $client->getKey(), $client->name, RedirectUriPolicy::host((string) $authRequest->getRedirectUri()), $approved));

        if (! $approved) {
            app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'consent_denied']);
            // The state and the issuer travel back with the refusal (RFC 6749 §4.1.2.1, RFC 9207); the library only adds the error.
            $redirect = (string) $authRequest->getRedirectUri();
            $params = array_filter(['state' => $authRequest->getState(), 'iss' => McpOAuth::issuer($operator)], static fn (?string $v): bool => $v !== null);
            $redirect .= (str_contains($redirect, '?') ? '&' : '?').http_build_query($params);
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

        return $this->location($response, $operator);
    }

    /**
     * Operator-level people confirm their sign-in first (see the class
     * comment); everyone else goes straight on. Answers the redirect to the
     * confirmation, which comes back to this very request (`url.intended`).
     */
    private function confirmation(Request $request, Authenticatable $user): ?Response
    {
        if (! $this->confirmationDue($request, $user)) {
            return null;
        }

        // Signed in through the console's single sign-on: sign in at the identity provider again, forcing its login prompt.
        if ($request->session()->has(self::OIDC_SIGNED_IN) && Route::has('console-oidc.redirect')) {
            return redirect()->guest(route('console-oidc.redirect', ['reauth' => 1]));
        }

        // A password the person has: Fortify's own confirmation (rate limited, 2FA-aware).
        return redirect()->guest(route('password.confirm'));
    }

    /**
     * True when the person holds an operator-level role, a way to confirm exists
     * for them, and they have not confirmed within `CONFIRMATION_SECONDS`.
     */
    private function confirmationDue(Request $request, Authenticatable $user): bool
    {
        if (! app(ConsoleScope::class)->isOperatorUser()) {
            return false;
        }

        $session = $request->session();
        $recent = fn (string $key): bool => now()->getTimestamp() - (int) $session->get($key, 0) <= self::CONFIRMATION_SECONDS;

        if ($recent(self::PASSWORD_CONFIRMED) || $recent(self::OIDC_SIGNED_IN)) {
            return false;
        }

        return (string) $user->getAuthPassword() !== '' || ($session->has(self::OIDC_SIGNED_IN) && Route::has('console-oidc.redirect'));
    }

    /**
     * Has this person approved a client returning to this host before? Read from
     * the grants they hold or held (a token row exists), compared by punycode host.
     */
    private function hasApprovedHost(Authenticatable $user, Operator $operator, string $host): bool
    {
        return in_array($host, app(ClientDirectory::class)->redirectHostsApprovedBy((string) $user->getAuthIdentifier(), (string) $operator->getKey()), true);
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
    private function location(ResponseInterface $psr, ?Operator $issuer = null): Response
    {
        $response = (new HttpFoundationFactory)->createResponse($psr);
        $target = $response->headers->get('Location');

        if ($target === null || $target === '') {
            return $this->refusal('The client could not be answered.');
        }

        if ($issuer !== null) {
            // RFC 9207: the response says which authorization server it comes from, against mix-up attacks.
            $target .= (str_contains($target, '?') ? '&' : '?').http_build_query(['iss' => McpOAuth::issuer($issuer)]);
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
