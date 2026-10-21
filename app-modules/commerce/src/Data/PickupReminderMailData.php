<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The typed payload for `commerce.pickup-reminder` (F5c, D-COM-32): the
 * reminder the morning before the event, to everybody who still has goods to
 * collect. `openLines` are what is left to hand over, per line (quantity is
 * the units left, not the units ordered); the other fields are as on
 * `PickupCodeMailData`.
 */
#[TypeScript]
final class PickupReminderMailData extends Data
{
    /**
     * @param  list<array{label: string, quantity: int}>  $openLines
     */
    public function __construct(
        public readonly string $orderNumberShort,
        public readonly ?string $recipientName,
        public readonly string $fulfillmentType,
        public readonly ?string $pickupPointName,
        public readonly ?string $pickupAddress,
        public readonly string $pickupCode,
        public readonly ?int $minimumAge,
        public readonly array $openLines,
        public readonly ?string $eventName,
        public readonly ?string $eventStartsAt,
        public readonly string $orderUrl,
        public readonly string $ordersUrl,
        /** The Content-ID of the embedded QR PNG (`cid:`); null where the mail carries none (a console preview). */
        public readonly ?string $qrContentId = null,
    ) {}
}
