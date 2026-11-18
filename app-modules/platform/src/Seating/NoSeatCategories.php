<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * The default binding: no categories (#803). Fails closed: the crew list
 * offers no seat until Resources binds the real contract.
 */
final class NoSeatCategories implements SeatCategories
{
    public function forEvent(string $brandId, string $eventId): array
    {
        return [];
    }
}
