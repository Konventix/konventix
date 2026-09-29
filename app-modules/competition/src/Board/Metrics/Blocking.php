<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Metrics;

/**
 * Blocking (board design §5.3): over a block's open matches with both sides
 * known, the share whose rosters include a person who is live, or due
 * (`scheduled_at ≤ now`, not finished), in a match of **another**
 * competition; plus how many active entrants have such a person. A person on
 * a roster twice counts once.
 */
final class Blocking
{
    /**
     * @param  list<array{competitionId: string, userIds: list<string>, live: bool, due: bool}>  $openMatches
     * @return array<string, list<string>> user ULID => competitions where they are live or due
     */
    public static function busyIn(array $openMatches): array
    {
        $busy = [];

        foreach ($openMatches as $match) {
            if (! $match['live'] && ! $match['due']) {
                continue;
            }

            foreach (array_unique($match['userIds']) as $userId) {
                $busy[$userId][] = $match['competitionId'];
            }
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $busy);
    }

    /**
     * @param  list<list<string>>  $openMatchRosters
     * @param  list<list<string>>  $activeEntrantRosters
     * @param  array<string, list<string>>  $busyIn
     * @return array{share: float, entrantsElsewhere: int}
     */
    public static function of(string $competitionId, array $openMatchRosters, array $activeEntrantRosters, array $busyIn): array
    {
        $elsewhere = static fn (string $userId): bool => array_diff($busyIn[$userId] ?? [], [$competitionId]) !== [];

        $blocked = 0;

        foreach ($openMatchRosters as $roster) {
            foreach (array_unique($roster) as $userId) {
                if ($elsewhere($userId)) {
                    $blocked++;

                    continue 2;
                }
            }
        }

        $entrants = 0;

        foreach ($activeEntrantRosters as $roster) {
            foreach (array_unique($roster) as $userId) {
                if ($elsewhere($userId)) {
                    $entrants++;

                    continue 2;
                }
            }
        }

        return [
            'share' => $openMatchRosters === [] ? 0.0 : $blocked / count($openMatchRosters),
            'entrantsElsewhere' => $entrants,
        ];
    }
}
