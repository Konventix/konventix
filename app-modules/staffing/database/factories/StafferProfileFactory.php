<?php

declare(strict_types=1);

namespace Konventix\Staffing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Staffing\Models\StafferProfile;

/**
 * @extends Factory<StafferProfile>
 */
class StafferProfileFactory extends Factory
{
    /** @var class-string<StafferProfile> */
    protected $model = StafferProfile::class;

    /**
     * `id` is the account's ULID; pass the real one with `forUser()` when the
     * profile must match an account.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->firstName();

        return [
            'id' => (string) Str::ulid(),
            'display_name' => $name,
            'username' => Str::lower($name).'-'.Str::lower(Str::random(4)),
            'email' => fake()->unique()->safeEmail(),
            'listed' => false,
        ];
    }

    public function forUser(string $userId): static
    {
        return $this->state(fn (array $attributes): array => ['id' => $userId]);
    }
}
