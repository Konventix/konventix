<?php

declare(strict_types=1);

namespace Konventix\Admission\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;

/**
 * @extends Factory<AdmissionLock>
 */
class AdmissionLockFactory extends Factory
{
    /** @var class-string<AdmissionLock> */
    protected $model = AdmissionLock::class;

    /**
     * No `brand_id`: BelongsToBrand stamps it from the resolved brand, the
     * way the admission it locks got its own. The production path copies it
     * from the admission instead (`Actions\LockAdmission`).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'admission_id' => Admission::factory(),
            'origin_module' => 'competition',
            'reason' => 'competition_entry',
            'reference_id' => (string) Str::ulid(),
            'label' => 'the entry to CS2 5on5',
        ];
    }

    public function forAdmission(Admission $admission): static
    {
        return $this->state(fn (array $attributes): array => [
            'admission_id' => $admission->id,
        ]);
    }
}
