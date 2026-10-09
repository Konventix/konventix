<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CouponCodeFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A code that reaches a coupon (spec §4). Shared when `owner_user_id` is
 * null; personal — bound to one account, never to an e-mail address
 * (D-CPN-07) — when it is set. Stored in one spelling
 * (`normalize()`), unique per brand.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $coupon_id
 * @property string $code
 * @property string|null $owner_user_id
 * @property int|null $max_uses
 * @property Carbon|null $disabled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CouponCode extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CouponCodeFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'coupon_id',
        'code',
        'owner_user_id',
        'max_uses',
        'disabled_at',
    ];

    /**
     * The one spelling a code is stored and looked up in: trimmed, every
     * inner blank removed, uppercase (multibyte-safe). "sommer 24" on a
     * flyer and "SOMMER24" in the cart are the same code.
     */
    public static function normalize(string $code): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $code));
    }

    public function isPersonal(): bool
    {
        return $this->owner_user_id !== null;
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return HasMany<CouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    /**
     * Every write goes through `normalize()`, so the unique index on
     * (`brand_id`, `code`) is the whole duplicate rule.
     *
     * @return Attribute<string, string>
     */
    protected function code(): Attribute
    {
        return Attribute::make(set: static fn (string $value): string => self::normalize($value));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_uses' => 'integer',
            'disabled_at' => 'datetime',
        ];
    }

    protected static function newFactory(): CouponCodeFactory
    {
        return CouponCodeFactory::new();
    }
}
