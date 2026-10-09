<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;

/**
 * The one read of an order's allowances with their codes. Escapes
 * BrandScope explicitly (ADR-0010): documents render in a worker, Stripe
 * runs where no brand host exists, and the console has none either — every
 * caller narrows by brand itself.
 */
final class LineDiscounts
{
    /**
     * The joined read every surface shares; the console's
     * `OrderLineDiscountsQuery` (Task 8) narrows this to its brands.
     *
     * @return Builder<OrderLineDiscount>
     */
    public static function rowsQuery(): Builder
    {
        return OrderLineDiscount::withoutBrandScope()
            ->join('coupon_redemptions', 'coupon_redemptions.id', '=', 'order_line_discounts.coupon_redemption_id')
            ->join('coupon_codes', 'coupon_codes.id', '=', 'coupon_redemptions.coupon_code_id')
            ->select([
                'order_line_discounts.order_line_id',
                'order_line_discounts.coupon_redemption_id',
                'order_line_discounts.discount_net',
                'order_line_discounts.discount_gross',
                'coupon_codes.code',
            ])
            ->orderBy('order_line_discounts.coupon_redemption_id')
            ->orderBy('order_line_discounts.order_line_id');
    }

    public function forOrder(Order $order): OrderDiscounts
    {
        return OrderDiscounts::ofRows(self::rowsQuery()
            ->where('order_line_discounts.brand_id', $order->brand_id)
            ->whereIn('order_line_discounts.order_line_id', OrderLine::withoutBrandScope()
                ->where('order_id', $order->getKey())
                ->select('id'))
            ->get());
    }

    /**
     * @param  list<string>  $orderLineIds
     */
    public function forLines(string $brandId, array $orderLineIds): OrderDiscounts
    {
        if ($orderLineIds === []) {
            return new OrderDiscounts([]);
        }

        return OrderDiscounts::ofRows(self::rowsQuery()
            ->where('order_line_discounts.brand_id', $brandId)
            ->whereIn('order_line_discounts.order_line_id', $orderLineIds)
            ->get());
    }
}
