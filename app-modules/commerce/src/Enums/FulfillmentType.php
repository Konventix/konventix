<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How the goods of a product reach the buyer (F5b, D-COM-21, D-COM-28,
 * ADR-0087). A product carries one; an order carries exactly one — `none`
 * included — so drinks to collect at the event are an order of their own and
 * never ride along with a ticket.
 *
 * - `None`: nothing changes hands — a ticket, a registration, a digital item,
 *   and every product that existed before F5b.
 * - `PickupAtEvent`: collected at the event's pickup point (a station of
 *   type `pickup`, D-COM-25) by whoever shows the code (D-COM-23); only a
 *   buyer who already holds a ticket to the product's event may order it.
 * - `Pickup`: collected at the operator's own address.
 * - `Shipping`: an enum case only (D-COM-28) — no shipping costs, no address,
 *   not selectable in the console.
 *
 * Additive: a new way is a new case, its label, and its rules below.
 */
#[TypeScript]
enum FulfillmentType: string
{
    case None = 'none';
    case PickupAtEvent = 'pickup_at_event';
    case Pickup = 'pickup';
    case Shipping = 'shipping';

    /** The words a person reads for this type (ADR-0068). */
    public function label(): string
    {
        return match ($this) {
            self::None => __('Nothing to collect'),
            self::PickupAtEvent => __('Pickup at the event'),
            self::Pickup => __('Pickup at the organiser'),
            self::Shipping => __('Shipping'),
        };
    }

    /**
     * Whether the console may set it (D-COM-28: shipping is not built yet).
     */
    public function isSelectable(): bool
    {
        return $this !== self::Shipping;
    }

    /**
     * Whether goods change hands in person, so the lines of such an order
     * carry a fulfillment status (D-COM-24: paid → prepared → handed over).
     */
    public function needsHandover(): bool
    {
        return $this === self::PickupAtEvent || $this === self::Pickup;
    }

    /**
     * Whether a product of this type must name its event: the pickup point
     * and the ticket the buyer must hold are the event's.
     */
    public function needsEvent(): bool
    {
        return $this === self::PickupAtEvent;
    }
}
