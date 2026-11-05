<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * A lead tried to take a person out of a team where they still hold a shift:
 * the shift keeps them in the team, so the cell could not stay empty. The
 * lead releases those shifts first.
 */
final class CrewTeamHeldByShifts extends RuntimeException
{
    public static function for(string $userId, string $teamId): self
    {
        return new self(sprintf('User [%s] still holds a shift of team [%s].', $userId, $teamId));
    }
}
