<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;

/**
 * @extends Factory<CouponCode>
 */
class CouponCodeFactory extends Factory
{
    /** @var class-string<CouponCode> */
    protected $model = CouponCode::class;

    /**
     * A shared, unlimited, switched-on code.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'coupon_id' => Coupon::factory(),
            'code' => Str::upper(Str::random(10)),
            'owner_user_id' => null,
            'max_uses' => null,
            'disabled_at' => null,
        ];
    }

    public function forCoupon(Coupon $coupon): static
    {
        return $this->state(fn (array $attributes): array => [
            'coupon_id' => $coupon->id,
            'brand_id' => $coupon->brand_id,
        ]);
    }

    public function personal(string $ownerUserId): static
    {
        return $this->state(fn (array $attributes): array => [
            'owner_user_id' => $ownerUserId,
        ]);
    }
}
