<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * What a row ticket's submission asks `RowSeating::holdRow()` for (ADR-0090,
 * design §6.1): the registration the row is held for, the categories and the
 * size range of its row grant, and whether the hold runs on a clock.
 *
 * `clocked` is true where the payment confirms the row soon — an `instant`
 * type without approval waiting for its cart checkout — and the hold then
 * expires after `resources.row_hold_minutes`; false holds the row without a
 * clock until a person releases it (an invoice type). `awaitingApproval`
 * (a type with `approval: required`) holds without a clock too, whatever
 * `clocked` says, and tells Resources that the row waits for an organiser.
 */
final readonly class RowHoldRequest
{
    /**
     * @param  list<string>  $resourceTypeIds
     */
    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $registrationId,
        public ?string $registrantUserId,
        public array $resourceTypeIds,
        public int $minSeats,
        public int $maxSeats,
        public bool $clocked = true,
        public bool $awaitingApproval = false,
    ) {}

    /** Whether the held places carry a deadline the hold sweep sees. */
    public function runsOnClock(): bool
    {
        return $this->clocked && ! $this->awaitingApproval;
    }
}
