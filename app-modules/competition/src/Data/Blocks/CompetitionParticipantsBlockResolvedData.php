<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `competition/blocks/CompetitionParticipantsBlock`:
 * the entries holding a slot in the competition, which is what its public
 * page lists (a withdrawn or disqualified entry is not there). At most
 * `CompetitionParticipantsBlock::MAX_LISTED` teams are listed; `more` counts
 * the rest and the competition's page has them all.
 */
#[TypeScript]
final class CompetitionParticipantsBlockResolvedData extends Data
{
    /**
     * @param  list<ParticipantTeamData>  $teams
     */
    public function __construct(
        public readonly bool $found,
        public readonly ?string $heading,
        public readonly ?string $competitionName,
        public readonly ?string $competitionUrl,
        public readonly int $teamSize,
        public readonly int $entrants,
        public readonly ?int $maxEntrants,
        public readonly bool $showMembers,
        #[DataCollectionOf(ParticipantTeamData::class)]
        public readonly array $teams,
        public readonly int $more,
    ) {}

    public static function notFound(): self
    {
        return new self(
            found: false,
            heading: null,
            competitionName: null,
            competitionUrl: null,
            teamSize: 1,
            entrants: 0,
            maxEntrants: null,
            showMembers: true,
            teams: [],
            more: 0,
        );
    }
}
