<?php

declare(strict_types=1);

namespace Konventix\Admission\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\StationType;
use Konventix\Admission\Models\EventStation;

/**
 * A row of Admission's station read model. Production rows only ever come from
 * `StationChanged`; the factory is for tests that need a station on a plan
 * without drawing one. Defaults to a check-in station that is on the plan.
 *
 * @extends Factory<EventStation>
 */
class EventStationFactory extends Factory
{
    /** @var class-string<EventStation> */
    protected $model = EventStation::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it. The `id` is the
     * station's id and is minted like any ULID.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => (string) Str::ulid(),
            'plan_id' => (string) Str::ulid(),
            'event_id' => (string) Str::ulid(),
            'name' => 'Einlass Nord',
            'type' => StationType::Checkin->value,
            'active' => true,
            'published' => true,
            'removed' => false,
        ];
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => ['event_id' => $eventId]);
    }

    public function ofType(StationType $type): static
    {
        return $this->state(fn (array $attributes): array => ['type' => $type->value]);
    }

    /** Switched off in the plan. */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['active' => false]);
    }

    /** Its plan is withdrawn. */
    public function withdrawn(): static
    {
        return $this->state(fn (array $attributes): array => ['published' => false]);
    }

    /** Gone from the plan's document. */
    public function removed(): static
    {
        return $this->state(fn (array $attributes): array => ['removed' => true]);
    }
}
