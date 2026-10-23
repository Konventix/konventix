<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * The default binding (D-EVT-16): no event has a known capacity, so a surface
 * that asks draws nothing. Registration binds the real answer in its own
 * provider.
 */
final class NoEventCapacity implements EventCapacity
{
    public function forEvent(string $brandId, string $eventId): ?EventCapacityFigures
    {
        return null;
    }
}
