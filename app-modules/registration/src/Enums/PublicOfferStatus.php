<?php

declare(strict_types=1);

namespace Konventix\Registration\Enums;

/**
 * Why a registration type is or is not offered on the public event page
 * (#405). The answer of `RegistrationType::publicOfferStatus()`, which
 * agrees with `Offers\PublicOffers::query()` — pinned by test.
 */
enum PublicOfferStatus: string
{
    /** Listed and on sale. */
    case Offered = 'offered';

    /** Listed and announced; the sale has not started yet. */
    case NotYetOnSale = 'not_yet';

    /** Public, but the sale is over: no longer listed. */
    case SaleEnded = 'ended';

    /** Reachable by direct link only, never listed (D-COM-02). */
    case LinkOnly = 'link';

    /** Reachable with an invite token only, never listed (D-COM-02). */
    case InviteOnly = 'invite';
}
