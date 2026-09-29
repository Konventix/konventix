<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Metrics;

use Carbon\CarbonImmutable;

/**
 * The thin phase bands at the start of a row (board design §5.3): signup
 * open, signup closed until the first stage starts, and the check-in window
 * before `starts_at`. A band without both ends is not drawn.
 */
final class Phases
{
    /**
     * @return list<array{kind: string, startsAt: CarbonImmutable, endsAt: CarbonImmutable}>
     */
    public static function of(
        ?CarbonImmutable $signupOpensAt,
        ?CarbonImmutable $signupClosesAt,
        ?CarbonImmutable $firstStageStart,
        ?CarbonImmutable $startsAt,
        int $checkInMinutesBefore,
        bool $checkIn,
    ): array {
        $phases = [];

        if ($signupOpensAt !== null && $signupClosesAt !== null && $signupClosesAt > $signupOpensAt) {
            $phases[] = ['kind' => 'signup_open', 'startsAt' => $signupOpensAt, 'endsAt' => $signupClosesAt];
        }

        if ($signupClosesAt !== null && $firstStageStart !== null && $firstStageStart > $signupClosesAt) {
            $phases[] = ['kind' => 'signup_closed', 'startsAt' => $signupClosesAt, 'endsAt' => $firstStageStart];
        }

        if ($checkIn && $startsAt !== null && $checkInMinutesBefore > 0) {
            $phases[] = ['kind' => 'check_in', 'startsAt' => $startsAt->subMinutes($checkInMinutesBefore), 'endsAt' => $startsAt];
        }

        return $phases;
    }
}
