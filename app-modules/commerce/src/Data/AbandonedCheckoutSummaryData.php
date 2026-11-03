<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The payload of `commerce.checkout-abandoned-summary` (D-NTF-08, #649 AP5):
 * one brand's abandoned checkouts since the last 08:00 summary — how many,
 * what they would have been worth (one formatted amount per currency, joined),
 * the buyers who abandoned repeatedly and bought nothing since, and the order
 * console's "abandoned checkouts" view.
 *
 * One payload goes to every recipient and each reads it in their own
 * language, so the total is carried formatted for both (`totalDe`,
 * `totalEn`), the way `PaymentReversedMailData` carries its reason.
 */
final class AbandonedCheckoutSummaryData extends Data
{
    /**
     * @param  list<AbandonedCheckoutBuyerData>  $repeatedBuyers
     */
    public function __construct(
        public readonly int $count,
        public readonly string $totalDe,
        public readonly string $totalEn,
        #[DataCollectionOf(AbandonedCheckoutBuyerData::class)]
        public readonly array $repeatedBuyers,
        public readonly string $url,
    ) {}
}
