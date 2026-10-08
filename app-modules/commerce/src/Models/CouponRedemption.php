<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CouponRedemptionFactory;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One use of a coupon (spec §7): reserved at checkout placement (or at an
 * invoice-type submission, keyed by `registration_id` / `waitlist_entry_id`
 * until an order exists), spent on `OrderPaid`, released when the money
 * never came or went back. A released row stays — the audit trail and the
 * order keep it (§147 AO).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $coupon_id
 * @property string $coupon_code_id
 * @property string $payer_user_id
 * @property CouponRedemptionState $state
 * @property string|null $order_id
 * @property string|null $registration_id
 * @property string|null $waitlist_entry_id
 * @property numeric-string $discount_net
 * @property numeric-string $discount_gross
 * @property string $currency
 * @property string|null $released_reason
 * @property string|null $released_by_user_id
 * @property Carbon|null $spent_at
 * @property Carbon|null $released_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CouponRedemption extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CouponRedemptionFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'coupon_id',
        'coupon_code_id',
        'payer_user_id',
        'state',
        'order_id',
        'registration_id',
        'waitlist_entry_id',
        'discount_net',
        'discount_gross',
        'currency',
        'released_reason',
        'released_by_user_id',
        'spent_at',
        'released_at',
    ];

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return BelongsTo<CouponCode, $this>
     */
    public function couponCode(): BelongsTo
    {
        return $this->belongsTo(CouponCode::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The uses every limit counts: reserved and spent (spec §5).
     *
     * @param  Builder<CouponRedemption>  $query
     * @return Builder<CouponRedemption>
     */
    public function scopeCounting(Builder $query): Builder
    {
        return $query->whereIn($query->getModel()->qualifyColumn('state'), [
            CouponRedemptionState::Reserved->value,
            CouponRedemptionState::Spent->value,
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => CouponRedemptionState::class,
            'discount_net' => 'decimal:2',
            'discount_gross' => 'decimal:2',
            'spent_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    protected static function newFactory(): CouponRedemptionFactory
    {
        return CouponRedemptionFactory::new();
    }
}
