<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Reconciliation;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\StageEstimate;

/**
 * A stage after reconciliation (board design §5.2): the estimate, the
 * projected window, the calibration factor, the last result of the current
 * round and when that round became playable (ruling 16).
 */
final readonly class StageProjection
{
    /**
     * @param  list<ProjectedRound>  $rounds
     */
    public function __construct(
        public StageEstimate $estimate,
        public array $rounds,
        public CarbonImmutable $projectedStartsAt,
        public CarbonImmutable $projectedEndsAt,
        public float $calibration,
        public ?CarbonImmutable $lastResultAt,
        public ?CarbonImmutable $playableSince,
        public bool $done,
    ) {}

    public function currentRound(): ?ProjectedRound
    {
        foreach ($this->rounds as $round) {
            if ($round->current) {
                return $round;
            }
        }

        return null;
    }

    /** "Remaining reserves" (§5.3): the reserve of every unfinished round. */
    public function remainingReserveMinutes(): int
    {
        $reserve = 0;

        foreach ($this->rounds as $round) {
            if (! $round->finished) {
                $reserve += $round->estimate->reserve;
            }
        }

        return $reserve;
    }

    /** `projected_end − planned_end`, in whole minutes (§5.3). */
    public function driftMinutes(): int
    {
        return (int) floor(($this->projectedEndsAt->getTimestamp() - $this->estimate->plannedEndsAt->getTimestamp()) / 60);
    }
}
