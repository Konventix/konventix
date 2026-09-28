<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * The shift's window is unreadable, empty, or lies outside the event's span
 * (with a day of slack either side for build-up and teardown).
 */
final class ShiftOutsideEventSpan extends RuntimeException
{
    public static function for(string $eventId): self
    {
        return new self(sprintf('The shift window is empty or lies outside the span of event [%s].', $eventId));
    }
}
