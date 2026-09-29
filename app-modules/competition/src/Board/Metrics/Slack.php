<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Metrics;

use Carbon\CarbonImmutable;
use Konventix\Competition\Enums\SlackState;

/**
 * A competition's slack (board design §5.3, D-CMP-35): the deadline minus
 * the last stage's projected end, in whole minutes (rounded down). Ahead with
 * the remaining reserves plus an hour to spare, on track with the reserves,
 * behind while not negative, critical after.
 */
final class Slack
{
    public const int AHEAD_MARGIN = 60;

    /**
     * @return array{minutes: int, state: SlackState}
     */
    public static function of(CarbonImmutable $deadline, CarbonImmutable $projectedEnd, int $remainingReserveMinutes): array
    {
        $minutes = (int) floor(($deadline->getTimestamp() - $projectedEnd->getTimestamp()) / 60);

        $state = match (true) {
            $minutes >= $remainingReserveMinutes + self::AHEAD_MARGIN => SlackState::Ahead,
            $minutes >= $remainingReserveMinutes => SlackState::OnTrack,
            $minutes >= 0 => SlackState::Behind,
            default => SlackState::Critical,
        };

        return ['minutes' => $minutes, 'state' => $state];
    }
}
