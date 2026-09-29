<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Loading;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\PauseWindow;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Models\CompetitionPause;

/** An event's pauses as a `ProgressClock` (board design §4.2, §5.1). */
final class PauseClockLoader
{
    public function forEvent(string $brandId, string $eventId): ProgressClock
    {
        return new ProgressClock(array_values(CompetitionPause::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->orderBy('starts_at')
            ->get()
            ->map(static fn (CompetitionPause $pause): PauseWindow => self::windowOf($pause))
            ->all()));
    }

    public static function windowOf(CompetitionPause $pause): PauseWindow
    {
        return new PauseWindow(
            startsAt: CarbonImmutable::instance($pause->starts_at),
            endsAt: CarbonImmutable::instance($pause->ends_at),
            kind: $pause->kind,
            slowFactor: $pause->slow_factor === null ? null : (float) $pause->slow_factor,
            label: $pause->label,
        );
    }
}
