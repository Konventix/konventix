<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

/**
 * What became of a row ticket's row (ADR-0090, design §12): `held` at
 * checkout, `confirmed` by the payment or the deferral, `retaken` when a
 * confirmation took a row again after the hold had run out, `none_free` when
 * no fitting empty row was left, `lost_race` when a single ticket took a
 * place of a candidate row in the same instant, `deadlock` when the database
 * aborted the attempt, and `expired` when the sweep gave a row back.
 *
 * Internal to Resources — an observability signal for
 * `resource_row_holds_total`, not part of the cross-module contract.
 * `held`, `confirmed`, `retaken` and `expired` are dispatched after the
 * commit; `none_free`, `lost_race` and `deadlock` happen in transactions the
 * caller rolls back as often as it commits them, so they are dispatched once
 * the outermost transaction has ended either way (Platform's `AfterSettlement`).
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class RowHoldRecorded
{
    public const string HELD = 'held';

    public const string CONFIRMED = 'confirmed';

    public const string RETAKEN = 'retaken';

    public const string NONE_FREE = 'none_free';

    public const string LOST_RACE = 'lost_race';

    public const string DEADLOCK = 'deadlock';

    public const string EXPIRED = 'expired';

    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $registrationId,
        public string $outcome,
        public ?string $claimId = null,
        public ?string $seatRowId = null,
    ) {}
}
