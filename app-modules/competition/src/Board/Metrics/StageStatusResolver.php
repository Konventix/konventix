<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Metrics;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Reconciliation\MatchFact;
use Konventix\Competition\Board\Reconciliation\StageProjection;
use Konventix\Competition\Enums\BlockStatus;
use Konventix\Competition\Enums\MatchState;

/**
 * A block's status (board design §5.3). Stalled: open matches exist, no
 * pause is active, and more than 1.5 × the current round's turnaround has
 * passed since its last result — or since it became playable when it has
 * none (ruling 16).
 */
final class StageStatusResolver
{
    public const float STALL_FACTOR = 1.5;

    /**
     * @param  list<MatchFact>  $facts
     */
    public static function of(StageProjection $projection, array $facts, bool $pauseActive, CarbonImmutable $now): BlockStatus
    {
        if ($projection->done) {
            return BlockStatus::Done;
        }

        $real = array_values(array_filter($facts, static fn (MatchFact $fact): bool => ! $fact->isBye));
        $open = false;
        $begun = false;

        foreach ($real as $fact) {
            $open = $open || $fact->isOpen();
            $begun = $begun
                || in_array($fact->state, [MatchState::Live, MatchState::Finished], true)
                || ($fact->scheduledAt !== null && $fact->scheduledAt <= $now);
        }

        if (! $begun) {
            return BlockStatus::NotStarted;
        }

        $turnaround = $projection->currentRound()?->estimate->turnaround ?? 0;
        $reference = $projection->lastResultAt ?? $projection->playableSince;

        if ($open && ! $pauseActive && $reference !== null && $turnaround > 0
            && ($now->getTimestamp() - $reference->getTimestamp()) > self::STALL_FACTOR * $turnaround * 60) {
            return BlockStatus::Stalled;
        }

        return BlockStatus::Running;
    }
}
