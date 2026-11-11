<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Identity\Actions\CompleteSocialSignup;
use Konventix\Identity\Actions\LinkSocialIdentity;
use Konventix\Identity\BotGuard\SignupFormStamp;
use Konventix\Identity\Concerns\RedirectsMandatoryEmailChange;
use Konventix\Identity\Concerns\RedirectsOutstandingContractConsent;
use Konventix\Identity\Data\CompleteSocialSignupData;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\KnownSocialIdentityQuery;
use Konventix\Identity\Social\SocialAuthenticationFailed;
use Konventix\Identity\Social\SocialIdentityAlreadyLinked;
use Konventix\Identity\Social\SocialIdentityData;
use Konventix\Identity\Social\SocialProvider;
use Konventix\Identity\Social\SocialProviderRegistry;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Identity\Social\UnknownSocialProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Legal\SignupLegalTexts;
use Konventix\Platform\Operators\OperatorPresence;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The two ends of a social login: send the person to the provider, and decide
 * what the verified identity coming back means.
 *
 * The controller translates HTTP to Actions and nothing else (CLAUDE_extra).
 * Everything security-relevant happened before `callback()` runs: the driver
 * verified the assertion and consumed the nonce, and an identity object exists
 * only if both succeeded. What is left here is the branch, and it has exactly
 * three arms.
 *
 * #533 (ADR-0082): every step asks `SocialProviderSettings` whether the
 * provider's action is on for the request's brand — the redirect, the
 * callback again (a switch can change while the person is at the provider),
 * and the completion step. The console host resolves no brand, so the
 * operator's values apply there.
 */
final class SocialAuthController
{
    use RedirectsMandatoryEmailChange;
    use RedirectsOutstandingContractConsent;

    /**
     * Where a completed handshake waits while the person fills in the details
     * the provider could not supply. Namespaced by provider so two half-
     * finished signups cannot be confused for one another.
     */
    public const PENDING_SESSION_KEY = 'identity.social.pending';

    /** Whether the person asked to stay signed in when they started (WP194 §3.2). */
    public const REMEMBER_SESSION_KEY = 'identity.social.remember';

    public function redirect(Request $request, string $provider, SocialProviderRegistry $registry, SocialProviderSettings $settings): RedirectResponse
    {
        $driver = $this->provider($provider, $registry);

        // #533 rule 5: the action this round trip is for decides — a signed-in
        // person is here to link, a guest to log in (sign-up rides on log-in,
        // rule 1). A switched-off action is a URL that does not exist.
        if (! $settings->allows($driver->key(), Auth::check() ? SocialAction::Link : SocialAction::Login, $this->brandId())) {
            throw new NotFoundHttpException;
        }

        // A persistent login is not exempt from consent; the checkbox is the
        // consent, and it has to travel through the provider round trip.
        $request->session()->put(self::REMEMBER_SESSION_KEY, $request->boolean('remember'));

        return $driver->redirect();
    }

    public function callback(Request $request, string $provider, SocialProviderRegistry $registry, SocialProviderSettings $settings, ActionDispatcher $dispatcher): RedirectResponse
    {
        $driver = $this->provider($provider, $registry);
        $brandId = $this->brandId();

        // #533 rule 5, again: a switch may have changed since the redirect.
        // Asked before the handshake, so a switched-off provider costs no
        // round trip to it.
        if (Auth::check() && ! $settings->allows($driver->key(), SocialAction::Link, $brandId)) {
            return $this->refuseLink($driver);
        }

        if (! Auth::check() && ! $settings->allows($driver->key(), SocialAction::Login, $brandId)) {
            return $this->refuseLogin($driver);
        }

        try {
            $identity = $driver->identityFromCallback($request);
        } catch (SocialAuthenticationFailed) {
            // Deliberately vague, and deliberately the same message for every
            // cause: which half of a forgery failed is not something to tell
            // whoever sent it.
            $message = __('That sign-in could not be completed. Please try again.');

            // A signed-in person was linking: tell them where they are.
            return Auth::check()
                ? redirect()->route('linked-accounts.edit')->withErrors(['provider' => $message])
                : redirect()->route('login')->withErrors(['email' => $message]);
        }

        $existing = $this->findIdentity($identity, $dispatcher);

        // Signed-in first, deliberately. Deciding "identity known" first would
        // mean a signed-in person who connects a Steam account belonging to a
        // different login gets silently switched into that other account —
        // legitimate, since they proved they hold it, but a session that
        // changes owner without saying so is not something to do quietly. They
        // came here to link; if they cannot, they are told why.
        if (Auth::check()) {
            /** @var User $user */
            $user = Auth::user();

            try {
                $dispatcher->dispatch(LinkSocialIdentity::class, $user, $identity);
            } catch (SocialIdentityAlreadyLinked $exception) {
                return redirect()->route('linked-accounts.edit')
                    ->withErrors(['provider' => $exception->getMessage()]);
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => __('Account linked.')]);

            return redirect()->route('linked-accounts.edit');
        }

