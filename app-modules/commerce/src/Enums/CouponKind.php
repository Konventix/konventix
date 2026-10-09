<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * The four ways a coupon lowers a price (spec D-CPN-03, ADR-0079).
 * `CouponPricer` applies them per line in the order target price →
 * percent → amount per unit → amount per order (spec §5 rule 1); the case
 * order here is that order, but the pricer ranks them explicitly rather
 * than trusting `cases()`.
 *
 * `value` means: the percentage (0–100) for `Percent`, an amount in the
 * line's price basis for the other three (spec §5 rule 8 — gross on a
 * gross-displayed line, net on a net-displayed one).
 */
enum CouponKind: string
{
    case TargetPrice = 'target_price';
    case Percent = 'percent';
    case AmountPerUnit = 'amount_per_unit';
    case AmountPerOrder = 'amount_per_order';
}
