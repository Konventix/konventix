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
 * Commerce `WebhookThrottle` convention. A refusal answers the framework's
 * 429 with `Retry-After`, which both senders retry.
 *
 * TMT2 is one sender for every match of the event, so its 300 a minute are
 * per session and address (final review M3): one match's burst never holds
 * back another's MATCH_END. There is deliberately no address-wide ceiling on
 * top: TMT2 posts every match's events from one pod address, and a busy event
 * day must not drop a MATCH_END again. A path segment that is not a ULID
 * counts as one key; a scanner inventing session ids is cheap to answer (404
 * before any work, the token checked before any state).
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
        $source = self::sourceOf($request);
        $address = $request->ip() ?? 'unknown';
        $key = match ($source) {
            'tmt2' => 'tmt2|'.self::sessionOf($request).'|'.$address,
            // One plugin per server: its own bucket, like a TMT2 session.
            'minecraft', 'cs2-log' => $source.'|'.self::ulidOf($request, 'server').'|'.$address,
            default => $source.'|'.$address,
        };

        return Limit::perMinute(self::PER_MINUTE)->by($key);
    }

    private static function sessionOf(Request $request): string
    {
        return self::ulidOf($request, 'session');
    }

    private static function ulidOf(Request $request, string $parameter): string
    {
        $value = $request->route($parameter);

        return is_string($value) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $value) === 1
            ? strtolower($value)
            : 'invalid';
    }
}
