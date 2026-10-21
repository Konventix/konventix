<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The youth-protection mark of a shop product (D-COM-33): none, 16 or 18.
 *
 * F5a shows it — a hint in the shop, on the product page and in the cart.
 * The confirmation that the person collecting is old enough belongs to the
 * handover and arrives with F5b; nothing here blocks a purchase, because the
 * law asks for the check where the goods change hands, not at the till of a
 * web shop that takes a pre-order.
 *
 * The backing values are strings, not integers: `none` has no age and the
 * column is a plain string, so the three read alike on the wire.
 */
#[TypeScript]
enum AgeRestriction: string
{
    case None = 'none';
    case From16 = '16';
    case From18 = '18';

    /** The age in years, or null for an unrestricted product. */
    public function minimumAge(): ?int
    {
        return match ($this) {
            self::None => null,
            self::From16 => 16,
            self::From18 => 18,
        };
    }

    public function isRestricted(): bool
    {
        return $this !== self::None;
    }
}
