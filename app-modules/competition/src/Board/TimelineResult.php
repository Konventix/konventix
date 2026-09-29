<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Reconciliation\StageProjection;

/**
 * A competition's projected stages and its planned and projected end (board
 * design §5.2, §8.3).
 *
 * `anchoredAtNow` is true when neither the competition nor its event
 * supplies a start, so the whole timeline is anchored to the instant it was
 * computed at rather than to anything real: the board is right to render
 * that projection, but nobody should be told it as an end that means
 * anything, since it moves every time this runs (final review, I3).
 */
final readonly class TimelineResult
{
    /**
     * @param  list<StageProjection>  $stages
     */
    public function __construct(
        public array $stages,
        public ?CarbonImmutable $plannedEndsAt,
        public ?CarbonImmutable $projectedEndsAt,
        public bool $anchoredAtNow = false,
    ) {}
}
