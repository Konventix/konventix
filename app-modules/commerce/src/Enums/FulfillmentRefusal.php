<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * Why a product could not go into the cart, or the cart could not become an
 * order, for a fulfillment reason (F5b, ADR-0087). The value is the
 * `reason` label of `konventix_fulfillment_refusals_total`, a bounded set.
 */
enum FulfillmentRefusal: string
{
    /** The cart already holds another fulfillment type (D-COM-21). */
    case Mixed = 'mixed';

    /** Goods to collect at another event than the ones already in the cart. */
    case OtherEvent = 'other_event';

    /** `pickup_at_event` without a valid ticket to the event (D-PLT-23). */
    case NoTicket = 'no_ticket';

    /** The event has no pickup point, or several (D-COM-25). */
    case NoPickupPoint = 'no_pickup_point';

    /** A `pickup_at_event` product names no event (a data error the console refuses). */
    case NoEvent = 'no_event';

    /** A type that is not sold yet (`shipping`, D-COM-28). */
    case NotAvailable = 'not_available';
}
