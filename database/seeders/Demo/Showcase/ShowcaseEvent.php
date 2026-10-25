<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Carbon\CarbonImmutable;
use Konventix\Event\Models\Event;

/**
 * One showcase event handed to the slices: the `Event` row and the stage it
 * stands for, plus the clock each phase is seeded under.
 *
 * The `Event` is the same instance the lifecycle Actions refresh, so its
 * `state` is current when a slice reads it; it is in its open state
 * ({@see ShowcaseStage::openState()}) during every phase but `Aftermath`.
 *
 * Past events (`Archived`, `Concluded`) are seeded under a travelled clock;
 * every other event, the live edition included, on the real clock (`null`).
 * With S = the start and E = the end of the event (instants):
 *
 * | Phase       | Window (past events)   |
 * |-------------|------------------------|
 * | `Floor`     | S − 60 days            |
 * | `Catalogue` | S − 60 days + 1 hour   |
 * | `Sales`     | S − 30 days … S − 1 day |
 * | `Entries`   | S − 7 days … S − 3 days |
 * | `Seating`   | S − 3 days … S − 1 day  |
 * | `Live`      | S … E                  |
 * | `Close`     | E + 1 hour             |
 * | `Aftermath` | E + 2 days             |
 *
 * The orchestrator calls a slice's `seed()` at the window's start
 * ({@see self::momentFor()}); a slice that writes many rows spreads them
 * over the window with {@see self::spread()} and `$context->clock()->at()`.
 */
final readonly class ShowcaseEvent
{
    public function __construct(
        public Event $event,
        public ShowcaseStage $stage,
    ) {}

    public function isPast(): bool
    {
        return $this->stage->isPast();
    }

    /** The first day's opening, as an instant in the application's zone. */
    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->event->startsAtInstant())->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /** The last day's closing, as an instant in the application's zone. */
    public function endsAt(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->event->endsAtInstant())->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * The clock to seed `$phase` under: the start of its window for a past
     * event, null (the real now) for every other event.
     */
    public function momentFor(ShowcasePhase $phase): ?CarbonImmutable
    {
        return $this->windowFor($phase)[0] ?? null;
    }

    /**
     * The phase's window for a past event (see the table above), null for
     * every other event.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function windowFor(ShowcasePhase $phase): ?array
    {
        if (! $this->isPast()) {
            return null;
        }

        $start = $this->startsAt();
        $end = $this->endsAt();

        return match ($phase) {
            ShowcasePhase::Floor => [$start->subDays(60), $start->subDays(60)],
            ShowcasePhase::Catalogue => [$start->subDays(60)->addHour(), $start->subDays(60)->addHour()],
            ShowcasePhase::Sales => [$start->subDays(30), $start->subDay()],
            ShowcasePhase::Entries => [$start->subDays(7), $start->subDays(3)],
            ShowcasePhase::Seating => [$start->subDays(3), $start->subDay()],
            ShowcasePhase::Live => [$start, $end],
            ShowcasePhase::Close => [$end->addHour(), $end->addHour()],
            ShowcasePhase::Aftermath => [$end->addDays(2), $end->addDays(2)],
        };
    }

    /**
     * The moment for the `$index`-th of `$count` rows inside the phase's
     * window, evenly spaced from its start to its end (a one-moment window
     * hands out one minute apart). Null for an event on the real clock.
     */
    public function spread(ShowcasePhase $phase, int $index, int $count): ?CarbonImmutable
    {
        $window = $this->windowFor($phase);

        if ($window === null) {
            return null;
        }

        [$from, $until] = $window;
        $span = $until->getTimestamp() - $from->getTimestamp();

        if ($span <= 0) {
            return $from->addMinutes(max(0, $index));
        }

        $index = max(0, min($index, $count - 1));

        return $from->addSeconds(intdiv($span * $index, max(1, $count - 1)));
    }
}
