<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;

/**
 * @extends Factory<CouponRedemption>
 */
class CouponRedemptionFactory extends Factory
{
    /** @var class-string<CouponRedemption> */
    protected $model = CouponRedemption::class;

    /**
     * A reservation without an order yet. `coupon_id` follows the code, so
     * the two can never disagree.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'coupon_code_id' => CouponCode::factory(),
            'coupon_id' => fn (array $attributes): string => (string) CouponCode::withoutBrandScope()
                ->whereKey($attributes['coupon_code_id'])
                ->value('coupon_id'),
            'payer_user_id' => (string) Str::ulid(),
            'state' => CouponRedemptionState::Reserved,
            'order_id' => null,
            'registration_id' => null,
            'waitlist_entry_id' => null,
            'discount_net' => '0.00',
            'discount_gross' => '0.00',
            'currency' => 'EUR',
            'released_reason' => null,
            'released_by_user_id' => null,
            'spent_at' => null,
            'released_at' => null,
        ];
    }

    public function forCode(CouponCode $code): static
    {
        return $this->state(fn (array $attributes): array => [
            'coupon_code_id' => $code->id,
            'coupon_id' => $code->coupon_id,
            'brand_id' => $code->brand_id,
        ]);
    }

    public function forPayer(string $payerUserId): static
    {
        return $this->state(fn (array $attributes): array => [
            'payer_user_id' => $payerUserId,
        ]);
    }
}
