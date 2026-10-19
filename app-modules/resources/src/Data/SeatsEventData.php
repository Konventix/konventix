<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Illuminate\Support\Collection;
use Konventix\Platform\Dashboard\TimelineEvent;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use stdClass;

/**
 * One brand's next event on the dashboard's seats card (#524). `places`,
 * `booked`, `held`, `blocked` and `free` count places of the event's
 * published plans (a blocked place is counted only as blocked, a booked one
 * before a held one); `unplaced` counts SEATS still without a place (claim
 * quantity minus held and confirmed bookings), not claim rows.
 */
#[TypeScript]
final class SeatsEventData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly bool $running,
        public readonly int $places,
        public readonly int $booked,
        public readonly int $held,
        public readonly int $blocked,
        public readonly int $free,
        public readonly int $unplaced,
        public readonly string $unplacedUrl,
    ) {}

    /**
     * @param  Collection<int, stdClass>  $plans  `EventPlanSeatsQuery` rows (one per published plan)
     */
    public static function of(TimelineEvent $event, string $brandName, Collection $plans, int $unplacedSeats): self
    {
        $places = (int) $plans->sum(fn (stdClass $plan): int => (int) $plan->places);
        $blocked = (int) $plans->sum(fn (stdClass $plan): int => (int) $plan->blocked);
        $booked = (int) $plans->sum(fn (stdClass $plan): int => (int) $plan->booked);
        $held = (int) $plans->sum(fn (stdClass $plan): int => (int) $plan->held);

        return new self(
            brandId: $event->brandId,
            brandName: $brandName,
            eventId: $event->id,
            eventName: $event->name,
            running: $event->running,
            places: $places,
            booked: $booked,
            held: $held,
            blocked: $blocked,
            free: $places - $blocked - $booked - $held,
            unplaced: $unplacedSeats,
            unplacedUrl: route('admin.events.seating.unplaced', $event->id, absolute: false),
        );
    }
}
