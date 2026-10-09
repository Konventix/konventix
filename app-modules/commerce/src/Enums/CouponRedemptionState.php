<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * A use of a coupon (spec §7). `Reserved` and `Spent` count against every
 * limit; `Released` gives the use back and never counts again — the row
 * stays for the audit trail.
 */
enum CouponRedemptionState: string
{
    case Reserved = 'reserved';
    case Spent = 'spent';
    case Released = 'released';
}
