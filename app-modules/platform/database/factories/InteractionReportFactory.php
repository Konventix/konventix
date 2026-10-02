<?php

declare(strict_types=1);

namespace Konventix\Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Models\InteractionReport;

/**
 * @extends Factory<InteractionReport>
 */
class InteractionReportFactory extends Factory
{
    protected $model = InteractionReport::class;

    public function definition(): array
    {
        return [
            'reporter_user_id' => (string) Str::ulid(),
            'module' => 'gallery',
            'subject_type' => 'image',
            'subject_id' => (string) Str::ulid(),
            'reason' => ReportReason::Other,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (InteractionReport $report): void {
            $report->state ??= ReportState::Open;
        });
    }
}
