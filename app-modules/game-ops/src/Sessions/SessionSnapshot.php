<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Carbon\CarbonImmutable;
use Konventix\Competition\Events\MatchScheduled;

/**
 * What one `MatchScheduled` told GameOps (spec §6.1), in the shape the
 * session stores. GameOps may never ask Competition later (ADR-0004), so the
 * sides travel with their names and rosters, in slot order.
 */
final readonly class SessionSnapshot
{
    /**
     * @param  list<string>  $mapPool
     * @param  list<array{entrant_id: string, name: string, member_user_ids: list<string>}>  $sides
     */
    public function __construct(
        public string $competitionMatchId,
        public string $competitionId,
        public string $eventId,
        public string $brandId,
        public string $gameId,
        public string $gameMode,
        public CarbonImmutable $scheduledAt,
        public int $bestOf,
        public array $mapPool,
        public array $sides,
    ) {}

    /**
     * Null for a match that is not a video game with a mode: nothing to
     * provision (ADR-0024).
     */
    public static function ofMatchScheduled(MatchScheduled $event): ?self
    {
        if ($event->gameId === null || $event->gameMode === null) {
            return null;
        }

        $sides = [];

        foreach ($event->entrantIds as $entrantId) {
            $sides[] = [
                'entrant_id' => $entrantId,
                'name' => $event->entrantNames[$entrantId] ?? $entrantId,
                'member_user_ids' => self::list($event->memberUserIds[$entrantId] ?? []),
            ];
        }

        return new self(
            competitionMatchId: $event->matchId,
            competitionId: $event->competitionId,
            eventId: $event->eventId,
            brandId: $event->brandId,
            gameId: $event->gameId,
            gameMode: $event->gameMode,
            scheduledAt: CarbonImmutable::parse($event->scheduledAt),
            bestOf: max(1, $event->bestOf),
            mapPool: self::list($event->mapPool),
            sides: $sides,
        );
    }

    /**
     * Why this snapshot can never become a TMT2 match, or null. Checked at
     * announce time so the desk sees it hours ahead, not at match time.
     */
    public function mapPoolProblem(): ?string
    {
        return self::mapPoolProblemFor($this->mapPool, $this->bestOf);
    }

    /**
     * The same rule for a stored session: a provisioning session can take a
     * re-announced pool that no longer carries its best-of, so `ConfigureMatch`
     * asks again before it calls the handler.
     *
     * @param  list<string>  $mapPool
     */
    public static function mapPoolProblemFor(array $mapPool, int $bestOf): ?string
    {
        if ($mapPool === []) {
            return 'The discipline has no map pool.';
        }

        if (count($mapPool) < $bestOf) {
            return sprintf('The map pool has %d maps, fewer than best of %d needs.', count($mapPool), $bestOf);
        }

        return null;
    }

    /**
     * Why this snapshot can never become a TMT2 match, the other half
     * (#424): GameOps configures exactly two sides. Checked at announce time
     * beside the map pool, so the desk sees it hours ahead and a server is
     * never leased for a match that cannot be set up.
     */
    public function sidesProblem(): ?string
    {
        return self::sidesProblemFor($this->sides);
    }

    /**
     * The same rule for a stored session: a re-announcement can change the
     * sides of a provisioning session, so `ConfigureMatch` asks again before
     * it calls the handler.
     *
     * @param  array<array-key, mixed>  $sides
     */
    public static function sidesProblemFor(array $sides): ?string
    {
        return count($sides) === 2
            ? null
            : sprintf('A match needs exactly two sides; this one has %d.', count($sides));
    }

    /**
     * Always a JSON list when stored, whatever keys the event's array carries.
     *
     * @param  array<int|string, string>  $values
     * @return list<string>
     */
    private static function list(array $values): array
    {
        return array_values($values);
    }
}
