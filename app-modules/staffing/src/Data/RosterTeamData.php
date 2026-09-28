<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One team of an event, for the roster's team filter and the teams page.
 * `shiftCount` counts every shift of the team, drafts and cancelled ones
 * included: it is what stands between the team and its deletion.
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
    ) {}
}
