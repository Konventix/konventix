<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\People;

use Konventix\Competition\Data\BoardPersonData;
use Konventix\Competition\Data\BoardPersonMatchData;
use Konventix\Competition\Enums\MatchState;

/**
 * The participant lens (board design §5.3): per person, their open matches
 * across the event's competitions with the other side named, the live one,
 * the next one (earliest `scheduled_at`, then round), `load` = matches
 * playable now, `blocks` = distinct stages waiting on them. Sorted by load,
 * then blocks. Only people with an open match are listed (ruling 18). Pure;
 * names come from `ParticipantProfile` through the caller.
 */
final class PersonLens
{
    /**
     * @param  list<array{match: BoardPersonMatchData, sides: list<string>}>  $openMatches
     * @param  array<string, list<string>>  $rosterOf  entrant ULID => user ULIDs
     * @param  array<string, string>  $names  user ULID => display name
     * @param  array<string, string>  $teamOf  entrant ULID => team name
     * @return list<BoardPersonData>
     */
    public static function of(array $openMatches, array $rosterOf, array $names, array $teamOf): array
    {
        $byPerson = [];

        foreach ($openMatches as ['match' => $match, 'sides' => $sides]) {
            foreach ($sides as $index => $entrantId) {
                $opponent = $sides[1 - $index] ?? null;

                foreach (array_unique($rosterOf[$entrantId] ?? []) as $userId) {
                    $byPerson[$userId][$match->matchId] = $match->withOpponent($opponent === null ? '—' : ($teamOf[$opponent] ?? '—'));
                }
            }
        }

        $people = [];

        foreach ($byPerson as $userId => $matches) {
            $matches = array_values($matches);
            usort($matches, static fn (BoardPersonMatchData $a, BoardPersonMatchData $b): int => [$a->scheduledAt ?? '9999', $a->round] <=> [$b->scheduledAt ?? '9999', $b->round]);

            $live = null;

            foreach ($matches as $match) {
                if ($match->state === MatchState::Live) {
                    $live = $match;

                    break;
                }
            }

            $people[] = new BoardPersonData(
                userId: (string) $userId,
                name: $names[$userId] ?? '—',
                load: count(array_filter($matches, static fn (BoardPersonMatchData $match): bool => $match->playable)),
                blocks: count(array_unique(array_map(static fn (BoardPersonMatchData $match): string => $match->stageId, $matches))),
                liveMatch: $live,
                nextUp: $matches[0],
                openMatches: $matches,
            );
        }

        usort($people, static fn (BoardPersonData $a, BoardPersonData $b): int => [$b->load, $b->blocks, $a->name] <=> [$a->load, $a->blocks, $b->name]);

        return $people;
    }
}
