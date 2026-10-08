<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\CouponAudienceRule;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;

/**
 * @extends Factory<CouponAudience>
 */
class CouponAudienceFactory extends Factory
{
    /** @var class-string<CouponAudience> */
    protected $model = CouponAudience::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'coupon_id' => Coupon::factory(),
            'rule' => CouponAudienceRule::EventAudience,
            'event_id' => (string) Str::ulid(),
        ];
    }

    public function forCoupon(Coupon $coupon): static
    {
        return $this->state(fn (array $attributes): array => [
            'coupon_id' => $coupon->id,
            'brand_id' => $coupon->brand_id,
        ]);
    }
}
