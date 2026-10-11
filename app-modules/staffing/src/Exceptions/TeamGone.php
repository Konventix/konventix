<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * A shift is moved into a team that is not (or no longer) a team of its
 * event — deleted by someone else meanwhile. Reported as a clean validation
 * error instead of the foreign-key failure it would end in.
 */
final class TeamGone extends RuntimeException
{
    public static function for(string $teamId): self
    {
        return new self(sprintf('Team [%s] is not a team of this event (any more).', $teamId));
    }
}
