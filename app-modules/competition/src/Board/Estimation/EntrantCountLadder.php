<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

/**
 * How many entrants a stage is estimated for (board design §5.1), in order:
 * the drawn field when the stage is drawn (the truth); the organizer's
 * override; for a later stage the previous stage's `advance_count`; for the
 * first stage the ready entrants once signup is closed, else `max_entrants`,
 * else the registered count, else eight.
 */
final class EntrantCountLadder
{
    public const int FALLBACK = 8;

    public static function resolve(
        ?int $drawn,
        ?int $override,
        bool $isFirstStage,
        bool $signupClosed,
        int $ready,
        ?int $maxEntrants,
        int $registered,
        ?int $previousAdvanceCount,
    ): int {
        if ($drawn !== null) {
            return $drawn;
        }

        if ($override !== null) {
            return $override;
        }

        if (! $isFirstStage) {
            return $previousAdvanceCount ?? self::FALLBACK;
        }

        if ($signupClosed) {
            return $ready;
        }

        if ($maxEntrants !== null) {
            return $maxEntrants;
        }

        return $registered > 0 ? $registered : self::FALLBACK;
    }
}
