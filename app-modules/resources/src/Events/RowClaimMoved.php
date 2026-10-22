<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

/**
 * A row ticket's claim moved to another row — the buyer's switch or the
 * organiser's move (ADR-0090 point 6, design §7.3) — or tried to and was
 * refused. `outcome` is one of the constants: `moved` after the commit,
 * every other outcome once the attempt has ended either way (Platform's
 * `AfterSettlement`), so the metric counts a refusal its rollback would
 * otherwise hide.
 *
 * `unpickedAdmissionIds` names the holders who had picked a seat whose
 * position the target row does not have: they are unpicked now and told
 * (`resources.row-seat-unpicked`). Empty for every outcome but `moved`.
 *
 * Internal to Resources — `resource_row_moves_total` and the holders' mail,
 * not part of the cross-module contract. Scalars and ULIDs only (ADR-0004).
 */
final readonly class RowClaimMoved
{
    public const string MOVED = 'moved';

    /** A rule refused the target (not empty, not fitting, after the start, …). */
    public const string REFUSED = 'refused';

    /** The target row was being taken or changed at that instant (`NOWAIT`). */
    public const string BUSY = 'busy';

    /** A single ticket took a place of the target in the same instant. */
    public const string LOST_RACE = 'lost_race';

    /** The quota could not take a larger row (`SeatUnitLedger`). */
    public const string QUOTA_REFUSED = 'quota_refused';

    /** The database aborted every attempt. */
    public const string DEADLOCK = 'deadlock';

    /**
     * @param  list<string>  $unpickedAdmissionIds
     */
    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $registrationId,
        public string $claimId,
        public string $actorType,
        public string $outcome,
        public ?string $fromSeatRowId = null,
        public ?string $toSeatRowId = null,
        public array $unpickedAdmissionIds = [],
    ) {}
}
