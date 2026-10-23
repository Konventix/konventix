<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * The default binding: no rows (ADR-0090). Counts none and takes none, so a
 * row ticket is sold out until Resources binds the real contract — fails
 * closed, a row ticket is never sold without a row.
 */
final class NoRowSeating implements RowSeating
{
    public function fittingRows(string $brandId, string $eventId, array $resourceTypeIds, int $minSeats, int $maxSeats): int
    {
        return 0;
    }

    public function holdRow(RowHoldRequest $request): ?RowHoldResult
    {
        return null;
    }
}
