<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Staffing's contribution to the event landing page (#130): the event's
 * teams with the crew members who allow being listed. There is no empty
 * form — with nobody to show, `CrewSection::forEvent()` answers null and
 * the section does not render.
 */
#[TypeScript]
final class CrewSectionData extends Data
{
    public function __construct(
        /** @var list<CrewTeamData> */
        public readonly array $teams,
    ) {}
}
