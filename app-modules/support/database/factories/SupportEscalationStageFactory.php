<?php

declare(strict_types=1);

namespace Konventix\Support\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Support\Models\SupportEscalationStage;

/**
 * @extends Factory<SupportEscalationStage>
 */
class SupportEscalationStageFactory extends Factory
{
    /** @var class-string<SupportEscalationStage> */
    protected $model = SupportEscalationStage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'operator_id' => (string) Str::ulid(),
            'position' => 1,
            'delay_minutes' => 0,
            'pause_at_night' => false,
        ];
    }
}
