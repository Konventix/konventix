<?php

declare(strict_types=1);

namespace Konventix\Staffing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Staffing\Models\StafferMembership;

/**
 * @extends Factory<StafferMembership>
 */
class StafferMembershipFactory extends Factory
{
    /** @var class-string<StafferMembership> */
    protected $model = StafferMembership::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => (string) Str::ulid(),
            'avatar_url' => null,
            'first_seen_at' => now(),
        ];
    }

    public function forUser(string $userId): static
    {
        return $this->state(fn (array $attributes): array => ['user_id' => $userId]);
    }
}
