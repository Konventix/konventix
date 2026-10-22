<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\SeatRow;

/**
 * The row a place is in and what it is called, for the booking events
 * (ADR-0090, #615): `ResourceBookingHeld/Confirmed/Released/Standing` carry
 * `seatRowId` and `seatRowLabel` so Admission's ticket can say "Reihe 3,
 * Platz 4" without reading this module's tables (ADR-0004).
 *
 * One indexed read, and only for a place that is in a row. The row is read
 * with its soft-deleted entries: a row dissolved after a booking was made
 * still names the booking's history, and a release of that booking says where
 * the seat was. Runs with or without an ambient brand — the row is found by
 * its id alone.
 */
final class PlaceSeatRow
{
    /**
     * @return array{id: string|null, label: string|null}
     */
    public static function of(BookableResource $place): array
    {
        // A place loaded with a column list may not carry the attribute at
        // all; strict models throw on a missing one, so ask the raw array.
        $rowId = $place->getAttributes()['seat_row_id'] ?? null;

        if (! is_string($rowId) || $rowId === '') {
            return ['id' => null, 'label' => null];
        }

        $label = SeatRow::withoutBrandScope()->withTrashed()->whereKey($rowId)->value('label');

        return ['id' => $rowId, 'label' => is_string($label) ? $label : null];
    }
}
