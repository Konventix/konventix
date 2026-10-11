<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * An edit names a role id that is not (or no longer) a role of the shift —
 * removed by someone else meanwhile. Treating it as a new role would
 * silently re-create what the other editor deleted.
 */
final class ShiftRoleGone extends RuntimeException
{
    public static function for(string $roleId): self
    {
        return new self(sprintf('Shift role [%s] is not a role of this shift (any more).', $roleId));
    }
}
