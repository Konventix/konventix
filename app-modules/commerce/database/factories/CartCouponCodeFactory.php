<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\CouponCode;

/**
 * @extends Factory<CartCouponCode>
 */
class CartCouponCodeFactory extends Factory
{
    /** @var class-string<CartCouponCode> */
    protected $model = CartCouponCode::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cart_id' => Cart::factory(),
            'coupon_code_id' => CouponCode::factory(),
            'position' => 1,
        ];
    }
}
