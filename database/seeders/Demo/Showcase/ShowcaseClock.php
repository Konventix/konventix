<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;

/**
 * The showcase's travelled clock: runs a piece of seeding as if it happened
 * at another moment, so past events read like history — a registration
 * submitted thirty days before the doors opened, a conclusion an hour after
 * they closed. Everything that asks `now()` (Eloquent timestamps, the
 * Actions' own `now()`, `published_at`, `submitted_at`) sees the moment.
 *
 * Built on Carbon's test clock (`Carbon::setTestNow()`, which Carbon 3
 * shares with `CarbonImmutable` through one factory; both are set so this
 * does not depend on that). Nesting-safe: every call restores the clock it
 * found in a `finally`, including a test's own travelled clock.
 *
 * "Real" means the clock that was in force when the run began, captured at
 * construction: the wall clock in production use, a test's travelled
 * instant under Pest. Some Actions only work on it (an entrance scan inside
 * the signing key's window, tokens, anything that compares with the real
 * day), so a slice opts out per call with {@see self::real()}.
 *
 * What it does not move: the database server's own clock (`CURRENT_TIMESTAMP`
 * defaults) and ULIDs, which are minted from the system clock — so ordering
 * by id still follows creation order.
 */
final class ShowcaseClock
{
    /** The clock in force when the run began: null for the wall clock. */
    private readonly ?CarbonImmutable $realNow;

    /** "T": the instant the run began, frozen for its whole length. */
    private readonly CarbonImmutable $startedAt;

    public function __construct()
    {
        $this->startedAt = CarbonImmutable::now();
        $this->realNow = Carbon::hasTestNow() ? $this->startedAt : null;
    }

    /**
     * "T", the instant the run began, the same value on every call. Anything
     * that lays out the story in days relative to now (sales windows, coupon
     * validity, "eight days ago") must derive it from here and never read
     * `CarbonImmutable::now()` itself: a full run takes minutes, and two
     * reads either side of midnight put "N days ago" on different days, so a
     * type's sales window could close before the order seeded into it (#796).
     */
    public function startedAt(): CarbonImmutable
    {
        return $this->startedAt;
    }

    /**
     * Runs `$callback` with `now()` at `$moment`; null runs it on the real
     * clock.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function at(?CarbonInterface $moment, Closure $callback): mixed
    {
        if ($moment === null) {
            return $this->real($callback);
        }

        return $this->travel(
            CarbonImmutable::instance($moment)->setTimezone((string) config('app.timezone', 'UTC')),
            $callback,
        );
    }

    /**
     * Runs `$callback` on the real clock, also from inside {@see self::at()}.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function real(Closure $callback): mixed
    {
        return $this->travel($this->realNow, $callback);
    }

    /**
     * The real "now", whatever the clock currently says.
     */
    public function realNow(): CarbonImmutable
    {
        return $this->real(fn (): CarbonImmutable => CarbonImmutable::now());
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function travel(?CarbonInterface $testNow, Closure $callback): mixed
    {
        $previous = Carbon::hasTestNow() ? Carbon::getTestNow() : null;

        Carbon::setTestNow($testNow);
        CarbonImmutable::setTestNow($testNow);

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($previous);
            CarbonImmutable::setTestNow($previous);
        }
    }
}
