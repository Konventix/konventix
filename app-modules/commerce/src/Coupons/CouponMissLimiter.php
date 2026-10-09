<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The short lockout after repeated wrong codes (coupons spec §12): a miss
 * counter per account, apart from the `coupon-apply` request throttle. Every
 * code a person types that is refused is one miss, whatever the reason — an
 * unknown code and somebody else's personal code count alike, so a lockout
 * says nothing about which codes exist. A valid code counts for nothing and
 * resets nothing. Five misses within fifteen minutes lock the account's code
 * entry for fifteen minutes from the fifth; while locked, even a valid code
 * is turned away unchecked.
 *
 * One place for both entry points: the cart's `ApplyCouponCode` and the
 * registration form's `CommerceCouponQuote`. Re-validation of codes already
 * on a cart (`CartPricing`) is not an entry and never counts. Cache-backed
 * (`RateLimiter`), so it holds across workers and clears on its own.
 */
final class CouponMissLimiter
{
    public const int MAX_MISSES = 5;

    public const int WINDOW_SECONDS = 900;

    public const int LOCK_SECONDS = 900;

    /**
     * Seconds left on the account's lockout, or 0 when it may enter codes.
     */
    public function lockedForSeconds(string $userId): int
    {
        $until = Cache::get($this->lockKey($userId));

        return is_int($until) ? max(0, $until - now()->getTimestamp()) : 0;
    }

    /**
     * Counts one refused code; the fifth within the window starts the lockout.
     */
    public function miss(string $userId): void
    {
        $key = $this->missKey($userId);

        if (RateLimiter::hit($key, self::WINDOW_SECONDS) >= self::MAX_MISSES) {
            Cache::put($this->lockKey($userId), now()->getTimestamp() + self::LOCK_SECONDS, self::LOCK_SECONDS);
            RateLimiter::clear($key);
        }
    }

    /**
     * What the buyer reads while locked; minutes rounded up, at least one.
     */
    public function message(string $userId): string
    {
        return __('Too many invalid codes. Please try again in :minutes minutes.', [
            'minutes' => max(1, (int) ceil($this->lockedForSeconds($userId) / 60)),
        ]);
    }

    private function missKey(string $userId): string
    {
        return 'coupon-miss:user:'.$userId;
    }

    private function lockKey(string $userId): string
    {
        return 'coupon-miss-lock:user:'.$userId;
    }
}
