<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

/**
 * A row-seat reminder (#614, D-RES-13) was attempted for one person of one row
 * claim — `Actions\RemindRowSeats`, once per claim, person and stage.
 * Module-internal: it exists so the sweep's outcome is counted by
 * `Listeners\Metrics\RecordRowReminderMetrics` and nothing else listens
 * (ADR-0059). Scalars only (ADR-0004), and the person is deliberately not on
 * it: a metric label is a bounded set, never a user.
 *
 * `outcome` is `sent` (handed to Messaging), `refused` (the person has no
 * address to write to; the receipt is kept) or `failed` (the mail threw; the
 * receipt was handed back and the next tick tries again). `stage` is
 * `RowReminderStage`'s value.
 */
final readonly class RowSeatReminderSent
{
    public const string SENT = 'sent';

    public const string REFUSED = 'refused';

    public const string FAILED = 'failed';

    public function __construct(
        public string $brandId,
        public string $claimId,
        public string $stage,
        public string $outcome,
    ) {}
}
