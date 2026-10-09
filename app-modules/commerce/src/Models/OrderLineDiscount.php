<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\OrderLineDiscountFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * What one redemption took off one order line (D-CPN-09). The line's own
 * `discount_net` is the sum of its rows here; documents print one
 * "− Rabatt (CODE)" row per row here (Task 8).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $order_line_id
 * @property string $coupon_redemption_id
 * @property numeric-string $discount_net
 * @property numeric-string $discount_gross
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OrderLineDiscount extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<OrderLineDiscountFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'order_line_id',
        'coupon_redemption_id',
        'discount_net',
        'discount_gross',
    ];

    /**
     * @return BelongsTo<OrderLine, $this>
     */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class);
    }

    /**
     * @return BelongsTo<CouponRedemption, $this>
     */
    public function redemption(): BelongsTo
    {
        return $this->belongsTo(CouponRedemption::class, 'coupon_redemption_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'discount_net' => 'decimal:2',
            'discount_gross' => 'decimal:2',
        ];
    }

    protected static function newFactory(): OrderLineDiscountFactory
    {
        return OrderLineDiscountFactory::new();
    }
}
