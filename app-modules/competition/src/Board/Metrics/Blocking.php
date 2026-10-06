<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Metrics;

use Konventix\Competition\Models\MatchServer;

/**
 * Blocking (board design §5.3): over a block's open matches with both sides
 * known, the share whose rosters include a person who is live, or due
 * (`scheduled_at ≤ now`, not finished), in a match of **another**
 * competition; plus how many active entrants have such a person. A person on
 * a roster twice counts once. A match whose game-server session failed or is
 * unhealthy counts as blocked too (§8.4 point 3, #423).
 */
final class Blocking
{
    /**
     * Whether a match's session state keeps it from being played (§8.4
     * point 3, #423): GameOps' failure reasons and `unhealthy`.
     */
    public static function sessionFailed(?string $sessionState): bool
    {
        return MatchServer::isFailureState($sessionState);
    }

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
     * @param  list<bool>  $sessionFailed  per open match, aligned with `$openMatchRosters`: its game-server session failed (#423)
     * @return array{share: float, entrantsElsewhere: int}
     */
    public static function of(string $competitionId, array $openMatchRosters, array $activeEntrantRosters, array $busyIn, array $sessionFailed = []): array
    {
        $elsewhere = static fn (string $userId): bool => array_diff($busyIn[$userId] ?? [], [$competitionId]) !== [];

        $blocked = 0;

        foreach ($openMatchRosters as $index => $roster) {
            if (($sessionFailed[$index] ?? false) === true) {
                $blocked++;

                continue;
            }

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
