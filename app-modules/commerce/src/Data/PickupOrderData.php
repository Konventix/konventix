<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\PickupProgress;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A paid pickup order as the pickup point looks it up (F5c, D-COM-22,
 * D-COM-23) — what the console of F5d and the future `PickupHandover`
 * contract of the entrance app (ADR-0087 point 6) read: the code, the lines
 * with what is left of each, the highest age mark, and the two hints the
 * person at the counter may glance at.
 *
 * **The hints never gate (D-COM-23): whoever shows the code collects.**
 * `buyerName` is the account that bought and, at checkout, held the ticket
 * (`orders.admission_id`) — Commerce keeps no holder of its own, and the
 * ticket is deliberately not locked (ADR-0087 point 2), so it may have changed
 * hands since; the name is a hint, not an identity check. `ticketCheckedIn` is
 * whether that bound ticket has been checked in, from Commerce's projection of
 * Admission's check-ins (ADR-0037); null when the order is bound to no ticket
 * (pickup at the organiser).
 *
 * `open` is whether anything is left to hand over, the question the console's
 * "open pickups" list and the reminder both ask; `progress` (F5d) is the same
 * reading in four steps — paid, prepared, partly handed over, done — which is
 * what the console filters by.
 */
#[TypeScript]
final class PickupOrderData extends Data
{
    /**
     * @param  list<PickupLineData>  $lines
     */
    public function __construct(
        public readonly string $orderId,
        /** The short reference every Commerce mail names, what the guest says at the desk. */
        public readonly string $orderReference,
        public readonly string $pickupCode,
        public readonly FulfillmentType $fulfillmentType,
        public readonly ?string $eventId,
        /** ISO-8601 instant. */
        public readonly ?string $paidAt,
        public readonly ?string $buyerName,
        public readonly ?string $buyerUsername,
        public readonly ?bool $ticketCheckedIn,
        public readonly array $lines,
        public readonly bool $open,
        public readonly PickupProgress $progress,
        /** The highest minimum age among the lines still to hand over, null when none is restricted. */
        public readonly ?int $minimumAge,
    ) {}
}
