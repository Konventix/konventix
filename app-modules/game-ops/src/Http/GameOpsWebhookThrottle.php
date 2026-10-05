<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;

/**
 * The webhook throttle (spec §8): 300 a minute per source and address, a
 * ceiling on abuse that real traffic never meets. Spawnpoint sends one
 * event per lease phase, TMT2 a few per round. The source is the last
 * segment of the route name (`api.game-ops.webhooks.spawnpoint`), the
 * Commerce `WebhookThrottle` convention, so the TMT2 route (Task 22)
 * needs no change here. A refusal answers the framework's 429 with
 * `Retry-After`, which both senders retry.
 */
final class GameOpsWebhookThrottle
{
    public const string LIMITER = 'game-ops-webhooks';

    public const int PER_MINUTE = 300;

    public static function sourceOf(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        return substr($name, (int) strrpos($name, '.') + 1) ?: 'unknown';
    }

    public function limit(Request $request): Limit
    {
        return Limit::perMinute(self::PER_MINUTE)
            ->by(self::sourceOf($request).'|'.($request->ip() ?? 'unknown'));
    }
}
