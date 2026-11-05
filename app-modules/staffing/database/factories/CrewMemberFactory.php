<?php

declare(strict_types=1);

namespace Konventix\Staffing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Staffing\Models\CrewMember;

/**
 * @extends Factory<CrewMember>
 */
class CrewMemberFactory extends Factory
{
    /** @var class-string<CrewMember> */
    protected $model = CrewMember::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => (string) Str::ulid(),
            'user_id' => (string) Str::ulid(),
            'added_manually' => true,
            'added_by_user_id' => null,
        ];
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => ['event_id' => $eventId]);
    }

    public function viaShift(): static
    {
        return $this->state(fn (array $attributes): array => ['added_manually' => false]);
    }
}
