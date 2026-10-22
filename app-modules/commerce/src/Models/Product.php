<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\ProductFactory;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\PriceDisplay;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * The shop's catalogue entry (ADR-0047, roadmap slice 24) — merch sold
 * independent of a registration. `event_id` is an optional plain ULID
 * (ADR-0014): a product may tie to one edition, e.g. "this year's shirt",
 * but Commerce never reads Event's tables for it — the id is display-only.
 *
 * Stock lives on `ProductVariant`, never here: a product with no size or
 * colour choices still gets exactly one variant (the "implicit" variant,
 * Task 7's `Action`), so every purchasable thing has one stock counter to
 * lock.
 *
 * F5a (D-COM-26, D-COM-33): a product belongs to at most one
 * `ProductCategory`, carries an `age_restriction` mark, may name a
 * pre-order deadline of its own (which beats its category's default) and may
 * carry a deposit per unit (`deposit_gross`, which a variant may override).
 * Tax stays here, on the product. The deposit is entered gross (D-COM-34):
 * it is the amount the buyer pays per unit, VAT included, and the order line
 * derives its net and tax from quantity × gross.
 *
 * F5b (D-COM-21, D-COM-28, ADR-0087): `fulfillment_type` says how the goods
 * reach the buyer — `none` for everything sold before, `pickup_at_event`
 * (which needs `event_id`: the event's pickup point and the buyer's ticket
 * to it), `pickup` at the operator's address, or `shipping` (an enum case
 * only). An order carries exactly one type, so the cart refuses to mix.
 *
 * @property string $id
 * @property string $brand_id
 * @property string|null $category_id
 * @property string|null $event_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $image_media_id
 * @property TaxClass $tax_class
 * @property numeric-string $unit_amount_net
 * @property PriceDisplay $price_display
 * @property AgeRestriction $age_restriction
 * @property Carbon|null $pre_order_deadline_at
 * @property numeric-string|null $deposit_gross per unit, VAT included (D-COM-34)
 * @property FulfillmentType $fulfillment_type
 * @property Carbon|null $published_at
 * @property ProductCategory|null $category the heading, when loaded (`category()`)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Product extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<ProductFactory> */
    use HasFactory, HasUlids;

    /**
     * Explicit defaults, so a freshly created instance can be read under
     * strict models before it is refreshed (see `OrderLine`).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'category_id' => null,
        'age_restriction' => 'none',
        'pre_order_deadline_at' => null,
        'deposit_gross' => null,
        'fulfillment_type' => 'none',
    ];

    protected $fillable = [
        'category_id',
        'event_id',
        'name',
        'slug',
        'description',
        'image_media_id',
        'tax_class',
        'unit_amount_net',
        'price_display',
        'age_restriction',
        'pre_order_deadline_at',
        'deposit_gross',
        'fulfillment_type',
        'published_at',
    ];

    /**
     * Within-module foreign key — a real FK and relation are fine
     * (ADR-0014 only forbids them across module boundaries). Ordered by
     * `position` so the storefront and admin console never need to sort
     * client-side.
     *
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('position');
    }

    /**
     * The category heading this product sits under, or null.
     *
     * Not brand-scoped on purpose: the category is always the product's own
     * brand's (`SaveProduct` guarantees it), and the product is read on the
     * admin host and in queued paths where `BrandScope` hardens to zero rows
     * and a deadline would silently stop applying.
     *
     * @return BelongsTo<ProductCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id')->withoutGlobalScope(BrandScope::class);
    }

    /**
     * The moment ordering this product stops (D-COM-33): its own deadline,
     * else its category's default, else none.
     */
    public function preOrderDeadline(): ?CarbonInterface
    {
        if ($this->pre_order_deadline_at !== null) {
            return $this->pre_order_deadline_at;
        }

        if ($this->category_id === null) {
            return null;
        }

        $this->loadMissing('category');

        return $this->category?->default_pre_order_deadline_at;
    }

    /**
     * Whether the pre-order deadline has passed at `$now`. The deadline
     * instant itself is closed, like the end of a sales window.
     */
    public function preOrderClosed(?CarbonInterface $now = null): bool
    {
        $deadline = $this->preOrderDeadline();

        return $deadline !== null && ($now ?? now())->greaterThanOrEqualTo($deadline);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    /**
     * True when every variant has nothing left. Task 7's implicit-variant
     * rule guarantees a real product always carries at least one variant, so
     * this is never asked to judge an empty set in practice.
     */
    public function isSoldOut(): bool
    {
        return $this->variants->every(fn (ProductVariant $variant): bool => $variant->remaining() === 0);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tax_class' => TaxClass::class,
            'unit_amount_net' => 'decimal:2',
            'price_display' => PriceDisplay::class,
            'age_restriction' => AgeRestriction::class,
            'pre_order_deadline_at' => 'datetime',
            'deposit_gross' => 'decimal:2',
            'fulfillment_type' => FulfillmentType::class,
            'published_at' => 'datetime',
        ];
    }

    protected static function newFactory(): ProductFactory
    {
        return ProductFactory::new();
    }
}
