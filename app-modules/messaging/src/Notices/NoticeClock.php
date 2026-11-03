<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Konventix\Messaging\Contracts\QuietHours;
use LogicException;

/**
 * When a stage is due (D-ESC-03/04, carried over from Support's
 * `EscalationClock` for every notice chain, D-NTF-01), as a pure function so
 * the DST and multi-day cases can be tested without a database.
 *
 * Elapsed time is always real elapsed time (seconds on the UTC timeline);
 * only the 22:00 and 08:00 boundaries are wall-clock, resolved in the given
 * zone. That is what keeps the 25-hour day of the autumn change honest: the
 * repeated hour counts, and the boundaries still sit at 22:00 and 08:00.
 *
 * The result is never inside the night: an instant that would land exactly
 * on 22:00 is already night and moves to 08:00.
 */
final class NoticeClock
{
    /**
     * A week of delay with the pause takes about 25 steps (a night skip and a
     * day per calendar day, plus the start); the cap only guards a bug (#483).
     */
    private const int MAX_STEPS = 64;

    public static function dueAt(CarbonImmutable $from, int $minutes, bool $pauseAtNight, string $timezone): CarbonImmutable
    {
        if ($minutes < 0) {
            throw new InvalidArgumentException('A stage delay cannot be negative.');
        }

        $cursor = $from->utc();
        $remaining = $minutes * 60;

        if (! $pauseAtNight) {
            return $cursor->addSeconds($remaining);
        }

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $local = $cursor->setTimezone($timezone);

            if ($local->hour >= QuietHours::START_HOUR || $local->hour < QuietHours::END_HOUR) {
                $morning = $local->hour >= QuietHours::START_HOUR ? $local->addDay() : $local;
                $cursor = $morning->setTime(QuietHours::END_HOUR, 0)->utc();

                continue;
            }

            $nightStart = $local->setTime(QuietHours::START_HOUR, 0)->utc();
            $available = $nightStart->getTimestamp() - $cursor->getTimestamp();

            if ($remaining < $available) {
                return $cursor->addSeconds($remaining);
            }

            $remaining -= $available;
            $cursor = $nightStart;
        }

        throw new LogicException('The notice clock did not converge.');
    }
}
