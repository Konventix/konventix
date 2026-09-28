<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * An edit would drop a shift role below the people already on it, or remove
 * a role somebody holds. Releasing them is a deliberate act with its own
 * notification, never a side effect of editing a number.
 */
final class RoleHasAssignments extends RuntimeException
{
    public static function for(string $roleId): self
    {
        return new self(sprintf('Shift role [%s] has people on it; release them before shrinking or removing it.', $roleId));
    }
}
