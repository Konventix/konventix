<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Actions\AnnounceSignupOpened;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\EscalateServerResults;
use Konventix\Competition\Actions\RemindSignupClosing;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * The signup clock of design §4: "`SignupClosed` — the organizer has closed
 * signups, explicitly, or because `signup_closes_at` passed and the scheduler
 * closed it", and "`SignupOpened` is emitted when a `Published`
 * competition's window opens (scheduler tick)". Ruled in Task 1's review,
 * built in the final review's fix wave B.
 *
 * Every `Published` competition, across brands:
 *
 * 1. **Close.** `signup_closes_at <= now` → `CloseSignup`, the console's own
 *    Action, so `SignupClosed` goes out exactly as it does for a click. The
 *    edge matches `Competition::signupIsOpen()`: signup is open while
 *    `now < signup_closes_at`, so at `signup_closes_at` itself it is closed
 *    and the tick closes it.
 * 2. **Announce.** Signup open now and not yet announced for this window →
 *    `AnnounceSignupOpened`. Open means `signup_opens_at <= now` (again
 *    `signupIsOpen()`'s edge) or no opening date at all. Closing runs first,
 *    so a window that opened and closed between two ticks is closed and never
 *    announced as open.
 *
 * **Gated per brand** (ADR-0003). The scheduler resolves no brand, so the
 * question is `ModuleGate::isActiveForBrand()` with each competition's own
 * brand: a brand with `competition` off keeps its rows exactly as they are,
 * the way its listeners short-circuit. Each Action then runs with that brand
 * in `BrandContext` (Resources' `ExpireResourceHolds` does the same), so a
 * future listener reading the ambient brand finds it.
 *
 * 3. **Remind** (D-CMP-43). A `Published` competition whose close is at most
 *    24 hours away and not yet past gets one "signup closes soon" mail to the
 *    captains of its incomplete teams and to the interested who play for no
 *    team (`RemindSignupClosing`). Once per competition, stamped under the
 *    lock, so every later tick finds it done.
 * 4. **Escalate** (0.21.0, spec A8). A `sides_confirm` game-server result
 *    both sides have not confirmed within the competition's window goes to
 *    the desk (`EscalateServerResults`, idempotent on the report id). Nothing
 *    is recorded on its own. A report whose match closed meanwhile is dropped.
 *
 * Every minute with `withoutOverlapping()` in
 * `CompetitionServiceProvider::registerSchedule()`. Both Actions re-read the
 * row under its lock and refuse or skip what is no longer due, so a run that
 * overlaps a console click changes nothing twice.
 */
final class SignupWindowTickCommand extends Command
{
    protected $signature = 'competition:signup-tick';

    protected $description = 'Close signup for competitions whose signup window has ended, announce the ones whose window has opened, tell the captains of short teams and the interested of competitions closing within a day, and hand unconfirmed game-server results to the desk.';

    public function handle(ModuleGate $gate, BrandContext $brands, ActionDispatcher $dispatcher): int
    {
        $now = CarbonImmutable::now();

        /** @var array<string, bool> $active brand ULID => module on */
        $active = [];
        $isActive = static function (string $brandId) use (&$active, $gate): bool {
            return $active[$brandId] ??= $gate->isActiveForBrand(CompetitionServiceProvider::moduleName(), $brandId);
        };

        $closed = 0;

        foreach ($this->dueToClose($now) as $competition) {
            if (! $isActive($competition->brand_id)) {
                continue;
            }

            try {
                $this->asBrand($brands, $competition, fn (): Competition => $dispatcher->as(Actor::system('competition:signup-clock'))->dispatch(CloseSignup::class, $competition));
                $closed++;
            } catch (IllegalCompetitionStateTransitionException) {
                // Moved on under the lock (a console click beat the tick).
            }
        }

        $announced = 0;

        foreach ($this->mayBeDueToAnnounce($now) as $competition) {
            if (! $isActive($competition->brand_id)) {
                continue;
            }

            if ($this->asBrand($brands, $competition, fn (): bool => $dispatcher->as(Actor::system('competition:signup-clock'))->dispatch(AnnounceSignupOpened::class, $competition, $now))) {
                $announced++;
            }
        }

        $reminded = 0;

        foreach ($this->mayBeDueToRemind($now) as $competition) {
            if (! $isActive($competition->brand_id)) {
                continue;
            }

            $reminded += $this->asBrand($brands, $competition, fn (): int => $dispatcher->as(Actor::system('competition:signup-clock'))->dispatch(RemindSignupClosing::class, $competition, $now));
        }

        // Spec A8: a game-server result both sides have not confirmed in
        // time goes to the desk. Gated per brand like the two passes above.
        $escalated = $dispatcher->as(Actor::system('competition:escalate-server-results'))->dispatch(EscalateServerResults::class, $now, $isActive);

        $this->info("Closed signup for {$closed} competition(s), announced {$announced} open signup(s), sent {$reminded} signup reminder(s), handed {$escalated} game-server result(s) to the desk.");

        return self::SUCCESS;
    }

    /**
     * @return iterable<Competition>
     */
    private function dueToClose(CarbonInterface $now): iterable
    {
        return Competition::withoutBrandScope()
            ->where('status', CompetitionStatus::Published)
            ->whereNotNull('signup_closes_at')
            ->where('signup_closes_at', '<=', $now)
            ->lazyById();
    }

    /**
     * A superset of the due ones, narrowed in SQL to an open window; whether
     * this window was announced already is `AnnounceSignupOpened::isDue()`'s
     * answer, asked again under the lock.
     *
     * @return iterable<Competition>
     */
    private function mayBeDueToAnnounce(CarbonInterface $now): iterable
    {
        return Competition::withoutBrandScope()
            ->where('status', CompetitionStatus::Published)
            ->where(fn (Builder $query) => $query->whereNull('signup_opens_at')->orWhere('signup_opens_at', '<=', $now))
            ->where(fn (Builder $query) => $query->whereNull('signup_closes_at')->orWhere('signup_closes_at', '>', $now))
            ->where(fn (Builder $query) => $query->whereNull('signup_opened_at')->orWhereColumn('signup_opened_at', '<', 'signup_opens_at'))
            ->lazyById();
    }

    /**
     * A superset of the due ones, narrowed in SQL to a window that is open and
     * closes within the lead time and has not been reminded; whether the
     * reminder is owed is `RemindSignupClosing::isDue()`'s answer, asked again
     * under the lock.
     *
     * @return iterable<Competition>
     */
    private function mayBeDueToRemind(CarbonInterface $now): iterable
    {
        return Competition::withoutBrandScope()
            ->where('status', CompetitionStatus::Published)
            ->whereNull('signup_reminder_sent_at')
            ->where('signup_closes_at', '>', $now)
            ->where('signup_closes_at', '<=', $now->copy()->addHours(RemindSignupClosing::LEAD_HOURS))
            ->where(fn (Builder $query) => $query->whereNull('signup_opens_at')->orWhere('signup_opens_at', '<=', $now))
            ->lazyById();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asBrand(BrandContext $brands, Competition $competition, callable $callback): mixed
    {
        $brand = Brand::query()->find($competition->brand_id);

        return $brand === null ? $callback() : $brands->withBrand($brand, $callback);
    }
}
