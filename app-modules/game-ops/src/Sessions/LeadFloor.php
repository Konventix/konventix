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
 * and the session page cannot disagree.
 */
final class LeadFloor
{
    public static function cutoff(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subMinutes(max(0, (int) config('game-ops.lead_floor_minutes', 60)));
    }

    public static function passed(MatchSession $session, ?CarbonImmutable $now = null): bool
    {
        return $session->state === MatchSessionState::Waiting
            && $session->scheduled_at->lessThan(self::cutoff($now ?? CarbonImmutable::now()));
    }
}
