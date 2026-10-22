<?php

declare(strict_types=1);

namespace Konventix\Resources\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\SeatRow;

/**
 * @extends Factory<SeatRow>
 */
class SeatRowFactory extends Factory
{
    /** @var class-string<SeatRow> */
    protected $model = SeatRow::class;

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
            'label' => 'Row '.fake()->unique()->numberBetween(1, 9999),
            'groups_only' => false,
            'seat_count' => 2,
        ];
    }

    public function forPlan(Plan $plan): static
    {
        return $this->state(fn (array $attributes): array => [
            'plan_id' => $plan->id,
            'event_id' => $plan->event_id,
        ]);
    }

    public function groupsOnly(): static
    {
        return $this->state(fn (array $attributes): array => ['groups_only' => true]);
    }
}
