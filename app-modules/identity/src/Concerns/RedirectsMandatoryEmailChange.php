<?php

declare(strict_types=1);

namespace Konventix\Identity\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Identity\Http\Middleware\RedirectMandatoryEmailChange;
use Konventix\Identity\Models\User;

/**
 * The second half of the post-login redirects (#529, U9), beside
 * `RedirectsOutstandingContractConsent` in the same four places: after the
 * consent redirect returned null, an account that must change its address
 * (placeholder or marked undeliverable) goes to `verification.notice`.
 *
 * `url.intended` is left alone — Fortify's verification response consumes it
 * once the link is clicked. The session flag tells
 * `RedirectMandatoryEmailChange` this session was prompted already. A JSON
 * login is never redirected.
 */
trait RedirectsMandatoryEmailChange
{
    private function mandatoryEmailChangeRedirect(Request $request): ?RedirectResponse
    {
        $user = $request->user();

        if ($request->wantsJson() || ! $request->hasSession() || ! $user instanceof User || ! $user->mustChangeEmail()) {
            return null;
        }

        $request->session()->put(RedirectMandatoryEmailChange::SESSION_KEY, true);

        return redirect()->route('verification.notice');
    }
}
