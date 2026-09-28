<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * A team with shifts cannot be deleted: its shifts, roles and assignments
 * would go with it, and a roster people signed up to is not something a
 * delete button should erase.
 */
final class TeamHasShifts extends RuntimeException
{
    public static function for(string $teamId): self
    {
        return new self(sprintf('Team [%s] still has shifts; move or delete them first.', $teamId));
    }
}
