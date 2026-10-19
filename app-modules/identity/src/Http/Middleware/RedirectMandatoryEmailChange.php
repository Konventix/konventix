<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Konventix\Identity\Models\User;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * #529, U9: the backstop for sessions that exist already. A login redirects
 * a marked or placeholder account to `verification.notice` itself
 * (`Concerns\RedirectsMandatoryEmailChange`); a remember-me session never
 * logs in, so this sends it there once, on its next plain page request. Not a
 * hard lock: tickets, the seat plan and the inbox stay reachable afterwards,
 * and the flag below keeps the prompt to one per session.
 *
 * Plain page request: GET, not JSON, no Inertia partial reload, no browser
 * prefetch, and an `Accept` that is empty, names `text/html` or starts with
 * a wildcard — an `<img>` or `<link>` request must not use up the one prompt.
 * A `Sec-Fetch-Dest` other than `document` (a service worker script, a
 * manifest, an `<iframe>`) is never a page, whatever it accepts.
 *
 * Exempt: the form and the verification routes themselves, `account-email.store`,
 * logout, the legal texts and the consent routes, and the operator console
 * host (staff sign in there with whatever address they have; the form lives on
 * the brand host).
 *
 * The second job is the resend route (U3): `POST verification.send` for a
 * marked account answers with the form and sends nothing. `User` already sends
 * no mail to a marked address; this makes the route's answer match, without
 * wrapping Fortify's route.
 *
 * Web group only, appended after `EnsureAccountIsActive`.
 */
final class RedirectMandatoryEmailChange
{
    /** Set at login (the trait) and by this middleware; gone with the session. */
    public const string SESSION_KEY = 'identity.email_change_prompted';

    private const array EXEMPT_ROUTES = [
        'verification.notice',
        'verification.send',
        'verification.verify',
        'account-email.store',
        'logout',
        'policies.*',
        'consents.*',
        'platform.pages.show',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $user = Auth::guard('web')->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if ($request->routeIs('verification.send') && $user->isEmailUndeliverable()) {
            return redirect()->route('verification.notice');
        }

        if (! $user->mustChangeEmail()
            || $request->session()->get(self::SESSION_KEY) === true
            || ! $this->isPlainPageRequest($request)
            || $request->route() === null
            || $request->routeIs(...self::EXEMPT_ROUTES)
            || app(OperatorContext::class)->hasOperator()) {
            return $next($request);
        }

        $request->session()->put(self::SESSION_KEY, true);
        $request->session()->put('url.intended', $request->fullUrl());

        return redirect()->route('verification.notice');
    }

    private function isPlainPageRequest(Request $request): bool
    {
        if (! $request->isMethod('GET') || $request->expectsJson()) {
            return false;
        }

        if ($request->header('X-Inertia-Partial-Component') !== null || $request->header('Purpose') === 'prefetch') {
            return false;
        }

        // An Inertia visit is a page navigation although the browser sends
        // `Sec-Fetch-Dest: empty` and its own `Accept` on that XHR.
        if ($request->header('X-Inertia') !== null) {
            return true;
        }

        // Absent in tests and old clients; present and not `document` for a
        // routed script, manifest or frame request that also sends `*/*`.
        $dest = $request->header('Sec-Fetch-Dest');

        if ($dest !== null && $dest !== 'document') {
            return false;
        }

        $accept = (string) $request->header('Accept', '');

        return $accept === '' || str_contains($accept, 'text/html') || str_starts_with($accept, '*/*');
    }
}
