<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Konventix\Staffing\Models\Team;

/**
 * Renames a team, re-tags its area, or switches its approval mode. Switching
 * `requires_approval` affects only future claims: existing assignments keep
 * the state they were given.
 */
final class UpdateTeam
{
    public function handle(Team $team, string $name, ?string $area, bool $requiresApproval): Team
    {
        $team->fill([
            'name' => $name,
            'area' => $area,
            'requires_approval' => $requiresApproval,
        ])->save();

        return $team;
    }
}
