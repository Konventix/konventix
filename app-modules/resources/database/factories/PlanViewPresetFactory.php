<?php

declare(strict_types=1);

namespace Konventix\Resources\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;

/**
 * @extends Factory<PlanViewPreset>
 */
class PlanViewPresetFactory extends Factory
{
    /** @var class-string<PlanViewPreset> */
    protected $model = PlanViewPreset::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it; `forPlan()`
     * takes the plan's, which a test with several brands needs.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plan_id' => Plan::factory(),
            'name' => 'View '.fake()->unique()->numberBetween(1, 9999),
            'quarter_turns' => 0,
            'pan_x' => 10000,
            'pan_y' => 6000,
            'zoom' => 1.0,
            'station_id' => null,
            'created_by' => null,
        ];
    }

    public function forPlan(Plan $plan): static
    {
        return $this->state(fn (array $attributes): array => ['plan_id' => $plan->id, 'brand_id' => $plan->brand_id]);
    }

    public function turned(int $quarterTurns): static
    {
        return $this->state(fn (array $attributes): array => ['quarter_turns' => $quarterTurns]);
    }

    public function by(string $userId): static
    {
        return $this->state(fn (array $attributes): array => ['created_by' => $userId]);
    }
}
