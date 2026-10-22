<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Commerce\Models\EventSchedule;

/**
 * A row of Commerce's event-schedule read model. Production rows only ever
 * come from Event's contract events (`ProjectEventSchedule`); the factory is
 * for tests that need an event's start without creating an event. Defaults to
 * an event starting at 16:00 Berlin time on 20 November 2026.
 *
 * @extends Factory<EventSchedule>
 */
class EventScheduleFactory extends Factory
{
    /** @var class-string<EventSchedule> */
    protected $model = EventSchedule::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => (string) Str::ulid(),
            'name' => 'SX31',
            'starts_at' => '2026-11-20 16:00:00',
            'timezone' => 'Europe/Berlin',
            'cancelled_at' => null,
        ];
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => ['event_id' => $eventId]);
    }

    /**
     * @param  string  $wallClock  `Y-m-d H:i:s` in `$timezone`, as Event promises it
     */
    public function startingAt(string $wallClock, string $timezone = 'Europe/Berlin'): static
    {
        return $this->state(fn (array $attributes): array => ['starts_at' => $wallClock, 'timezone' => $timezone]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => ['cancelled_at' => now()]);
    }
}
