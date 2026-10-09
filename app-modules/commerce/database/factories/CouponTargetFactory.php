<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponTarget;

/**
 * @extends Factory<CouponTarget>
 */
class CouponTargetFactory extends Factory
{
    /** @var class-string<CouponTarget> */
    protected $model = CouponTarget::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'coupon_id' => Coupon::factory(),
            'kind' => CouponTargetKind::Event,
            'target_id' => (string) Str::ulid(),
        ];
    }

    /** The coupon's own brand, so a test may build rows of another brand. */
    public function forCoupon(Coupon $coupon): static
    {
        return $this->state(fn (array $attributes): array => [
            'coupon_id' => $coupon->id,
            'brand_id' => $coupon->brand_id,
        ]);
    }
}
