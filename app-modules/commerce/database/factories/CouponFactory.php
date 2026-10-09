<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Models\Coupon;

/**
 * @extends Factory<Coupon>
 */
class CouponFactory extends Factory
{
    /** @var class-string<Coupon> */
    protected $model = Coupon::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it. A running,
     * open-ended, stand-alone 10 % coupon without limits.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'kind' => CouponKind::Percent,
            'value' => '10.00',
            'combinable' => false,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
            'min_order_gross' => null,
            'max_uses' => null,
            'max_uses_per_person' => null,
            'max_units_per_order' => null,
            'disabled_at' => null,
            'archived_at' => null,
        ];
    }

    public function kind(CouponKind $kind, string $value): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => $kind,
            'value' => $value,
        ]);
    }

    public function combinable(): static
    {
        return $this->state(fn (array $attributes): array => [
            'combinable' => true,
        ]);
    }
}
