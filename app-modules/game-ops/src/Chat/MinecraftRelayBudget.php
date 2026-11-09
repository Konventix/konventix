<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

use Illuminate\Support\Facades\RateLimiter;

/**
 * How much may be said into one Minecraft server (#760): the CS2 relay's
 * budget, `game-ops.chat.relay_per_2s` per two seconds and
 * `relay_per_minute` per minute, per server. Hit first, compare the count the
 * hit returned: the increment is the only atomic step, so two workers never
 * both read "one left". A line one window refuses hands back what it took
 * from the other.
 */
final class MinecraftRelayBudget
{
    public static function allow(string $serverId): bool
    {
        $short = 'game-ops:mc-chat-relay:2s:'.$serverId;
        $minute = 'game-ops:mc-chat-relay:60s:'.$serverId;

        if (RateLimiter::hit($short, 2) > (int) config('game-ops.chat.relay_per_2s', 1)) {
            RateLimiter::decrement($short, 2);

            return false;
        }

        if (RateLimiter::hit($minute, 60) > (int) config('game-ops.chat.relay_per_minute', 20)) {
            RateLimiter::decrement($minute, 60);
            RateLimiter::decrement($short, 2);

            return false;
        }

        return true;
    }
}
