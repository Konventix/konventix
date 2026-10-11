<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out a session whose account has been closed (#432): locked,
 * anonymized or merged after the person logged in. Login already refuses
 * those states (`AuthenticateUser`, the passkey gate), but a session that
 * exists keeps working until it idles out unless something looks at the
 * state on each request. `LockUserAccount` leaves other sessions alone and
 * a merge only destroys the closed account's sessions after its commit, so
 * this is the one place that covers both, and any state change to come.
 *
 * Only the closed states end a session; any other state passes (a model
 * freshly created in the same request, e.g. at signup, has no `state`
 * attribute loaded yet and is the active account it will read back as).
 *
 * The request then continues as a guest: the route's own `auth` middleware
 * turns it into the login redirect (or a 401 for JSON), and public pages
 * simply render signed out. The logout route is left alone so a stale tab
 * can still end its session.
 *
 * Web group only. The token API authenticates by bearer token, not by a
 * user session, so there is no logged-in user whose state could change
 * under it.
 */
final class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $user = $guard->user();

        if ($user instanceof User && in_array($user->state, [AccountState::Locked, AccountState::Anonymized, AccountState::Merged], true) && ! $request->routeIs('logout')) {
            $guard->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return $next($request);
    }
}
