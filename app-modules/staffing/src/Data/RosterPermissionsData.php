<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the viewer may do on the roster board, one flag per Staffing
 * capability beyond `view-roster` (which reading the board already took).
 */
#[TypeScript]
final class RosterPermissionsData extends Data
{
    public function __construct(
        public readonly bool $manageTeams,
        public readonly bool $manageShifts,
        public readonly bool $manageShiftRoles,
        public readonly bool $manageAssignments,
        public readonly bool $claimOwnShifts,
    ) {}
}
