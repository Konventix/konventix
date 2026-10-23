<?php

declare(strict_types=1);

namespace Konventix\Admission\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Checkpoint;

/**
 * @extends Factory<Checkpoint>
 */
class CheckpointFactory extends Factory
{
    /** @var class-string<Checkpoint> */
    protected $model = Checkpoint::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => (string) Str::ulid(),
            'name' => fake()->randomElement(['Main entrance', 'North gate', 'Exhibitor entrance', 'Crew door']),
        ];
    }

    /** A door whose devices hand over pickups (ADR-0087 point 6). */
    public function pickupPoint(): static
    {
        return $this->state(fn (array $attributes): array => [
            'hands_over_pickups' => true,
        ]);
    }

    /** A door that stands at a station of the event's plan (D-ADM-09). */
    public function atStation(string $stationId): static
    {
        return $this->state(fn (array $attributes): array => [
            'station_id' => $stationId,
        ]);
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => [
            'event_id' => $eventId,
        ]);
    }
}
