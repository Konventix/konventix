<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Carbon\CarbonImmutable;

/** A stage's planned window and rounds (board design §5.1). */
final readonly class StageEstimate
{
    /**
     * @param  list<RoundEstimate>  $rounds
     */
    public function __construct(
        public string $stageId,
        public array $rounds,
        public CarbonImmutable $plannedStartsAt,
        public CarbonImmutable $plannedEndsAt,
        public bool $isLeaderboard,
        public int $entrantCount,
    ) {}

    public function mapsExpected(): float
    {
        return (float) array_sum(array_map(static fn (RoundEstimate $round): float => $round->mapsExpected(), $this->rounds));
    }

    /**
     * @return array<int, list<RoundEstimate>> wave => its rounds, ascending
     */
    public function waves(): array
    {
        $waves = [];

        foreach ($this->rounds as $round) {
            $waves[$round->shape->wave][] = $round;
        }

        ksort($waves);

        return $waves;
    }
}
