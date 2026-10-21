<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One entry on the participant list: the team's name as the competition page
 * shows it, whether its roster is still short, and its players when the
 * block lists them. No ULID: the list is for reading, not for addressing.
 */
#[TypeScript]
final class ParticipantTeamData extends Data
{
    /**
     * @param  list<ParticipantMemberData>  $members  empty when the block lists team names only
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $incomplete,
        #[DataCollectionOf(ParticipantMemberData::class)]
        public readonly array $members,
    ) {}
}