        if ($existing !== null) {
            return $this->logIn($existing->user, $request);
        }

        // #533 rule 2: nobody recognised and sign-up is off — no pending
        // identity, and the way to the same place through linking when that
        // is on.
        if (! $settings->allows($driver->key(), SocialAction::Signup, $brandId)) {
            return $this->refuseUnknownIdentity($driver, $settings, $brandId);
        }

        // Nobody signed in and nobody recognised: this is a signup. The
        // verified identity is stashed rather than posted onward, so the
        // completion request cannot be handed a provider id of its own
        // choosing.
        $request->session()->put(self::PENDING_SESSION_KEY, $identity->toArray());

        return redirect()->route('social.complete', ['provider' => $identity->provider]);
    }

    /**
     * Ask for what the provider could not supply.
     *
     * Reads the stash rather than the query string: the provider identity this
     * signup will be linked to is not something the request may name.
     */
    public function complete(
        Request $request,
        string $provider,
        SocialProviderRegistry $registry,
        SocialProviderSettings $settings,
        OperatorPresence $operatorPresence,
        SignupLegalTexts $legalTexts,
        SignupFormStamp $stamps,
    ): Response|RedirectResponse {
        $driver = $this->provider($provider, $registry);
        $pending = $this->pendingIdentity($request, $driver->key());

        if ($pending === null) {
            return $this->restartSignIn();
        }

        // #533 (R5): sign-up may have been switched off since the callback.
        if (! $settings->allows($driver->key(), SocialAction::Signup, $this->brandId())) {
            $request->session()->forget(self::PENDING_SESSION_KEY);

            return $this->refuseUnknownIdentity($driver, $settings, $this->brandId());
        }

        return Inertia::render('auth/CompleteSocialSignup', [
            'provider' => $driver->key(),
            'providerLabel' => $driver->label(),
            // Prefilled only as a suggestion — the person may not want their
            // Steam persona shown at an event, and a deployment with no Web API
            // key has nothing to suggest at all.
            'suggestedName' => $pending->nickname,
            // #533: Discord asserts an address; it only pre-fills the field —
            // the ordinary verification mail follows, and an address already in
            // use is refused exactly as for a typed one.
            'suggestedEmail' => $pending->email,
            // #350: one checkbox per policy version the brand requires, the
            // same list the email form shows.
            'legalTexts' => $legalTexts->required(),
            // #767: the hidden field and the signed time stamp, null while switched off.
            'botGuard' => $stamps->props('social'),
            // This page creates an account, so it says whose (#184) — the
            // same prop every Fortify auth view carries.
            ...$operatorPresence->props(),
        ]);
    }

    public function store(Request $request, string $provider, SocialProviderRegistry $registry, SocialProviderSettings $settings, ActionDispatcher $dispatcher): RedirectResponse
    {
        $driver = $this->provider($provider, $registry);
        $pending = $this->pendingIdentity($request, $driver->key());

        if ($pending === null) {
            return $this->restartSignIn();
        }

        // #533 (R5): sign-up may have been switched off since the callback.
        if (! $settings->allows($driver->key(), SocialAction::Signup, $this->brandId())) {
            $request->session()->forget(self::PENDING_SESSION_KEY);

            return $this->refuseUnknownIdentity($driver, $settings, $this->brandId());
        }

        // An address already in use is refused, and deliberately not linked to
        // the account that holds it. Steam asserts no email, so this address is
        // simply whatever the holder of that Steam account typed — linking on a
        // match would be account takeover by typing. The person signs in with
        // that account and links Steam from their settings instead.
        //
        // ADR-0016/#18: the refusal must not be visible to whoever typed the
        // address, so `CompleteSocialSignup::handle()` returns `null` instead
        // of throwing or returning the account it declined to link, and this
        // method answers exactly as it would for a fresh signup — no
        // `Auth::login()` (there is nothing of the requester's to log into),
        // but the same redirect either way. The existing account is told
        // instead (`AuthMailer::sendRegistrationAttemptNotice()`, called from
        // inside the Action).
        $data = CompleteSocialSignupData::validateAndCreate($request->all());

        // The person is a guest here: the account is created by the named
        // system actor of this path (step-5 R53), not by nobody.
        $user = $dispatcher->as(Actor::system('identity:social-signup'))
            ->dispatch(CompleteSocialSignup::class, $data, $pending);

        $request->session()->forget(self::PENDING_SESSION_KEY);

        $remember = (bool) $request->session()->pull(self::REMEMBER_SESSION_KEY, false);

        if ($user !== null) {
            Auth::login($user, remember: $remember);
        }

        // Unconditional, like `AccountRegistrationController`: the session
        // cookie rotates the same way whether or not an account exists to
        // log into, which is one fewer signal a response-diffing script
        // could read between the two branches.
        $request->session()->regenerate();

        // GitLab #205: the same contract-consent gate the password login
        // applies, on the way in that Fortify's responses never see. The
        // `require-consent` alias on this route cannot do it — the person is
        // still a guest when the middleware runs. A guest here (the
        // duplicate-address branch) owes no such redirect, and
        // `outstandingContractRedirect()` answers null for one without
        // needing a special case (its own docblock: session-only, and it
        // reads nothing about who is signed in).
        return $this->outstandingContractRedirect($request) ?? redirect()->intended(route('dashboard'));
    }

    /**
     * The stashed identity, if there is one and it belongs to this provider.
     *
     * Null covers every way a completion request can arrive without a live
     * handshake behind it: a bookmarked URL, a session that expired mid-signup,
     * or a person who started with one provider and finished at another's
     * address.
     */
    private function pendingIdentity(Request $request, string $provider): ?SocialIdentityData
    {
        /** @var array<string, mixed>|null $pending */
        $pending = $request->session()->get(self::PENDING_SESSION_KEY);

        if ($pending === null) {
            return null;
        }

        $identity = SocialIdentityData::from($pending);

        return $identity->provider === $provider ? $identity : null;
    }

    private function restartSignIn(): RedirectResponse
    {
        return redirect()->route('login')
            ->withErrors(['email' => __('That sign-in has expired. Please start again.')]);
    }

    /**
     * Log in an account an identity already points at.
     *
     * Reuses the same refusals the password path applies — a locked or
     * anonymized account must not become reachable just because it once linked
     * a Steam login. Remembers the session only if the redirect that started
     * this round trip carried `remember=1` (WP194 §3.2) — the stashed choice
     * is pulled, never assumed.
     */
    private function logIn(User $user, Request $request): RedirectResponse
    {
        if ($user->state === AccountState::Locked) {
            return redirect()->route('login')
                ->withErrors(['email' => __('This account has been locked. Contact support to regain access.')]);
        }

        if ($user->state === AccountState::Anonymized) {
            return redirect()->route('login')
                ->withErrors(['email' => __('That sign-in could not be completed. Please try again.')]);
        }

        // #81: `MergeUserAccounts` moves every SocialIdentity row off a
        // merged account, so `findIdentity()` above can no longer resolve
        // one to a Merged user in the first place — this is belt and
        // braces for the same reason the Anonymized check above is.
        if ($user->state === AccountState::Merged) {
            return redirect()->route('login')
                ->withErrors(['email' => __('That sign-in could not be completed. Please try again.')]);
        }

        $remember = (bool) $request->session()->pull(self::REMEMBER_SESSION_KEY, false);

        // #693 review S4: an account with two-factor on must not get past it
        // just because the first factor was a linked provider. Hand the
        // person to Fortify's own challenge exactly as
        // `RedirectIfTwoFactorAuthenticatable` does on the password path:
        // `login.id` / `login.remember` are the session keys
        // `TwoFactorLoginRequest::challengedUser()` and `remember()` read, so
        // the challenge, its `two-factor` limiter and the
        // `ConsentAwareTwoFactorLoginResponse` (consent and mandatory-email
        // redirects, `Login` event and brand membership) all run unchanged
        // once the code is right. Nobody is signed in until then.
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->regenerate();
            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => $remember,
            ]);

            return redirect()->route('two-factor.login');
        }

        // Fires `Login`, which is what records the brand membership
        // (ADR-0016) — the same wiring the password path uses, unchanged.
        Auth::login($user, remember: $remember);

        $request->session()->regenerate();

        // GitLab #205, as in `store()` above. Consent first: it is the legal
        // gate, and it hands the intended URL back afterwards.
        if (($consent = $this->outstandingContractRedirect($request)) !== null) {
            return $consent;
        }

        // #293, #529: an account that must change its address (carried over
        // without one, or the one it has no longer receives mail) goes
        // straight to the page that collects it. `verified` would bounce it
        // there from `dashboard` anyway; sending it directly means the first
        // thing the person sees explains itself.
        if (($change = $this->mandatoryEmailChangeRedirect($request)) !== null) {
            return $change;
        }

        return redirect()->intended(route('dashboard'));
    }

    /**
     * #533 rule 4: the button is gone and the callback refuses. Accounts
     * without a password can reset one — every account a social sign-up
     * created has a real address.
     */
    private function refuseLogin(SocialProvider $driver): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => __(
            'Signing in with :provider is not available at the moment. Log in with your email address and password, or reset your password.',
            ['provider' => $driver->label()],
        )]);
    }

    /**
     * #533 rule 2. The second sentence only where linking is on: it names a
     * way that must exist.
     */
    private function refuseUnknownIdentity(SocialProvider $driver, SocialProviderSettings $settings, ?string $brandId): RedirectResponse
    {
        $message = __('No account is connected to this :provider account yet.', ['provider' => $driver->label()]);

        if ($settings->allows($driver->key(), SocialAction::Link, $brandId)) {
            $message .= ' '.__('Log in and connect it under “Linked accounts”.');
        }

        return redirect()->route('login')->withErrors(['email' => $message]);
    }

    /**
     * #533 rule 3: linking off. Already linked identities stay listed and
     * removable; a new one is refused.
     */
    private function refuseLink(SocialProvider $driver): RedirectResponse
    {
        return redirect()->route('linked-accounts.edit')->withErrors(['provider' => __(
            'Connecting a :provider account is not available at the moment.',
            ['provider' => $driver->label()],
        )]);
    }

    /**
     * The brand the request resolved, or null on the console host (the
     * operator's values apply there).
     */
    private function brandId(): ?string
    {
        return app(BrandContext::class)->id();
    }

    private function findIdentity(SocialIdentityData $identity, ActionDispatcher $dispatcher): ?SocialIdentity
    {
        // A guest about to log in: the lookup runs as this path's named actor
        // (step-5 R53). Eager, not lazy: `Model::shouldBeStrict()` refuses a
        // lazy `->user` on a row a query returned.
        /** @var SocialIdentity|null */
        return $dispatcher->as(Actor::system('identity:social-sign-in'))
            ->query(KnownSocialIdentityQuery::class, $identity->provider, $identity->providerUserId)
            ->with('user')
            ->first();
    }

    /**
     * An unregistered provider key is a URL that does not exist, not a 500.
     */
    private function provider(string $provider, SocialProviderRegistry $registry): SocialProvider
    {
        try {
            return $registry->get($provider);
        } catch (UnknownSocialProvider) {
            throw new NotFoundHttpException;
        }
    }
}
