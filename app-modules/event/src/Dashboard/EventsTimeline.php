<?php

declare(strict_types=1);

namespace Konventix\Event\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\TimelineEvent;

/**
 * Event's answer to the dashboard's event questions (ADR-0015 step 2 R10):
 * this module alone knows an event's lifecycle state and its predecessor.
 *
 * `starts_at`/`ends_at` are wall clock in the event's own zone (ADR-0027),
 * so every comparison runs on `startsAtInstant()`/`endsAtInstant()` in PHP.
 * The SQL narrows by brand and state; `next()`, `previous()` and
 * `endedBetween()` all narrow by date in SQL and widen the cut by
 * `MARGIN_DAYS`, and the exact cut happens on instants.
 *
 * Reads `withoutBrandScope()` scoped to the asked brand (ADR-0010's named
 * escape): the dashboard asks from the admin host, where `BrandScope`
 * hardens to zero rows. Holds no state, so it is bound per resolve.
 */
final class EventsTimeline implements EventTimeline
{
    /**
     * Wall clock in two zones differs by at most 26 hours (UTC+14 against
     * UTC-12): a date filter on the raw columns is widened by this much.
     */
    private const int MARGIN_DAYS = 2;

    public function next(string $brandId, CarbonImmutable $now): ?TimelineEvent
    {
        // Published events that ended long ago cannot be next; the cut is
        // widened by the zone margin and the exact decision is made below
        // on instants. A running event is next whatever its end says.
        $cut = $now->utc()->subDays(self::MARGIN_DAYS);

        $candidates = $this->ofBrand($brandId)
            ->where(fn (Builder $query) => $query
                ->where('state', EventLifecycleState::Running)
                ->orWhere(fn (Builder $published) => $published
                    ->where('state', EventLifecycleState::Published)
                    ->where('ends_at', '>=', $cut)))
            ->get();

        $running = $candidates->filter(fn (Event $event): bool => $event->state === EventLifecycleState::Running);

        $pool = $running->isNotEmpty()
            ? $running
            : $candidates->filter(fn (Event $event): bool => $event->endsAtInstant()->greaterThan($now));

        $next = $pool->sort($this->byEnd(...))->first();

        return $next === null ? null : $this->entry($next);
    }

    public function previous(string $brandId, string $eventId): ?TimelineEvent
    {
        $event = $this->ofBrand($brandId)->whereKey($eventId)->first();

        if ($event === null) {
            return null;
        }

        if ($event->predecessor_event_id !== null) {
            $predecessor = $this->ofBrand($brandId)->whereKey($event->predecessor_event_id)->first();

            if ($predecessor !== null) {
                return $this->entry($predecessor);
            }
        }

        $startsAt = $event->startsAtInstant();

        $previous = $this->ofBrand($brandId)
            ->whereKeyNot($event->getKey())
            ->whereNotIn('state', [EventLifecycleState::Draft, EventLifecycleState::Cancelled])
            ->where('starts_at', '<', $event->starts_at->addDays(self::MARGIN_DAYS))
            ->get()
            ->filter(fn (Event $candidate): bool => $candidate->startsAtInstant()->lessThan($startsAt))
            ->sort(fn (Event $a, Event $b): int => [$b->startsAtInstant()->getTimestamp(), (string) $b->getKey()]
                <=> [$a->startsAtInstant()->getTimestamp(), (string) $a->getKey()])
            ->first();

        return $previous === null ? null : $this->entry($previous);
    }

    /**
     * @return list<TimelineEvent>
     */
    public function endedBetween(string $brandId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values($this->ofBrand($brandId)
            ->where('state', '!=', EventLifecycleState::Cancelled)
            ->whereBetween('ends_at', [$from->utc()->subDays(self::MARGIN_DAYS), $to->utc()->addDays(self::MARGIN_DAYS)])
            ->get()
            ->filter(fn (Event $event): bool => $event->endsAtInstant()->greaterThanOrEqualTo($from)
                && $event->endsAtInstant()->lessThan($to))
            ->sort($this->byEnd(...))
            ->map(fn (Event $event): TimelineEvent => $this->entry($event))
            ->all());
    }

    /**
     * @return Builder<Event>
     */
    private function ofBrand(string $brandId): Builder
    {
        return Event::withoutBrandScope()->where('brand_id', $brandId);
    }

    /** Earliest end instant first; the id breaks a tie so the answer is deterministic. */
    private function byEnd(Event $a, Event $b): int
    {
        return [$a->endsAtInstant()->getTimestamp(), (string) $a->getKey()]
            <=> [$b->endsAtInstant()->getTimestamp(), (string) $b->getKey()];
    }

    private function entry(Event $event): TimelineEvent
    {
        return new TimelineEvent(
            id: (string) $event->getKey(),
            brandId: $event->brand_id,
            name: $event->name,
            startsAt: CarbonImmutable::instance($event->startsAtInstant())->utc(),
            endsAt: CarbonImmutable::instance($event->endsAtInstant())->utc(),
            running: $event->state === EventLifecycleState::Running,
        );
    }
}
