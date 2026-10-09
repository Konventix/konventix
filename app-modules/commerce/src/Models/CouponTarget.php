<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CouponTargetFactory;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One thing a coupon applies to (spec D-CPN-05). `target_id` is a plain
 * ULID of `kind` (ADR-0014); a target deleted elsewhere simply stops
 * matching and renders as "Unknown (kind · id)" in the console (Task 10).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $coupon_id
 * @property CouponTargetKind $kind
 * @property string $target_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CouponTarget extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CouponTargetFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'coupon_id',
        'kind',
        'target_id',
    ];

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CouponTargetKind::class,
        ];
    }

    protected static function newFactory(): CouponTargetFactory
    {
        return CouponTargetFactory::new();
    }
}
