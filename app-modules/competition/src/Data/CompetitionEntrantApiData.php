<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One entry of a competition as the token API answers it (#687): the console's
 * roster page without its invite code (a code lets anybody join the team, so it
 * stays on the console), without the interested list and without the roster
 * editor's person search. A solo contest is a team of one. `missing` is how
 * many seats an incomplete team still has.
 */
final class CompetitionEntrantApiData extends Data
{
    /**
     * @param  array<int, CompetitionEntrantMemberApiData>  $members
     */
    public function __construct(
        public readonly string $id,
        public readonly string $state,
        public readonly ?string $withdrawalReason,
        public readonly string $teamId,
        public readonly string $teamName,
        public readonly int $missing,
        /** @var array<int, CompetitionEntrantMemberApiData> */
        #[DataCollectionOf(CompetitionEntrantMemberApiData::class)]
        public readonly array $members,
    ) {}

    /**
     * @param  array<string, mixed>  $row  one entry of `EntrantsPageReader::props()['entrants']`
     */
    public static function ofRow(array $row): self
    {
        return new self(
            id: $row['id'],
            state: $row['state'],
            withdrawalReason: $row['withdrawalReason'],
            teamId: $row['teamId'],
            teamName: $row['teamName'],
            missing: $row['missing'],
            members: array_map(
                static fn (array $member): CompetitionEntrantMemberApiData => new CompetitionEntrantMemberApiData($member['userId'], $member['displayName']),
                $row['members'],
            ),
        );
    }
}
