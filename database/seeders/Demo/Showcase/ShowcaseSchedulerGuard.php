<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Facades\Health;
use Throwable;

/**
 * The showcase refuses while a scheduler is alive on the instance
 * (D-DEMO-08). The seed runs its past events under a travelled clock
 * ({@see ShowcaseClock}), the scheduler under the real one: on staging on
 * 2026-10-26 `competition:signup-tick` closed the archived edition's
 * Rocket League signup (its window lies two years back by the real clock)
 * while the seed was still selling tickets for it, and the run died in phase
 * Entries with the brand half seeded. Tests and a plain local checkout run no
 * scheduler, so this never showed there.
 *
 * "Alive" is the heartbeat `health:schedule-check-heartbeat` writes every
 * minute (spatie/laravel-health's `ScheduleCheck`, registered in
 * `ObservabilityServiceProvider` with its store and key): younger than
 * {@see self::FRESH_SECONDS} means a scheduler ticked a moment ago. The check
 * is read from the registered check rather than a copy of its key, so a
 * change of store or key there moves this too. A heartbeat that cannot be
 * read refuses as well: nothing then says the scheduler is gone.
 */
final class ShowcaseSchedulerGuard
{
    /** The heartbeat is written every minute; three minutes is a scheduler that is still ticking. */
    public const int FRESH_SECONDS = 180;

    /**
     * @throws ShowcaseRefused
     */
    public function refuseWhileRunning(): void
    {
        try {
            $age = $this->heartbeatAge();
        } catch (Throwable $exception) {
            throw new ShowcaseRefused(sprintf(
                'The showcase seed could not read the scheduler heartbeat (%s), so it cannot tell whether a scheduler runs on this instance. %s',
                $exception->getMessage(),
                self::advice(),
            ));
        }

        if ($age !== null && $age < self::FRESH_SECONDS) {
            throw new ShowcaseRefused(sprintf(
                'A scheduler is running on this instance: its heartbeat (health:schedule-check-heartbeat) is %d s old. It would close the showcase events\' windows by the real clock while the seed works under its travelled one (D-DEMO-08). %s',
                max(0, $age),
                self::advice(),
            ));
        }
    }

    /**
     * Seconds since the scheduler's last heartbeat, or null when there is
     * none (no scheduler ever ran here, or the key expired).
     */
    public function heartbeatAge(): ?int
    {
        $check = Health::registeredChecks()->first(fn (Check $check): bool => $check instanceof ScheduleCheck);

        if (! $check instanceof ScheduleCheck) {
            return null;
        }

        $beat = cache()->store($check->getCacheStoreName())->get($check->getCacheKey());

        return is_numeric($beat) ? now()->getTimestamp() - (int) $beat : null;
    }

    private static function advice(): string
    {
        return 'Pause the scheduler role for the run (kubectl -n <namespace> scale deploy konventix-scheduler --replicas=0, run the seed, then --replicas=1), or pass --ignore-scheduler if you know why it is safe here.';
    }
}
