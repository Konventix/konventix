<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Carbon\CarbonInterface;
use Konventix\Commerce\Models\Coupon;

/**
 * What the console says about a coupon (coupons spec §9): derived, never
 * stored. Archived wins over switched off, switched off over the dates.
 */
enum CouponStatus: string
{
    case Active = 'active';
    case Scheduled = 'scheduled';
    case Expired = 'expired';
    case SwitchedOff = 'switched_off';
    case Archived = 'archived';

    public static function of(Coupon $coupon, CarbonInterface $at): self
    {
        return match (true) {
            $coupon->archived_at !== null => self::Archived,
            $coupon->disabled_at !== null => self::SwitchedOff,
            $coupon->starts_at->greaterThan($at) => self::Scheduled,
            $coupon->ends_at !== null && $coupon->ends_at->lessThanOrEqualTo($at) => self::Expired,
            default => self::Active,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
