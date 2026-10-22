<?php

declare(strict_types=1);

namespace Konventix\Platform\Fulfillment;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A paid pickup order as a device sees it at the pickup point (ADR-0087
 * point 6, D-COM-23): the code, the short reference the guest may read out,
 * the lines with what is left of each, whether anything is left at all, the
 * highest age mark among the units still to give out, and the two hints.
 *
 * **The hints never gate: whoever shows the code collects.** `buyerName` is
 * the account that bought (the owner keeps no holder of its own) and
 * `ticketCheckedIn` whether the ticket the order was bound to has been
 * checked in (null: bound to none). The name is personal data on a door
 * screen: the entrance app shows it and stores nothing of it (ADR-0033 as
 * amended 2026-09-30), and the endpoint that returns it is `no-store`.
 */
#[TypeScript]
final class PickupHandoverViewData extends Data
{
    /**
     * @param  list<PickupHandoverLineData>  $lines
     */
    public function __construct(
        public readonly string $pickupCode,
        public readonly string $orderReference,
        public readonly ?string $buyerName,
        public readonly ?bool $ticketCheckedIn,
        public readonly array $lines,
        public readonly bool $open,
        public readonly ?int $minimumAge,
    ) {}
}
