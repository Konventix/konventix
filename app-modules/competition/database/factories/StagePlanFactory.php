<?php

declare(strict_types=1);

namespace Konventix\Competition\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;

/**
 * @extends Factory<StagePlan>
 */
class StagePlanFactory extends Factory
{
    protected $model = StagePlan::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'stage_id' => Stage::factory(),
            'planned_starts_at' => null,
            'turnaround_minutes' => 45,
            'reserve_minutes' => 10,
            'entrant_count_override' => null,
            'leaderboard_minutes' => null,
            'calibrate' => true,
            'round_overrides' => [],
            'notes' => null,
        ];
    }
}
