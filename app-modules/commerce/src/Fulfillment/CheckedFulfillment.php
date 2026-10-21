<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Enums\FulfillmentType;

/**
 * The fulfillment a checkout settled on (ADR-0087): the order's one type,
 * for `pickup_at_event` the event and the ticket the buyer held at that
 * moment (`TicketHolding::admissionIdFor()`, ADR-0085), and the pickup point
 * the confirmation names. Written onto the order by `PlaceOrderFromCart`.
 */
final readonly class CheckedFulfillment
{
    public function __construct(
        public FulfillmentType $type,
        public ?string $eventId = null,
        public ?string $admissionId = null,
        public ?string $pickupPointName = null,
    ) {}
}
