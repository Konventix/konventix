<?php

declare(strict_types=1);

namespace Konventix\Registration\Seating;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Registration\Actions\AdjustRegistrationSeatUnits;

/**
 * Registration's binding of Platform's `Seating\SeatUnitLedger` (#611,
 * ADR-0090): Resources asks with scalars when a row claim changes size, and
 * this module answers from its own `registrations` and `quotas` tables —
 * the `RegistrantAudience` inversion. The work is an Action
 * (`AdjustRegistrationSeatUnits`), dispatched as the system actor
 * `registration:seat-units`: whoever moved the row was authorized by the
 * caller's own Action, and the quota correction is not a person's act.
 */
final readonly class RegistrationSeatUnitLedger implements SeatUnitLedger
{
    public function __construct(private ActionDispatcher $dispatcher) {}

    public function adjust(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment
    {
        /** @var SeatUnitAdjustment */
        return $this->dispatcher
            ->as(Actor::system('registration:seat-units'))
            ->dispatch(AdjustRegistrationSeatUnits::class, $brandId, $registrationId, $seatUnits, $changeId);
    }
}
