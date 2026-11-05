<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Identity\Actions\SignInWithConsoleOidc;
use Konventix\Identity\Concerns\RedirectsOutstandingContractConsent;
use Konventix\Identity\ConsoleSso\ConsoleAccess;
use Konventix\Identity\ConsoleSso\ConsoleOidcOutcome;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\ConsoleSso\ConsoleOidcSignInResult;
use Konventix\Identity\ConsoleSso\OidcClient;
use Konventix\Identity\ConsoleSso\OidcDiscovery;
use Konventix\Identity\ConsoleSso\OidcSignInFailed;
use Konventix\Identity\ConsoleSso\OidcUnavailable;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The console's single sign-on (#534, ADR-0083): send the browser to the
 * identity provider, and turn what comes back into a console session.
 *
 * HTTP only (CLAUDE_extra): the protocol is `OidcClient`, the account and
 * role decisions are `SignInWithConsoleOidc` (dispatched as the system
 * actor). What is left here is the session — state, nonce and PKCE verifier
 * kept between the two requests, the login itself (never remembered, a
 * fresh id) and the console-access check after the role sync (spec §4.7).
 * Every refusal lands on the login page under the `sso` error key with one
 * of a few sentences; which check failed goes to the log line and the
 * metric, never to the page.
 */
final class ConsoleOidcController
{
    use RedirectsOutstandingContractConsent;

    public const string PENDING_SESSION_KEY = 'identity.console_oidc.pending';

    /** How long a started sign-in may stay at the provider. */
    private const int PENDING_SECONDS = 600;

    public function redirect(Request $request, ConsoleOidcSettings $settings, OidcDiscovery $discovery, OidcClient $client): RedirectResponse
    {
        $issuer = $this->issuerOrNotFound($settings);

        try {
            $metadata = $discovery->metadata($issuer);
        } catch (OidcSignInFailed $failure) {
            return $this->refuse(ConsoleOidcOutcome::Unavailable, $failure);
        }

        $pending = [
            'state' => Str::random(40),
            'nonce' => Str::random(40),
            'verifier' => Str::random(64),
            'started_at' => now()->getTimestamp(),
        ];

        $request->session()->put(self::PENDING_SESSION_KEY, $pending);

        return redirect()->away($client->authorizationUrl(
            $metadata,
            route('console-oidc.callback'),
            $pending['state'],
            $pending['nonce'],
            $pending['verifier'],
            // A sensitive step asks the person to prove they are still there (ADR-0096: connecting an AI client).
            reauthenticate: $request->boolean('reauth'),
        ));
    }

    public function callback(
        Request $request,
        ConsoleOidcSettings $settings,
        OidcDiscovery $discovery,
        OidcClient $client,
        ActionDispatcher $dispatcher,
        OperatorContext $operators,
        ConsoleAccess $access,
    ): RedirectResponse {
        $issuer = $this->issuerOrNotFound($settings);

        // Pulled, not read: a callback URL works once. A reload, a replay or
        // the back button finds nothing and is refused.
        $pending = $request->session()->pull(self::PENDING_SESSION_KEY);
        $state = $request->query('state');
        $code = $request->query('code');

        if (! is_array($pending)
            || ! is_string($state)
            || ! hash_equals((string) ($pending['state'] ?? ''), $state)
            || now()->getTimestamp() - (int) ($pending['started_at'] ?? 0) > self::PENDING_SECONDS
            || $request->query('error') !== null
            || ! is_string($code)
            || $code === '') {
            return $this->refuse(ConsoleOidcOutcome::InvalidResponse);
        }

        try {
            $identity = $client->identityFromCallback(
                $discovery->metadata($issuer),
                $code,
                route('console-oidc.callback'),
                (string) $pending['verifier'],
                (string) $pending['nonce'],
            );
        } catch (OidcSignInFailed $failure) {
            return $this->refuse(
                $failure instanceof OidcUnavailable ? ConsoleOidcOutcome::Unavailable : ConsoleOidcOutcome::InvalidResponse,
                $failure,
            );
        }

        /** @var ConsoleOidcSignInResult $result */
        $result = $dispatcher->as(Actor::system(SignInWithConsoleOidc::ACTOR))
            ->dispatch(SignInWithConsoleOidc::class, $identity);

        if ($result->user === null) {
            return $this->refuse($result->outcome);
        }

        // Spec §4.6: the console session, never remembered, a fresh id. No
        // Konventix two-factor or passkey step follows: MFA is the IdP's.
        Auth::guard('web')->login($result->user, remember: false);
        $request->session()->regenerate();
        // When the person last signed in at the identity provider: what a sensitive step (connecting an AI
        // client) accepts as a fresh confirmation for someone who has no password to confirm.
        $request->session()->put('auth.console_oidc_at', now()->getTimestamp());

        $operator = $operators->current() ?? throw new NotFoundHttpException;

        if (! $access->reachable($operator, $result->user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->refuse(ConsoleOidcOutcome::NoConsoleAccess);
        }

        $this->count(ConsoleOidcOutcome::SignedIn);

        return $this->outstandingContractRedirect($request) ?? $this->intendedOnConsole($request, $operator);
    }

    /** A remembered URL on another host (a brand's) is dropped: this login is the console's. */
    private function intendedOnConsole(Request $request, Operator $operator): RedirectResponse
    {
        $intended = $request->session()->get('url.intended');
        $host = is_string($intended) ? parse_url($intended, PHP_URL_HOST) : null;

        if (! is_string($host) || ! is_string($operator->admin_host) || strcasecmp($host, $operator->admin_host) !== 0) {
            $request->session()->forget('url.intended');
        }

        return redirect()->intended(route('admin.dashboard'));
    }

    /** Off, or issuer, client id or secret missing: the routes do not exist. */
    private function issuerOrNotFound(ConsoleOidcSettings $settings): string
    {
        $issuer = $settings->issuer();

        if (! $settings->enabled() || ! $settings->configured() || $issuer === null) {
            throw new NotFoundHttpException;
        }

        return $issuer;
    }

    private function refuse(ConsoleOidcOutcome $outcome, ?OidcSignInFailed $failure = null): RedirectResponse
    {
        $this->count($outcome);

        // Codes only — never a name, an address or a token (observability.md).
        Log::warning('identity.console_oidc.refused', [
            'outcome' => $outcome->value,
            'reason' => $failure?->reason,
        ]);

        return redirect()->route('login')->withErrors(['sso' => $outcome->message()]);
    }

    private function count(ConsoleOidcOutcome $outcome): void
    {
        app(Metrics::class)->increment('identity_console_oidc_sign_ins_total', ['outcome' => $outcome->value]);
    }
}
