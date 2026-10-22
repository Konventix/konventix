<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * How many quota units a registration holds, moved to a new seat count
 * (ADR-0090, row tickets design §5.3, D-REG-28): a row ticket consumes its
 * row's seats on every quota of its type, so a row switch, an organiser's
 * move or a row re-taken at confirmation with another size changes what the
 * registration holds. Resources knows the new size, Registration owns the
 * quotas; Platform owns the contract, Registration binds the one
 * implementation, and Resources crosses the boundary with scalars
 * (ADR-0004) — the `CouponQuote` inversion the other way round.
 *
 * `adjust()` runs inside the caller's transaction: it sets the
 * registration's units to `$seatUnits` and consumes or releases the
 * difference on every quota of its type. A growth some quota cannot take
 * comes back as `ok: false` with nothing written, so the caller rolls its own
 * work back. The same `$changeId` applied twice acts once — the second call
 * answers what the first did (`replayed: true`). A release is announced as
 * `QuotaReleased`, like every other release.
 *
 * The default binding (`NoSeatUnitLedger`) refuses: without Registration
 * nobody can say what a seat costs a quota, and a move that cannot correct
 * the ledger must not happen.
 */
interface SeatUnitLedger
{
    /**
     * @param  int  $seatUnits  the registration's new seat count, at least one
     * @param  string  $changeId  a ULID naming the change (a move, a re-take), the idempotency key
     */
    public function adjust(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment;
}
