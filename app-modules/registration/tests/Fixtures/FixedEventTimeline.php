<?php

declare(strict_types=1);

namespace Konventix\Registration\Tests\Fixtures;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\TimelineEvent;
use Konventix\Platform\Models\Brand;

/**
 * The Event module's answers to the dashboard's event questions, fixed by
 * the test (step-2 addendum R10): the next event per brand, each event's
 * predecessor, the events that ended. Bound with
 * `app()->instance(EventTimeline::class, …)`, so Registration's cards are
 * tested without Event's tables.
 */
final readonly class FixedEventTimeline implements EventTimeline
{
    /**
     * @param  array<string, TimelineEvent>  $next  brand id => its next event
     * @param  array<string, TimelineEvent>  $previous  event id => its predecessor
     * @param  list<TimelineEvent>  $ended  in order of their end
     */
    public function __construct(
        private array $next = [],
        private array $previous = [],
        private array $ended = [],
    ) {}

    /** An event of `$brand` between two UTC wall clocks, with a fresh id. */
    public static function event(Brand $brand, string $name, string $startsAt, string $endsAt, bool $running = false): TimelineEvent
    {
        return new TimelineEvent(
            id: (string) Str::ulid(),
            brandId: (string) $brand->getKey(),
            name: $name,
            startsAt: CarbonImmutable::parse($startsAt, 'UTC'),
            endsAt: CarbonImmutable::parse($endsAt, 'UTC'),
            running: $running,
        );
    }

    public function next(string $brandId, CarbonImmutable $now): ?TimelineEvent
    {
        return $this->next[$brandId] ?? null;
    }

    public function previous(string $brandId, string $eventId): ?TimelineEvent
    {
        $previous = $this->previous[$eventId] ?? null;

        return $previous !== null && $previous->brandId === $brandId ? $previous : null;
    }

    public function endedBetween(string $brandId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(array_filter(
            $this->ended,
            fn (TimelineEvent $event): bool => $event->brandId === $brandId
                && $event->endsAt->greaterThanOrEqualTo($from)
                && $event->endsAt->lessThan($to),
        ));
    }
}
