<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One team on the public crew section (#130). A null `name` is the crew who are
 * in no team (#661), which an event without teams is made of. `members` carries at most
 * `CrewSection::MEMBERS_PER_TEAM` people; `memberCount` counts every
 * listable member, so the card can say how many more there are.
 */
#[TypeScript]
final class CrewTeamData extends Data
{
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $area,
        public readonly int $memberCount,
        /** @var list<CrewMemberData> */
        public readonly array $members,
    ) {}
}
