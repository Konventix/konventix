<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Konventix\Staffing\Models\CrewTeamMembership;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One cell of the crew matrix (#661): a person in a team and, as free text,
 * what they do there. `function` is null when nobody stated one. `fromShift`
 * says a shift of the team put the person there and nobody has edited the cell.
 */
#[TypeScript]
final class CrewCellData extends Data
{
    public function __construct(
        public readonly string $teamId,
        public readonly ?string $function,
        public readonly bool $fromShift,
    ) {}

    public static function fromCell(CrewTeamMembership $cell): self
    {
        return new self($cell->team_id, $cell->function, $cell->from_shift);
    }
}
