<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Konventix\Competition\Data\RosterMemberData;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One entry on the participant list: the team's name as the competition page
 * shows it, whether its roster is still short, and its players when the
 * block lists them, each as `RosterMemberData` — the handle and a profile
 * link, the same shape the competition and team pages carry (ADR-0065). No
 * ULID: the list is for reading, not for addressing.
 */
#[TypeScript]
final class ParticipantTeamData extends Data
{
    /**
     * @param  list<RosterMemberData>  $members  empty when the block lists team names only
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $incomplete,
        #[DataCollectionOf(RosterMemberData::class)]
        public readonly array $members,
    ) {}
}
