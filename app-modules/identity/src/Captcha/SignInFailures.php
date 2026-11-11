<?php

declare(strict_types=1);

namespace Konventix\Identity\Captcha;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The failed sign-in count behind the ALTCHA challenge on the login form
 * (#770): one counter per submitted address and one per IP. Either reaching
 * the threshold makes the next sign-in ask for a solved challenge, and a
 * successful sign-in clears both ("until a success clears it").
 *
 * Deliberately its own counters, independent of the throttle limiters in
 * `IdentityServiceProvider::configureRateLimiting()` (#769 owns those): a
 * limiter refuses, this only decides whether to ask for proof of work.
 *
 * The address never reaches the store in the clear: the key carries a keyed
 * hash of it. The count lives on the persistent store, because an evicted
 * counter would hand a bot a fresh budget, and expires `login_window_minutes`
 * after the first failure of a run (an atomic increment cannot slide it).
 *
 * Why a success clears the IP's count too, and the risk that takes: a person
 * behind a shared address (an event's LAN) who gets their password right
 * should not leave the next person facing a challenge for failures that
 * were not theirs. An attacker holding one valid account could interleave a
 * success to keep their own IP below the threshold — but not the address
 * counters of the accounts they attack, which is the half that matters
 * against credential stuffing.
 */
final class SignInFailures
{
    public function recordFailure(mixed $address, ?string $ip): void
    {
        foreach ($this->keys($address, $ip) as $key) {
            $this->store()->add($key, 0, $this->windowSeconds());
            $this->store()->increment($key);
        }
    }

    /** Whether the next sign-in for this address from this IP must carry a solved challenge. */
    public function due(mixed $address, ?string $ip): bool
    {
        $threshold = (int) config('altcha.login_failures');

        foreach ($this->keys($address, $ip) as $key) {
            if ((int) $this->store()->get($key, 0) >= $threshold) {
                return true;
            }
        }

        return false;
    }

    public function clear(mixed $address, ?string $ip): void
    {
        foreach ($this->keys($address, $ip) as $key) {
            $this->store()->forget($key);
        }
    }

    /**
     * The same normalisation the login limiter applies, and a string whatever
     * arrived (`email[]=a` must not become a 500).
     */
    public static function normalise(mixed $raw): string
    {
        return is_string($raw) ? Str::transliterate(Str::lower(trim($raw))) : 'non-string';
    }

    /**
     * @return list<string>
     */
    private function keys(mixed $address, ?string $ip): array
    {
        return [
            'altcha:signin:address:'.hash_hmac('sha256', self::normalise($address), (string) config('app.key')),
            'altcha:signin:ip:'.($ip ?? 'unknown'),
        ];
    }

    private function windowSeconds(): int
    {
        return (int) config('altcha.login_window_minutes') * 60;
    }

    private function store(): Repository
    {
        return Cache::store((string) config('cache.persistent_store'));
    }
}
