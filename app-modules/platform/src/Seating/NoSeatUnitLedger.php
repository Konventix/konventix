<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * The default binding: every adjustment is refused (ADR-0090). Fails
 * closed — a row move that cannot correct the quota must not happen, so the
 * caller rolls back. Registration binds the real ledger.
 */
final class NoSeatUnitLedger implements SeatUnitLedger
{
    public function adjust(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment
    {
        return SeatUnitAdjustment::refused(SeatUnitAdjustment::REFUSED_UNAVAILABLE);
    }
}
