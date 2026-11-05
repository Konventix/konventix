<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;

/**
 * One role of a shift as the token API plans with it: what it needs and how
 * many accepted people it has. No names; the roster endpoint is the one that
 * lists people (`StaffedRoleData`).
 */
final class ShiftRoleData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $admissionRole,
        public readonly int $requiredHeadcount,
        public readonly int $filled,
    ) {}

    public static function fromRoster(RosterRoleData $role): self
    {
        $filled = 0;

        foreach ($role->assignments as $assignment) {
            $filled += $assignment->state === 'accepted' ? 1 : 0;
        }

        return new self($role->id, $role->name, $role->admissionRole, $role->requiredHeadcount, $filled);
    }
}
