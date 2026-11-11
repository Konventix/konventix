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
 * The per-account ceiling on wrong passwords at `POST /login` (#769,
 * D-BOT-03).
 *
 * The existing limit is five a minute per address and IP. A distributed run
 * (a thousand attempts from four hundred IPs, never more than ten from one)
 * spends a fresh budget on every IP, so this one counts failures per submitted
 * address across all IPs. Failures are counted by `CountFailedLogin` on the
 * framework's `Failed` event.
 *
 * Beyond the ceiling the request is NOT stopped here: it goes on to
 * authentication, and the right password signs in and clears the counter
 * (operator decision 2026-11-11). Nobody can
 * lock an account out by guessing at it. What this middleware does is refuse a
 * wrong password at once beyond the ceiling, which it can only know after the
 * attempt: the wrong password's own failure is turned into the "too many
 * attempts" message (still counted) by the `Failed` listener, so a guessing run
 * learns nothing it did not know and is told to stop.
 *
 * The middleware therefore only marks the request as over the ceiling; the
 * message is exactly the same for every address, existing or not.
 */
final class LimitFailedLoginsPerAccount
{
    public function __construct(private readonly LoginAccountLimit $limit) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->limit->enabled() && RateLimiter::tooManyAttempts($this->limit->key($request), $this->limit->attempts())) {
            $request->attributes->set(LoginAccountLimit::OVER_ATTRIBUTE, true);
        }

        $response = $next($request);

        // The right password (or its first step, when a second factor follows)
        // clears the address's counter. A refusal by another gate, or a wrong
        // password, leaves neither a session user nor a login in progress.
        if ($this->limit->enabled() && ($request->user() !== null || ($request->hasSession() && $request->session()->has('login.id')))) {
            $this->limit->clear($request);
        }

        return $response;
    }

    /** The refusal a wrong password gets beyond the ceiling. */
    public static function refuse(Request $request, LoginAccountLimit $limit): never
    {
        app(Metrics::class)->increment('identity_login_account_limited_total');

        throw ValidationException::withMessages([
            'email' => [__('Too many failed sign-in attempts for this account. Please try again in :minutes minutes, or reset your password.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($limit->key($request)) / 60)),
            ])],
        ]);
    }
}
