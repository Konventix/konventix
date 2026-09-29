<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Konventix\Competition\Enums\StageFormat;

/**
 * Turnaround and reserve per round, in minutes, before an organizer has
 * said otherwise (board design §4.5): the predecessor's round durations
 * re-read as turnaround — from "the round can be played" to "its last
 * result is in", waiting and wandering included. Brand-independent starting
 * points; never learned and never written back into a discipline (ADR-0062).
 *
 * Elimination rounds are sized by their distance from their own bracket's
 * final (0 = the final); double elimination's losers' rounds use the same
 * table by their own distance. Everything else is flat.
 */
final class TurnaroundDefaults
{
    /** A leaderboard stage has no rounds; this is its default duration. */
    public const int LEADERBOARD_MINUTES = 120;

    /**
     * @return array{turnaround: int, reserve: int}
     */
    public static function flatFor(StageFormat $format): array
    {
        return match ($format) {
            StageFormat::Swiss => ['turnaround' => 50, 'reserve' => 10],
            default => ['turnaround' => 45, 'reserve' => 10],
        };
    }

    /**
     * @return array{turnaround: int, reserve: int}
     */
    public static function forPosition(StageFormat $format, int $distanceFromFinal): array
    {
        if (! in_array($format, [StageFormat::SingleElimination, StageFormat::DoubleElimination], true)) {
            return self::flatFor($format);
        }

        return match (true) {
            $distanceFromFinal <= 0 => ['turnaround' => 75, 'reserve' => 20],
            $distanceFromFinal === 1 => ['turnaround' => 65, 'reserve' => 15],
            $distanceFromFinal === 2 => ['turnaround' => 55, 'reserve' => 10],
            default => ['turnaround' => 45, 'reserve' => 10],
        };
    }
}
