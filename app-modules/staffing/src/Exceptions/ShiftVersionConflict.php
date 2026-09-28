<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * The shift changed since the editor loaded it (design §4.6). Two leads
 * dragging the same shift must not silently overwrite each other; the loser
 * reloads and decides again.
 */
final class ShiftVersionConflict extends RuntimeException
{
    public static function for(string $shiftId, int $expected, int $actual): self
    {
        return new self(sprintf('Shift [%s] is at version %d, the edit was made against version %d.', $shiftId, $actual, $expected));
    }
}
