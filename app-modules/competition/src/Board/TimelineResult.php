<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Reconciliation\StageProjection;

/** A competition's projected stages and its planned and projected end (board design §5.2, §8.3). */
final readonly class TimelineResult
{
    /**
     * @param  list<StageProjection>  $stages
     */
    public function __construct(
        public array $stages,
        public ?CarbonImmutable $plannedEndsAt,
        public ?CarbonImmutable $projectedEndsAt,
    ) {}
}
