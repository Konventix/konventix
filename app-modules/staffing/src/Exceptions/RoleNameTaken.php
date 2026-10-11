<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * Two roles of one shift would share a name (`shift_roles_shift_id_name_unique`).
 * The form's `distinct` rule catches the plain case; this is the Action's own
 * answer for the rest, such as names swapped between two stored roles.
 */
final class RoleNameTaken extends RuntimeException
{
    public const CONSTRAINT = 'shift_roles_shift_id_name_unique';

    public static function onShift(string $shiftId): self
    {
        return new self(sprintf('Two roles of shift [%s] cannot share a name.', $shiftId));
    }
}
