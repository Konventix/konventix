<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CartCouponCodeFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A code the buyer applied to their cart (spec §6), in the order they
 * applied it (`position` — the pricer's within-kind order, spec §5 rule 1).
 * Re-validated on every render; `CartPricing` deletes the row of a code
 * that went invalid. Nothing is reserved yet: that happens at checkout.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $cart_id
 * @property string $coupon_code_id
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CartCouponCode extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CartCouponCodeFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'cart_id',
        'coupon_code_id',
        'position',
    ];

    /**
     * @return BelongsTo<Cart, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    /**
     * @return BelongsTo<CouponCode, $this>
     */
    public function couponCode(): BelongsTo
    {
        return $this->belongsTo(CouponCode::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    protected static function newFactory(): CartCouponCodeFactory
    {
        return CartCouponCodeFactory::new();
    }
}
