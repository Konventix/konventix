<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;

/**
 * @extends Factory<OrderLineDiscount>
 */
class OrderLineDiscountFactory extends Factory
{
    /** @var class-string<OrderLineDiscount> */
    protected $model = OrderLineDiscount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_line_id' => OrderLine::factory(),
            'coupon_redemption_id' => CouponRedemption::factory(),
            'discount_net' => '1.00',
            'discount_gross' => '1.19',
        ];
    }
}
