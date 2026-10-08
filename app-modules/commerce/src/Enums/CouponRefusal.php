<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * Why a code may not be used here and now (spec §5). `ValidateCouponCode`
 * answers with exactly one — the first check that fails, in the case
 * order below. `Unknown` also covers somebody else's personal code: a
 * leaked code reveals nothing. The value is what a later API answer or a
 * metric label carries; `message()` is what the buyer reads.
 */
enum CouponRefusal: string
{
    case Unknown = 'unknown';
    case Disabled = 'disabled';
    case NotStarted = 'not_started';
    case Expired = 'expired';
    case Exhausted = 'exhausted';
    case PerPersonExhausted = 'per_person_exhausted';
    case Audience = 'audience';
    case NoEligibleLine = 'no_eligible_line';
    case MinOrder = 'min_order';
    case NotCombinable = 'not_combinable';

    public function message(): string
    {
        return match ($this) {
            self::Unknown => __('This code is not valid.'),
            self::Disabled => __('This code has been switched off.'),
            self::NotStarted => __('This code is not valid yet.'),
            self::Expired => __('This code has expired.'),
            self::Exhausted => __('This code has been used up.'),
            self::PerPersonExhausted => __('You have already used this code.'),
            self::Audience => __('This code is not available to you.'),
            self::NoEligibleLine => __('This code does not apply to anything in your cart.'),
            self::MinOrder => __('Your order does not reach the minimum for this code.'),
            self::NotCombinable => __('This code cannot be combined with your other codes.'),
        };
    }
}
