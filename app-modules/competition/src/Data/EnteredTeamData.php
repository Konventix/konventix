<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\EntrantState;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An entered team and its roster on the competition page (design §10). A
 * member is a handle (`RosterMemberData`, ADR-0065), read from
 * `ParticipantProfile`, never from Identity.
 */
#[TypeScript]
final class EnteredTeamData extends Data
{
    /**
     * @param  array<int, RosterMemberData>  $members  oldest member first
     */
    public function __construct(
        public readonly string $teamId,
        public readonly string $name,
        public readonly EntrantState $state,

        /** @var array<int, RosterMemberData> */
        #[DataCollectionOf(RosterMemberData::class)]
        public readonly array $members,
    ) {}
}
