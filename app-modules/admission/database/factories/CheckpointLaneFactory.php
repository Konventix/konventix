<?php

declare(strict_types=1);

namespace Konventix\Admission\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;

/**
 * @extends Factory<CheckpointLane>
 */
class CheckpointLaneFactory extends Factory
{
    /** @var class-string<CheckpointLane> */
    protected $model = CheckpointLane::class;

    /**
     * No `brand_id` on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'checkpoint_id' => Checkpoint::factory(),
            'name' => 'Spur '.fake()->numberBetween(1, 9),
            'sort_order' => 0,
        ];
    }
}
