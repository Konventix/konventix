<?php

declare(strict_types=1);

namespace Konventix\Support\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestEscalation;

/**
 * @extends Factory<SupportRequestEscalation>
 */
class SupportRequestEscalationFactory extends Factory
{
    /** @var class-string<SupportRequestEscalation> */
    protected $model = SupportRequestEscalation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'support_request_id' => SupportRequest::factory(),
            'stage_position' => 1,
            'notified_user_ids' => [],
            'skipped_user_ids' => [],
            'escalated_at' => now(),
        ];
    }
}
