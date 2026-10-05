<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Reconciliation;

use Carbon\CarbonImmutable;
use Konventix\Competition\Enums\MatchState;

/**
 * One persisted match as the calculators see it (board design §5.2, §5.3).
 * `roundKey` is `RoundShape::keyFor()`; `scoreSum` is the sum of its slot
 * scores; `entrantIds` the known sides, for blocking and the lens.
 * `sessionState` is `competition_match_servers.session_state`, for the blocked count (#423).
 */
final readonly class MatchFact
{
    /**
     * @param  list<string>  $entrantIds
     */
    public function __construct(
        public string $matchId,
        public string $roundKey,
        public MatchState $state,
        public bool $isBye,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $scheduledAt,
        public ?CarbonImmutable $finishedAt,
        public int $scoreSum,
        public array $entrantIds = [],
        public ?string $sessionState = null,
    ) {}

    public function isSettled(): bool
    {
        return in_array($this->state, [MatchState::Finished, MatchState::Cancelled], true);
    }

    public function isOpen(): bool
    {
        return ! $this->isSettled();
    }

    /**
     * Maps played (§5.3): a finished match counts the sum of its slot scores
     * (a forfeit or 1:0 walkover counts one), a live one half its expected
     * maps, anything else none.
     */
    public function mapsPlayed(float $expected): float
    {
        return match ($this->state) {
            MatchState::Finished => (float) max(1, $this->scoreSum),
            MatchState::Live => $expected / 2,
            default => 0.0,
        };
    }
}
