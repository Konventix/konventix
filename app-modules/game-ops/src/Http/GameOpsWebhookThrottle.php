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
 * back another's MATCH_END. A path segment that is not a ULID counts as one
 * key, and the address as a whole gets a ceiling ten times as high, so a
 * scanner inventing session ids gains nothing over the old per-address cap
 * beyond that factor.
 */
final class GameOpsWebhookThrottle
{
    public const string LIMITER = 'game-ops-webhooks';

    public const int PER_MINUTE = 300;

    /** The TMT2 address-wide ceiling, across all of its sessions. */
    public const int TMT2_ADDRESS_PER_MINUTE = 3000;

    public static function sourceOf(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        return substr($name, (int) strrpos($name, '.') + 1) ?: 'unknown';
    }

    /**
     * @return Limit|list<Limit>
     */
    public function limit(Request $request): Limit|array
    {
        $source = self::sourceOf($request);
        $address = $request->ip() ?? 'unknown';

        if ($source !== 'tmt2') {
            return Limit::perMinute(self::PER_MINUTE)->by($source.'|'.$address);
        }

        return [
            Limit::perMinute(self::PER_MINUTE)->by('tmt2|'.self::sessionOf($request).'|'.$address),
            Limit::perMinute(self::TMT2_ADDRESS_PER_MINUTE)->by('tmt2|'.$address),
        ];
    }

    private static function sessionOf(Request $request): string
    {
        $session = $request->route('session');

        return is_string($session) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $session) === 1
            ? strtolower($session)
            : 'invalid';
    }
}
