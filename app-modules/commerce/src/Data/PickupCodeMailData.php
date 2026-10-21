<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The typed payload for `commerce.pickup-code` (F5c, D-COM-22, ADR-0087
 * point 5): the mail a pickup order's payer gets the moment it is paid, with
 * the code in the text and its QR as a PNG embedded in the body (`qrContentId`, the
 * Content-ID of `pickup-code.png`).
 *
 * `fulfillmentType`, `pickupPointName`, `pickupAddress`, `pickupCode` and
 * `minimumAge` are the scalars `Fulfillment\DescribeFulfillment::mailFieldsFor()`
 * answers — the same words every pickup mail renders from one shared block.
 * `eventName` and `eventStartsAt` (the start on the event's own clock, zone
 * named) come from Commerce's event-schedule read model and are null while it
 * does not know the event. `lines` are what was ordered.
 */
#[TypeScript]
final class PickupCodeMailData extends Data
{
    /**
     * @param  list<array{label: string, quantity: int}>  $lines
     */
    public function __construct(
        public readonly string $orderNumberShort,
        public readonly ?string $recipientName,
        public readonly string $fulfillmentType,
        public readonly ?string $pickupPointName,
        public readonly ?string $pickupAddress,
        public readonly string $pickupCode,
        public readonly ?int $minimumAge,
        public readonly array $lines,
        public readonly ?string $eventName,
        public readonly ?string $eventStartsAt,
        public readonly string $orderUrl,
        public readonly string $ordersUrl,
        /** The Content-ID of the embedded QR PNG (`cid:`); null where the mail carries none (a console preview). */
        public readonly ?string $qrContentId = null,
    ) {}
}
