<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Illuminate\Support\Facades\Cache;
use Konventix\GameOps\Data\ServerStatusData;

/**
 * The current status per target, in the cache (#760): lists read it here and
 * never query a server. Key `game-ops:status:<type>:<id>`, the same
 * `<type>:<id>` as `ProbeRound::key()`. An entry expires after
 * `game-ops.status.status_ttl`; a server no longer polled reads as unknown
 * (null), never as a stale "online".
 */
final class ServerStatusStore
{
    public function put(string $key, ServerStatusData $status): void
    {
        Cache::put(self::cacheKey($key), $status->toArray(), (int) config('game-ops.status.status_ttl', 120));
    }

    public function get(string $key): ?ServerStatusData
    {
        return $this->many([$key])[$key];
    }

    /**
     * @param  list<string>  $keys  `<type>:<id>`
     * @return array<string, ServerStatusData|null>
     */
    public function many(array $keys): array
    {
        $found = Cache::many(array_map(self::cacheKey(...), $keys));
        $out = [];

        foreach ($keys as $key) {
            $value = $found[self::cacheKey($key)] ?? null;
            $out[$key] = is_array($value) ? ServerStatusData::from($value) : null;
        }

        return $out;
    }

    public static function cacheKey(string $key): string
    {
        return 'game-ops:status:'.$key;
    }
}
