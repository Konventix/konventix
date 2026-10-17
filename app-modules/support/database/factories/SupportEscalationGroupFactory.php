<?php

declare(strict_types=1);

namespace Konventix\Support\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * @extends Factory<SupportEscalationGroup>
 */
class SupportEscalationGroupFactory extends Factory
{
    /** @var class-string<SupportEscalationGroup> */
    protected $model = SupportEscalationGroup::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'operator_id' => (string) Str::ulid(),
            'name' => 'Group '.Str::lower(Str::random(8)),
        ];
    }
}
