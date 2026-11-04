<?php

declare(strict_types=1);

namespace Konventix\Admission\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;

/**
 * @extends Factory<LabelJob>
 */
class LabelJobFactory extends Factory
{
    /** @var class-string<LabelJob> */
    protected $model = LabelJob::class;

    /**
     * No `brand_id` on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'label_station_id' => LabelStation::factory(),
            'event_id' => (string) Str::ulid(),
            'admission_id' => null,
            'kind' => LabelJobKind::Test,
            'status' => LabelJobStatus::Pending,
            'test_fields' => ['username' => 'Frag0r', 'ticket_type' => 'Test'],
        ];
    }
}
