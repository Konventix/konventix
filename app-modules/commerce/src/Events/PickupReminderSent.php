<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * The day-before pickup reminder (F5c, D-COM-32) was attempted for an order —
 * `RemindPickupOrders`, once per order. Module-internal: it exists so the
 * sweep's outcome is counted by `Listeners\Metrics\RecordPickupReminderMetrics`
 * and nothing else listens (ADR-0059). Scalars only (ADR-0004).
 *
 * `outcome` is `sent` (handed to Messaging), `refused` (the guest has no
 * address to write to; the day is kept) or `failed` (the mail threw; the day
 * was given back and the next tick tries again).
 */
final readonly class PickupReminderSent
{
    public const string SENT = 'sent';

    public const string REFUSED = 'refused';

    public const string FAILED = 'failed';

    public function __construct(
        public string $orderId,
        public string $brandId,
        public string $outcome,
    ) {}
}
