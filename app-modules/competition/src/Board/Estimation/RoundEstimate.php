<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Carbon\CarbonImmutable;

/**
 * One planned round (board design §5.1). The whisker triple #117 asked for
 * is derived: low = `playMinutes`, box = `turnaround`, high = `span()`.
 */
final readonly class RoundEstimate
{
    public function __construct(
        public RoundShape $shape,
        public float $expectedMaps,
        public int $playMinutes,
        public int $turnaround,
        public int $reserve,
        public bool $overridden,
        public CarbonImmutable $plannedStartsAt,
        public CarbonImmutable $plannedEndsAt,
    ) {}

    public function mapsExpected(): float
    {
        return $this->shape->matchCount * $this->expectedMaps;
    }

    public function span(): int
    {
        return $this->turnaround + $this->reserve;
    }
}
