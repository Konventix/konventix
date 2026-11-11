<?php

declare(strict_types=1);

namespace Konventix\Identity\BotGuard;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

/**
 * The bucket of failed sign-ins per submitted address (#769, D-BOT-03).
 *
 * The key is the hash of the normalised address, so the address itself never
 * reaches the cache, a log line or a metric. Normalised the way the other
 * login limiters read it (lower case, transliterated), so `Ada@x` and `ada@x`
 * share one bucket; anything that is not a string shares one bucket of its own.
 */
final class LoginAccountLimit
{
    /** Set on the request by `LimitFailedLoginsPerAccount` when the address is beyond its ceiling. */
    public const string OVER_ATTRIBUTE = 'bot-guard.login-over-ceiling';

    public function enabled(): bool
    {
        return (bool) config('identity.bot_guard.login_account_limit.enabled');
    }

    public function attempts(): int
    {
        return max(1, (int) config('identity.bot_guard.login_account_limit.attempts'));
    }

    public function key(Request $request): string
    {
        $raw = $request->input(Fortify::username());
        $address = is_string($raw) ? Str::transliterate(Str::lower($raw)) : 'non-string';

        return 'login|account|'.hash('sha256', $address);
    }

    /** One failed attempt more against this request's address. */
    public function hit(Request $request): void
    {
        RateLimiter::hit($this->key($request), max(1, (int) config('identity.bot_guard.login_account_limit.minutes')) * 60);
    }

    /** The right password was given: the address starts over. */
    public function clear(Request $request): void
    {
        RateLimiter::clear($this->key($request));
    }
}
