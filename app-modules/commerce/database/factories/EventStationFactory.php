<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Commerce\Models\EventStation;

/**
 * A row of Commerce's station read model. Production rows only ever come from
 * `StationChanged`; the factory is for tests that need a pickup point without
 * drawing a plan. Defaults to an offered pickup point.
 *
 * @extends Factory<EventStation>
 */
class EventStationFactory extends Factory
{
    /** @var class-string<EventStation> */
    protected $model = EventStation::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'station_id' => (string) Str::ulid(),
            'plan_id' => (string) Str::ulid(),
            'event_id' => (string) Str::ulid(),
            'name' => 'Infopoint',
            'type' => EventStation::TYPE_PICKUP,
            'active' => true,
            'published' => true,
            'removed' => false,
        ];
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => ['event_id' => $eventId]);
    }

    public function ofType(string $type): static
    {
        return $this->state(fn (array $attributes): array => ['type' => $type]);
    }
}
