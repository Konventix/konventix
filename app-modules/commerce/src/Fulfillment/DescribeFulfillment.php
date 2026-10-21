<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Data\FulfillmentData;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Models\Order;

/**
 * Turns a cart's target or an order into `FulfillmentData` (ADR-0087): the
 * pickup point is resolved now, from the event (`PickupPoints`) — an order
 * binds to its event, not to a station, so a pickup point renamed or
 * replaced before the event is the one the order page names — and the
 * operator's address is read now, through Platform (`OperatorPickupAddress`).
 */
final class DescribeFulfillment
{
    public function __construct(
        private readonly PickupPoints $pickupPoints,
        private readonly OperatorPickupAddress $pickupAddress,
    ) {}

    public function forTarget(string $brandId, FulfillmentTarget $target): FulfillmentData
    {
        return $this->describe($brandId, $target->type, $target->eventId);
    }

    /** Null for an order without goods to collect. */
    public function forOrder(Order $order): ?FulfillmentData
    {
        if (! $order->fulfillment_type->needsHandover()) {
            return null;
        }

        return $this->describe($order->brand_id, $order->fulfillment_type, $order->event_id);
    }

    /**
     * The three scalars the confirmation mails carry (`fulfillmentType`,
     * `pickupPointName`, `pickupAddress` on one line), for named-argument
     * spreading into the mail payload.
     *
     * @return array{fulfillmentType: string, pickupPointName: ?string, pickupAddress: ?string}
     */
    public function mailFieldsFor(Order $order): array
    {
        $described = $this->forOrder($order);

        return [
            'fulfillmentType' => $order->fulfillment_type->value,
            'pickupPointName' => $described?->pickupPointName,
            'pickupAddress' => $described === null || $described->pickupAddress === [] ? null : implode(', ', $described->pickupAddress),
        ];
    }

    private function describe(string $brandId, FulfillmentType $type, ?string $eventId): FulfillmentData
    {
        return match ($type) {
            FulfillmentType::PickupAtEvent => new FulfillmentData(
                type: $type,
                pickupPointName: $eventId === null ? null : $this->pickupPoints->forEvent($brandId, $eventId)->name(),
            ),
            FulfillmentType::Pickup => new FulfillmentData(
                type: $type,
                pickupAddress: $this->pickupAddress->linesFor($brandId),
            ),
            default => new FulfillmentData(type: $type),
        };
    }
}
