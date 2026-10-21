<?php

declare(strict_types=1);

namespace Konventix\Resources\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Station;

/**
 * @extends Factory<Station>
 */
class StationFactory extends Factory
{
    /** @var class-string<Station> */
    protected $model = Station::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it. A projection
     * row for a test that needs one without running `SavePlan`; the plan and
     * the event are fresh unless `forPlan()` says otherwise.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plan_id' => Plan::factory(),
            'event_id' => (string) Str::ulid(),
            'name' => fake()->words(2, true),
            'type' => StationType::Infopoint,
            'x_mm' => 1000,
            'y_mm' => 1000,
            'heading_degrees' => 0.0,
            'active' => true,
            'is_published' => false,
        ];
    }

    /** A station of `$plan`; `is_published` follows the plan, as the projection derives it. */
    public function forPlan(Plan $plan): static
    {
        return $this->state(fn (array $attributes): array => [
            'plan_id' => $plan->id,
            'event_id' => $plan->event_id,
            'is_published' => $plan->published_at !== null,
        ]);
    }

    public function ofType(StationType $type): static
    {
        return $this->state(fn (array $attributes): array => ['type' => $type]);
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => ['is_published' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['active' => false]);
    }
}
