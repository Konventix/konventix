<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * A whole row of the hall plan for a row ticket (ADR-0090, row tickets
 * design §6.1, D-RES-10): Registration asks at submission whether a
 * completely empty row of the right size is free and takes it inside its own
 * transaction; Resources owns rows and bookings and binds the one
 * implementation. Scalars only across the boundary (ADR-0004) — the
 * `CouponQuote` inversion.
 *
 * `fittingRows()` is a read: how many completely empty rows of the event fit
 * the size range and the categories right now (no member blocked, deleted,
 * booked or in a foreign category, the plan published). Zero means the row
 * ticket is sold out.
 *
 * `holdRow()` runs inside the caller's transaction: it creates the row claim,
 * takes the smallest fitting empty row, all of its places or none, and
 * answers what it took. Null means none is free, or the module is off for the
 * brand — nothing was written. A deadlock or serialisation failure is not
 * caught: it aborted the caller's transaction, and the caller answers "try
 * again" (design §6.3).
 *
 * The default binding (`NoRowSeating`) has no rows: it counts none and takes
 * none, so a row ticket without Resources is sold out — it fails closed.
 */
interface RowSeating
{
    /**
     * @param  list<string>  $resourceTypeIds  the categories every place of the row must be in
     */
    public function fittingRows(string $brandId, string $eventId, array $resourceTypeIds, int $minSeats, int $maxSeats): int;

    public function holdRow(RowHoldRequest $request): ?RowHoldResult;
}
