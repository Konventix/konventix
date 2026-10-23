<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CartLineFactory;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One thing a cart holds — a `ProductVariant`'s stock or a pending
 * registration's spot, distinguished by `kind` (ADR-0047 point 3).
 *
 * `ref_id` is a plain ULID (ADR-0014): for a `Product` line, a
 * `ProductVariant` id (same-module, but kept as a plain column since one
 * column serves two referents depending on `kind`); for a `Registration`
 * line, the settlement request's id. `request_key` is set only for a
 * registration line — a person may hold more than one pending
 * registration at once, so `ref_id` alone cannot dedupe it the way a
 * product line's `ref_id` can (`cart_lines_request_key_unique` is a
 * partial index for exactly this reason).
 *
 * `label`, `unit_amount_net` and `tax_class` are a snapshot taken the
 * moment the line is created — the same discipline `OrderLine` already
 * applies to a settled order, taken one step earlier here. `sale_starts_at`
 * and `sale_ends_at` join that snapshot for a registration line (#218):
 * Commerce never reads Registration's table (ADR-0004), so the window the
 * settlement request declared is kept here for audit — an answer to "what
 * window was this line placed under", read by nobody at render time
 * (whole-branch review finding 11).
 *
 * Like every other column on this line, the window is frozen at creation and
 * nothing refreshes it — an operator extending or shortening a sale
 * afterwards does not reach a line already in a cart. `isOnSale()` therefore
 * answers "was this line's sale open at `$now`, as of what we were told",
 * never "is the type on sale now". Only `PlaceRegistrationLineInCart` acts on
 * it; the checkout deliberately does not (see `PlaceOrderFromCart`).
 *
 * `payment_methods`, `default_payment_method` and `terms_days` (ADR-0091
 * point 5, D-COM-39) are the registration type's choice of payment methods,
 * snapshotted the same way and copied onto the order line at checkout:
 * Commerce never reads the type. A null list allows every account the brand
 * offers and not invoice — every product line, every line of a type without
 * a list, every line from before the columns existed. `allowedPaymentMethods()`
 * is how the offer (#618) reads it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $cart_id
 * @property CartLineKind $kind
 * @property string $ref_id
 * @property string|null $request_key
 * @property string $label
 * @property int $quantity
 * @property numeric-string $unit_amount_net
 * @property numeric-string|null $deposit_gross the deposit per unit, VAT included, when the line was created (D-COM-26, D-COM-34), null for none
 * @property TaxClass $tax_class
 * @property int $position
 * @property Carbon|null $sale_starts_at
 * @property Carbon|null $sale_ends_at
 * @property array<string, mixed>|null $binding_context
 * @property list<string>|null $payment_methods the type's payment methods (ADR-0091), null for no narrowing
 * @property string|null $default_payment_method the type's pre-selected method (ADR-0091), null for none
 * @property int|null $terms_days the type's payment terms in days (ADR-0091), null on a product line
 * @property Carbon|null $removed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CartLine extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CartLineFactory> */
    use HasFactory, HasUlids;

    /**
     * An explicit null rather than an absent attribute, for the reason
     * `OrderLine` gives: `shouldBeStrict()` refuses to read what a freshly
     * made instance never received, and a product line carries no bag.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'binding_context' => null,
        'deposit_gross' => null,
        // ADR-0091: no narrowing, no default, no terms — what a product line
        // carries.
        'payment_methods' => null,
        'default_payment_method' => null,
        'terms_days' => null,
    ];

    protected $fillable = [
        'cart_id',
        'kind',
        'ref_id',
        'request_key',
        'label',
        'quantity',
        'unit_amount_net',
        'deposit_gross',
        'tax_class',
        'position',
        'sale_starts_at',
        'sale_ends_at',
        'binding_context',
        'payment_methods',
        'default_payment_method',
        'terms_days',
        'removed_at',
    ];

    /**
     * The label of this line's deposit line (D-COM-26), in the language of
     * the request that asks: the cart prints it, `CartPricing` hands it to
     * the calculator and the order line keeps it.
     */
    public function depositLabel(): string
    {
        return __('Deposit — :item', ['item' => $this->label]);
    }

    /**
     * The payment methods this line allows (ADR-0091 point 4), or null for
     * no narrowing: every account the brand offers, and not invoice.
     *
     * @return list<string>|null
     */
    public function allowedPaymentMethods(): ?array
    {
        return $this->payment_methods === [] ? null : $this->payment_methods;
    }

    /**
     * Whether this line is inside its undo window (#219): removed from the
     * buyer's point of view, still holding everything it held.
     *
     * A soft-removed line is invisible to `Cart::lines()` and therefore to
     * the page, the totals, the cart badge and the checkout — the only
     * readers are `Cart::removedLines()` (the undo banner),
     * `Actions\RestoreCartLine` and the two Actions that close the window,
     * `Actions\ResolveRemovedCartLines` and `Actions\ExpireCarts`.
     */
    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    /**
     * Whether this line may still be turned into money at `$now` (#218).
     *
     * Both bounds are nullable and null means "no bound", so every product
     * line — which carries neither — is always on sale, and a registration
     * line from a type with no window behaves exactly as it did before the
     * window existed. Start inclusive, end exclusive, matching
     * `RegistrationType::isOnSale()` on the other side of the boundary.
     */
    public function isOnSale(?CarbonInterface $now = null): bool
    {
        $now ??= now();

        if ($this->sale_starts_at !== null && $now->lessThan($this->sale_starts_at)) {
            return false;
        }

        return $this->sale_ends_at === null || $now->lessThan($this->sale_ends_at);
    }

    /**
     * Within-module foreign key — a real FK and relation are fine
     * (ADR-0014 only forbids them across module boundaries).
     *
     * @return BelongsTo<Cart, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CartLineKind::class,
            'quantity' => 'integer',
            'unit_amount_net' => 'decimal:2',
            'deposit_gross' => 'decimal:2',
            'tax_class' => TaxClass::class,
            'position' => 'integer',
            'sale_starts_at' => 'datetime',
            'sale_ends_at' => 'datetime',
            // ADR-0066 D-CPL-06: the settlement request's own scalars,
            // carried to the order line at checkout and interpreted by
            // nothing in this module.
            'binding_context' => 'array',
            // ADR-0091: the type's methods, snapshotted from the settlement
            // request; null for no narrowing.
            'payment_methods' => 'array',
            'terms_days' => 'integer',
            // #219: set while the line sits in its undo window, null for
            // every line that is simply in the cart.
            'removed_at' => 'datetime',
        ];
    }

    protected static function newFactory(): CartLineFactory
    {
        return CartLineFactory::new();
    }
}
