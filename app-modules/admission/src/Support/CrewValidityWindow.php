<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Carbon\CarbonImmutable;

/**
 * The validity window of a crew badge, derived from its shift (#134).
 *
 * The strict reading is "valid while the shift runs", but a helper arrives
 * before the first minute for set-up and leaves after the last for tear-down,
 * so the window is the shift widened by a fixed grace on both sides. Past the
 * window the badge no longer admits (`EvaluateAdmissionValidity`); revocation
 * on release stays the hard stop and needs no window.
 *
 * Each assignment has its own badge, so a helper with two shifts holds two
 * windows; one that is over never blocks the one still running.
 */
final class CrewValidityWindow
{
    public const int GRACE_MINUTES = 120;

    /**
     * @return array{valid_from: CarbonImmutable, valid_until: CarbonImmutable}
     */
    public static function around(string $startsAt, string $endsAt): array
    {
        return [
            'valid_from' => CarbonImmutable::parse($startsAt)->subMinutes(self::GRACE_MINUTES),
            'valid_until' => CarbonImmutable::parse($endsAt)->addMinutes(self::GRACE_MINUTES),
        ];
    }
}
