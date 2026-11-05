<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Konventix\Staffing\Models\Team;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One team of an event, for the roster's team filter and the teams page.
 * `shiftCount` counts every shift of the team, drafts and cancelled ones
 * included: it is what stands between the team and its deletion. `crewCount`
 * counts the people in it on the crew list (#661); deleting the team takes
 * their cells with it and nothing else.
 */
#[TypeScript]
final class RosterTeamData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $area,
        public readonly bool $requiresApproval,
        public readonly int $shiftCount,
        public readonly int $crewCount,
    ) {}

    /**
     * A team read through `RosterQuery`, which carries its `shifts_count`.
     */
    public static function fromTeam(Team $team): self
    {
        return new self(
            id: $team->id,
            name: $team->name,
            area: $team->area,
            requiresApproval: $team->requires_approval,
            shiftCount: (int) $team->getAttribute('shifts_count'),
            crewCount: (int) $team->getAttribute('crew_cells_count'),
        );
    }
}
