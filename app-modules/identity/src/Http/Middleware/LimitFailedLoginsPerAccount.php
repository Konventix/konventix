<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\BotGuard\LoginAccountLimit;
use Konventix\Platform\Observability\Metrics;
use Symfony\Component\HttpFoundation\Response;

/**
 * The per-account ceiling on `POST /login` (#769, D-BOT-03).
 *
 * The existing limit is five a minute per address and IP. A distributed run
 * (a thousand attempts from four hundred IPs, never more than ten from one)
 * spends a fresh budget on every IP, so this one counts failures per submitted
 * address across all IPs, as the two-factor challenge already does. Failures
 * are counted by `CountFailedLogin` on the framework's `Failed` event; this
 * middleware only asks whether the budget is spent.
 *
 * While it is, the right password is held back too: a limit that let the
 * correct guess through would only tell the sweep which guess was right. The
 * cost is that anyone can hold one address's sign-in back for the rest of the
 * hour with twenty wrong passwords. That was accepted with the decision, and
 * the person has the password reset and the passkey, neither of which this
 * touches.
 *
 * The answer is a validation message on the address field, the shape the login
 * page already renders, and it exists for every address alike, so it says
 * nothing about whether an account does.
 */
final class LimitFailedLoginsPerAccount
{
    public function __construct(private readonly LoginAccountLimit $limit) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->limit->enabled()) {
            $key = $this->limit->key($request);

            if (RateLimiter::tooManyAttempts($key, $this->limit->attempts())) {
                app(Metrics::class)->increment('identity_login_account_limited_total');

                throw ValidationException::withMessages([
                    'email' => [__('Too many failed sign-in attempts for this account. Please try again in :minutes minutes, or reset your password.', [
                        'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
                    ])],
                ]);
            }
        }

        return $next($request);
    }
}
