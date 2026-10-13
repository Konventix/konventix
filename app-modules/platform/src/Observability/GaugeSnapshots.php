<?php

declare(strict_types=1);

namespace Konventix\Platform\Observability;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Domain gauges are computed by `metrics:snapshot` and only read at scrape
 * time (spec 0.24.2 E22): a scrape runs no domain query. One group per
 * module, stored on the persistent cache store under its own key with a
 * three-minute TTL. A group that never ran contributes no rows. An expired
 * snapshot does NOT make the rows disappear from `/metrics`: the Redis
 * registry the scrape writes into keeps the last values it was given, so they
 * freeze at the last good reading while the reader returns nothing. The
 * detector for a stalled `metrics:snapshot` is the scheduler heartbeat
 * (`konventix_schedule_last_heartbeat_timestamp_seconds`, alert
 * `KonventixScheduleStale`), not an absent series. Holds only boot-time
 * registrations, so a singleton is safe under Octane.
 */
final class GaugeSnapshots
{
    public const int TTL_SECONDS = 180;

    private const string KEY = 'metrics:snapshot:';

    /** @var array<string, Closure(): array<string, list<array{0: float|int, 1: list<string>}>>> */
    private array $groups = [];

    /**
     * @param  Closure(): array<string, list<array{0: float|int, 1: list<string>}>>  $compute  gauge name => rows
     */
    public function define(string $group, Closure $compute): void
    {
        $this->groups[$group] = $compute;
    }

    /** @return list<string> */
    public function groups(): array
    {
        return array_keys($this->groups);
    }

    /**
     * The closure a gauge hands to `->value()`.
     *
     * @return Closure(): array<int, array{0: float|int, 1: array<int, string>}>
     */
    public function reader(string $group, string $gauge): Closure
    {
        return function () use ($group, $gauge): array {
            $snapshot = $this->store()->get(self::KEY.$group);

            return is_array($snapshot) ? ($snapshot[$gauge] ?? []) : [];
        };
    }

    public function refresh(string $group): void
    {
        $this->store()->put(self::KEY.$group, ($this->groups[$group])(), self::TTL_SECONDS);
    }

    /**
     * @return int how many groups failed (each reported, none blocks another)
     */
    public function refreshAll(): int
    {
        $failed = 0;

        foreach ($this->groups() as $group) {
            try {
                $this->refresh($group);
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return $failed;
    }

    private function store(): Repository
    {
        return Cache::store((string) config('cache.persistent_store'));
    }
}
