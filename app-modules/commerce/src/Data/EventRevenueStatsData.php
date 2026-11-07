<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the Event dashboard's revenue card fetches: the event's money figures
 * (the same `Orders\EventCommerceStats` the token API reads, see
 * {@see CommerceEventStatsData}) beside the card's three buttons.
 */
#[TypeScript]
final class EventRevenueStatsData extends Data
{
    /**
     * @param  list<CommerceEventPaidData>  $paid
     * @param  list<CommerceEventOpenData>  $open
     * @param  list<CommerceEventReversedData>  $reversed
     */
    public function __construct(
        public readonly array $paid,
        public readonly array $open,
        public readonly array $reversed,
        /** The cash desk's own capability, `BookPayment` (ADR-0018). */
        public readonly bool $canBook,
        /** F5d (D-COM-31): may hand over pickup orders (`commerce.manage-products`). */
        public readonly bool $canHandOver,
        /** F5d: paid pickup orders of the event, 0 without the capability. */
        public readonly int $pickupOrders,
    ) {}

    /** `of*`, never `from*` (.ai/rules/data.md). */
    public static function ofStats(CommerceEventStatsData $stats, bool $canBook, bool $canHandOver, int $pickupOrders): self
    {
        return new self($stats->paid, $stats->open, $stats->reversed, $canBook, $canHandOver, $pickupOrders);
    }
}
