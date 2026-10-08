<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CouponAudienceFactory;
use Konventix\Commerce\Enums\CouponAudienceRule;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One "who" rule of a coupon (spec D-CPN-06): belongs to, or was checked in
 * at, `event_id` (a plain ULID, ADR-0014). Several rows mean any of them.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $coupon_id
 * @property CouponAudienceRule $rule
 * @property string $event_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CouponAudience extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CouponAudienceFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'coupon_id',
        'rule',
        'event_id',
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
            'rule' => CouponAudienceRule::class,
        ];
    }

    protected static function newFactory(): CouponAudienceFactory
    {
        return CouponAudienceFactory::new();
    }
}
