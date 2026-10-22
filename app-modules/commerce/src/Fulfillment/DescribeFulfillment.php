<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Data\FulfillmentData;
use Konventix\Commerce\Data\MyPickupData;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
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
        private readonly LineAges $ages,
        private readonly PickupStanding $standing,
        private readonly PickupCodeImage $codeImages,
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
     * The pickup code, its QR and the standing of the goods lines for the
     * payer's order page (F5c) — only for a paid order that has a code: before
     * the payment there is none, and after a refund or a reversal there is
     * nothing to collect.
     */
    public function pickupFor(Order $order): ?MyPickupData
    {
        if ($order->status !== OrderStatus::Paid || $order->pickup_code === null || ! $order->fulfillment_type->needsHandover()) {
            return null;
        }

        $lines = $this->standing->linesFor([$order])[(string) $order->getKey()];

        return new MyPickupData(
            code: $order->pickup_code,
            qrSvg: $this->codeImages->svg($order->pickup_code),
            lines: $lines,
            open: PickupStanding::isOpen($lines),
            minimumAge: PickupStanding::highestAge($lines),
        );
    }

    /**
     * The scalars the pickup passages of the mails carry: the type, the
     * pickup point or the operator's address on one line, and (F5c) the
     * pickup code — null until the order is paid, which is how the unpaid
     * confirmations know to say "the code follows" — and the highest minimum
     * age among the goods, for the "bring a photo ID" line.
     *
     * @return array{fulfillmentType: string, pickupPointName: ?string, pickupAddress: ?string, pickupCode: ?string, minimumAge: ?int}
     */
    public function mailFieldsFor(Order $order): array
    {
        $described = $this->forOrder($order);

        return [
            'fulfillmentType' => $order->fulfillment_type->value,
            'pickupPointName' => $described?->pickupPointName,
            'pickupAddress' => $described === null || $described->pickupAddress === [] ? null : implode(', ', $described->pickupAddress),
            'pickupCode' => $described === null ? null : $order->pickup_code,
            'minimumAge' => $described === null ? null : $this->ages->highestFor($order),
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
