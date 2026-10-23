<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\OrderLineFactory;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One line of an order — the settlement-time snapshot of what was charged
 * (ADR-0017): declared class, *resolved* rate, computed amounts. The order
 * records what was charged; the registration type records only what was
 * offered. Nothing here is ever recomputed after the fact — the invoice
 * document's XML is built from these rows (ADR-0031).
 *
 * `settles_kind`/`settles_ref` are the per-line counterpart of `Order`'s
 * own `settles_type`/`settles_id` (ADR-0047): a cart checkout produces one
 * order whose lines settle a mix of products and registrations, so the
 * "what does this line pay for" reference has to live per line rather than
 * once per order. Both are nullable plain ULIDs (ADR-0014) — Task 11
 * writes them; a pre-cart order line, like every order Commerce created
 * before this task, carries neither.
 *
 * `discount_net` (ADR-0079) is what coupons took off this line; `unit_amount_net`
 * stays the list price and `line_net = round(unit × quantity) − discount_net` is
 * what was charged. Per-coupon rows are `OrderLineDiscount`.
 *
 * F5b (D-COM-24, ADR-0087): a goods line of a pickup order carries a
 * `fulfillment_status` — `paid` once the order is paid, then `prepared`,
 * then `handed_over` — and `handed_over_quantity`, the units that already
 * left (a partial handover keeps the line `prepared`). Only Commerce's own
 * Actions move it (`MarkLinePrepared`, `HandOverLines`); every other line
 * keeps `null`.
 *
 * `payment_methods`, `default_payment_method` and `terms_days` (ADR-0091
 * point 5) are the registration type's choice as its cart line held it,
 * copied by `PlaceOrderFromCart`, so the pay pages of an existing order can
 * offer what the checkout offered (#618). A direct order — an invoice-only
 * type's, whose route is its invoice (ADR-0080 point 2, ADR-0081 point 1) —
 * and every product or deposit line carry none: null is no narrowing.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $order_id
 * @property int $position
 * @property string $label
 * @property string|null $settles_kind
 * @property string|null $settles_ref
 * @property int $quantity
 * @property numeric-string $unit_amount_net
 * @property numeric-string $discount_net
 * @property TaxClass $tax_class
 * @property numeric-string $tax_rate
 * @property numeric-string $line_net
 * @property numeric-string $line_tax
 * @property numeric-string $line_gross
 * @property array<string, mixed>|null $binding_context
 * @property list<string>|null $payment_methods the type's payment methods from the cart line (ADR-0091), null for no narrowing
 * @property string|null $default_payment_method the type's pre-selected method (ADR-0091), null for none
 * @property int|null $terms_days the type's payment terms in days (ADR-0091), null where no type said
 * @property int $stock_released units an operator put back into stock on cancel/refund (#190)
 * @property FulfillmentStatus|null $fulfillment_status
 * @property int $handed_over_quantity
 * @property Carbon|null $prepared_at
 * @property Carbon|null $handed_over_at the latest handover of any of its units
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OrderLine extends Model
{
    use BelongsToBrand;

    /**
     * `settles_kind` of a deposit (Pfand) line (D-COM-26): the line Commerce
     * adds beside a goods line whose variant carries a deposit, at the goods'
     * tax class. Its `settles_ref` is the variant id the goods line carries
     * too, so the pair is found by `(order_id, settles_ref)` — a cart holds
     * one line per variant, hence one deposit line per variant and order.
     * Registration ignores every kind but its own; nothing here is stock.
     */
    public const string KIND_DEPOSIT = 'deposit';

    /**
     * The units of a line an operator may still put back into stock, as SQL
     * (#190, #597): what was sold, less what was handed over — those units
     * left with the buyer, and putting them back would sell them twice —
     * less what was already put back. {@see stockReleasable()} is the same
     * rule on a loaded row.
     */
    public const string STOCK_RELEASABLE_SQL = '(quantity - handed_over_quantity - stock_released)';

    /** @use HasFactory<OrderLineFactory> */
    use HasFactory, HasUlids;

    /**
     * An explicit null rather than an absent attribute: `shouldBeStrict()`
     * refuses to read an attribute a freshly made instance never received,
     * and every line placed by a path that carries no bag — every product
     * line, and every registration line from before ADR-0066 — names none.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'binding_context' => null,
        // ADR-0091: copied from the cart line at checkout; null — no
        // narrowing — on every other line.
        'payment_methods' => null,
        'default_payment_method' => null,
        'terms_days' => null,
        'stock_released' => 0,
        // ADR-0079: undiscounted unless a coupon says otherwise — and
        // readable straight after a create that never named it (strict
        // models).
        'discount_net' => '0.00',
        // F5b: nothing to hand over unless the order's payment says so.
        'fulfillment_status' => null,
        'handed_over_quantity' => 0,
        'prepared_at' => null,
        'handed_over_at' => null,
    ];

    protected $fillable = [
        'order_id',
        'position',
        'label',
        'settles_kind',
        'settles_ref',
        'quantity',
        'unit_amount_net',
        'discount_net',
        'tax_class',
        'tax_rate',
        'line_net',
        'line_tax',
        'line_gross',
        'binding_context',
        'payment_methods',
        'default_payment_method',
        'terms_days',
    ];

    /**
     * Within-module foreign key — a real FK and relation are fine
     * (ADR-0014 only forbids them across module boundaries).
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
     * Units of this line that may still go back into stock (#190, #597):
     * never the handed-over ones (F5b, `handed_over_quantity`), never the
     * ones already put back. Callers check that the line is a product line.
     */
    public function stockReleasable(): int
    {
        return max(0, $this->quantity - $this->handed_over_quantity - $this->stock_released);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'integer',
            'stock_released' => 'integer',
            'fulfillment_status' => FulfillmentStatus::class,
            'handed_over_quantity' => 'integer',
            'prepared_at' => 'datetime',
            'handed_over_at' => 'datetime',
            'tax_class' => TaxClass::class,
            'unit_amount_net' => 'decimal:2',
            'discount_net' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'line_net' => 'decimal:2',
            'line_tax' => 'decimal:2',
            'line_gross' => 'decimal:2',
            // ADR-0066 D-CPL-06: the settlement request's own scalars, cast
            // back to an array and read by nobody in this module. Commerce
            // carries it; Compliance is the only module that knows what any
            // of its keys mean.
            'binding_context' => 'array',
            // ADR-0091: the type's methods as the cart line held them.
            'payment_methods' => 'array',
            'terms_days' => 'integer',
        ];
    }

    protected static function newFactory(): OrderLineFactory
    {
        return OrderLineFactory::new();
    }
}
