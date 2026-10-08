<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CouponFactory;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A discount (ADR-0079, spec D-CPN-01): "Rabatt" to the organiser, reached
 * by the buyer through one of its codes. Not a voucher — a coupon has no
 * balance and pays nothing (D-CPN-02); what it cannot use is lost.
 *
 * `name` is the organiser's own label; the buyer sees it beside the code
 * in the cart and in the coupon mail. Limits count `reserved` and `spent`
 * redemptions (`CouponRedemption::scopeCounting()`): `max_uses` across
 * every code, `max_uses_per_person` per payer, and `max_units_per_order`
 * caps how many units one order discounts (target price, percent and
 * amount per unit only — spec §5 rule 6).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $name
 * @property CouponKind $kind
 * @property numeric-string $value
 * @property bool $combinable
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property numeric-string|null $min_order_gross
 * @property int|null $max_uses
 * @property int|null $max_uses_per_person
 * @property int|null $max_units_per_order
 * @property Carbon|null $disabled_at
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Coupon extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CouponFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'name',
        'kind',
        'value',
        'combinable',
        'starts_at',
        'ends_at',
        'min_order_gross',
        'max_uses',
        'max_uses_per_person',
        'max_units_per_order',
        'disabled_at',
        'archived_at',
    ];

    /**
     * @return HasMany<CouponTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(CouponTarget::class);
    }

    /**
     * @return HasMany<CouponAudience, $this>
     */
    public function audiences(): HasMany
    {
        return $this->hasMany(CouponAudience::class);
    }

    /**
     * @return HasMany<CouponCode, $this>
     */
    public function codes(): HasMany
    {
        return $this->hasMany(CouponCode::class);
    }

    /**
     * @return HasMany<CouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    /**
     * Switched on, not archived, started, not yet ended. `ends_at` is
     * exclusive: a coupon ending at noon is no longer usable at noon.
     * Limits are not part of this — they need a count, which is
     * `ValidateCouponCode`'s job.
     */
    public function isUsableAt(CarbonInterface $at): bool
    {
        return $this->disabled_at === null
            && $this->archived_at === null
            && ! $this->starts_at->greaterThan($at)
            && ($this->ends_at === null || $this->ends_at->greaterThan($at));
    }

    /**
     * `isUsableAt()` as a query, for the lists that cannot load every
     * coupon first ("Available for you", "does this brand take codes").
     *
     * @param  Builder<Coupon>  $query
     * @return Builder<Coupon>
     */
    public function scopeUsableAt(Builder $query, CarbonInterface $at): Builder
    {
        $model = $query->getModel();

        return $query
            ->whereNull($model->qualifyColumn('disabled_at'))
            ->whereNull($model->qualifyColumn('archived_at'))
            ->where($model->qualifyColumn('starts_at'), '<=', $at)
            ->where(static fn (Builder $ends): Builder => $ends
                ->whereNull($model->qualifyColumn('ends_at'))
                ->orWhere($model->qualifyColumn('ends_at'), '>', $at));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CouponKind::class,
            'value' => 'decimal:2',
            'combinable' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'min_order_gross' => 'decimal:2',
            'max_uses' => 'integer',
            'max_uses_per_person' => 'integer',
            'max_units_per_order' => 'integer',
            'disabled_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    protected static function newFactory(): CouponFactory
    {
        return CouponFactory::new();
    }
}
