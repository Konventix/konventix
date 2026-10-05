<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Carbon\CarbonImmutable;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\MatchSession;

/**
 * The lead tick's lower bound (#424, `game-ops.lead_floor_minutes`): a
 * `waiting` session whose `scheduled_at` is further in the past than the
 * floor is not leased automatically. It stays `waiting` and the desk starts
 * it by hand if the match is still on. One place for the cutoff, so the tick
 * and the session page cannot disagree. A floor of `0` (or less) means no
 * floor: there is no cutoff and every due session is leased, as before #424.
 */
final class LeadFloor
{
    public static function cutoff(CarbonImmutable $now): ?CarbonImmutable
    {
        $minutes = (int) config('game-ops.lead_floor_minutes', 60);

        return $minutes > 0 ? $now->subMinutes($minutes) : null;
    }

    public static function passed(MatchSession $session, ?CarbonImmutable $now = null): bool
    {
        $cutoff = self::cutoff($now ?? CarbonImmutable::now());

        return $cutoff !== null
            && $session->state === MatchSessionState::Waiting
            && $session->scheduled_at->lessThan($cutoff);
    }
}
