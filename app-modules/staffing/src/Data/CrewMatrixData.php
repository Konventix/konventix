<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The crew list of one event as a matrix (#661): its teams as the columns and
 * its crew as the rows, a cell holding the function. A person is on the list
 * once, however they got there; the console and the token API answer the same
 * thing.
 */
#[TypeScript]
final class CrewMatrixData extends Data
{
    public function __construct(
        /** @var list<RosterTeamData> */
        public readonly array $teams,
        /** @var list<CrewRowData> */
        public readonly array $members,
    ) {}
}
