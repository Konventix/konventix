<?php

declare(strict_types=1);

namespace Konventix\Registration\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where one row of the `ticket-stats` block stands (D-REG-25): what a
 * visitor is told about a group of ticket types right now. Derived at render
 * time from the types' sales windows and the remaining capacity — see
 * `Stats\PublicTicketStats::stateOf()` for the precedence.
 */
#[TypeScript]
enum TicketStatsState: string
{
    /** Nothing of the group is on sale yet and a sale start lies ahead. */
    case BeforeSale = 'before-sale';

    /** On sale, with room left (or without a ceiling at all). */
    case OnSale = 'on-sale';

    /** On sale, and the remaining places are at or below the block's threshold. */
    case FewLeft = 'few-left';

    /** Every place is taken. */
    case SoldOut = 'sold-out';

    /**
     * Every place is taken, but only because of open carts: the places come
     * back if those carts lapse (#706). Carries no count of them.
     */
    case InCarts = 'in-carts';

    /** The sale is over and nothing is left to announce. */
    case AfterSale = 'after-sale';
}
