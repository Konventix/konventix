<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Database\Factories\OrderFactory;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * The authoritative record of what was ordered, at what price, with which
 * tax treatment, in which currency (ADR-0006, SPEC.md "Owns" — `Order`) —
 * never a mirror of a payment provider's state.
 *
 * `settles_type`/`settles_id` reference what the order settles — a
 * registration, a resource booking, a shop item — by plain ULID, never an
 * Eloquent relation (ADR-0006, ADR-0014): Commerce never touches another
 * module's models. `settles_type` is a short domain string
 * ("registration", "resource_booking", ...), not a PHP class-string —
 * keeping it independent of any other module's namespace, unlike Laravel's
 * usual polymorphic-relation convention.
 *
 * Per ADR-0026, a `settlement: free` `Registration` never causes a row here
 * to exist at all — Commerce stays dormant until something needs to be paid.
 *
 * `payer_user_id` is the person who owes this order — named by whoever
 * requested settlement (ADR-0044), a plain user ULID, never a relation.
 * Everything that answers "what does this person owe" filters on it.
 *
 * `billing_party` is who an invoice for this order would address (ADR-0048)
 * — a point-in-time snapshot at order placement, the same shape
 * `IssueInvoice` copies onto the invoice itself. Null on an order placed
 * before ADR-0048, or one an operator books manually with no billing
 * information: `IssueInvoiceOnOrderPaid` treats that as nothing to issue,
 * not an error.
 *
 * `first_failed_attempt_at` is when a payment against this order was first
 * refused — stamped once by `RecordPaymentFailure` and never moved
 * (operator decision D-0.8.2-4, #249). It is the moment the two release
 * valves of #231 count from in `Settlement\HostedPaymentProbe`, so an
 * order placed weeks before its payer's first failed attempt is no longer
 * cancelled the first time a provider cannot answer for it. Null where no
 * attempt ever failed, and on every row written before the column existed.
 *
 * `legacy_source`/`legacy_reference` mark a sale settled outside this
 * instance and copied in by hand — an Eventula purchase (#295, ADR-0058).
 * `legacy_source` names the system ("eventula"), `legacy_reference` that
 * system's own identifier for the sale. Such an order is historical: it
 * never draws a number from the gapless invoice series (ADR-0031), which
 * begins with the first Konventix sale — `IssueInvoiceOnOrderPaid` skips
 * it and `IssueInvoice` refuses it. Null on every order Konventix took.
 *
 * `fulfillment_type` is the order's one way of handing over its goods
 * (F5b, D-COM-21, ADR-0087) — `none` for every order placed before and every
 * order of tickets. A `pickup_at_event` order is bound to its event
 * (`event_id`, the product's event) and to the ticket the buyer held at
 * checkout (`admission_id`, `TicketHolding::admissionIdFor()`, ADR-0085) —
 * a plain ULID, shown as a hint at the handover and never locked
 * (D-COM-23). The pickup point is the event's, resolved when read
 * (`Fulfillment\PickupPoints`), never stored here.
 *
 * `pickup_code` (F5c, D-COM-22, ADR-0087 point 5) is the opaque `XXXX-XXXX`
 * code of a paid order that has goods to collect, drawn by
 * `Fulfillment\PickupCodes` in the transaction that marks the order paid —
 * null before that and for every order with nothing to collect. Whoever
 * shows it collects (D-COM-23). `pickup_reminder_sent_at` is when the
 * reminder of the day before the event went out (D-COM-32); once set, no
 * sweep sends another.
 *
 * `abandoned_at` is when the order ended as an abandoned checkout
 * (`OrderStatus::Abandoned`, D-CHK-01, ADR-0094) — stamped by the
 * checkout-grace sweep or by `commerce:reclassify-abandoned-orders`, and the
 * clock `commerce:purge-abandoned-checkouts` deletes it by thirty days
 * later (D-CHK-06). Null on every other order.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $settles_type
 * @property string $settles_id
 * @property string|null $event_id
 * @property string $request_key
 * @property string|null $payer_user_id
 * @property BillingPartyData|null $billing_party
 * @property OrderStatus $status
 * @property string $currency
 * @property numeric-string $total_net
 * @property numeric-string $total_tax
 * @property numeric-string $total_gross
 * @property TaxTreatment $tax_treatment
 * @property string $price_display
 * @property Carbon|null $paid_at
 * @property CarbonInterface|null $settlement_due_on
 * @property Carbon|null $settlement_reminded_at
 * @property Carbon|null $settlement_confirmation_sent_at
 * @property Carbon|null $first_failed_attempt_at
 * @property string|null $stock_note operator hint left by the unpaid-reversal sweep (#190)
 * @property string|null $legacy_source
 * @property string|null $legacy_reference
 * @property FulfillmentType $fulfillment_type
 * @property string|null $admission_id
 * @property string|null $pickup_code
 * @property Carbon|null $pickup_reminder_sent_at
 * @property CarbonInterface|null $abandoned_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Order extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<OrderFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'settles_type',
        'settles_id',
        'event_id',
        'request_key',
        'payer_user_id',
        'billing_party',
        'status',
        'currency',
        'total_net',
        'total_tax',
        'total_gross',
        'tax_treatment',
        'price_display',
        'paid_at',
        'legacy_source',
        'legacy_reference',
        'fulfillment_type',
        'admission_id',
    ];

    /**
     * Readable straight after a create that never named them (strict models,
     * see `OrderLine`): every order that is not a pickup order says `none`.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'fulfillment_type' => 'none',
        'admission_id' => null,
        'pickup_code' => null,
        'pickup_reminder_sent_at' => null,
        'abandoned_at' => null,
    ];

    /**
     * Whether this sale was settled outside this instance (#295) — see
     * the class docblock.
     */
    public function isLegacy(): bool
    {
        return $this->legacy_source !== null;
    }

    /**
     * Whether this order waits for a person to book its money (ADR-0071):
     * at least one `pending` payment on a deferred provider. Any row, not
     * only the latest — a payer who chose a transfer and then abandoned a
     * card attempt may still transfer, and no sweep may cancel that order
     * in between.
     *
     * The subquery names `orders.id`, so it works from any query whose
     * outer table is `orders` — the sweeps' raw `from('orders')` included.
     *
     * @return Closure(QueryBuilder): QueryBuilder
     */
    public static function pendingDeferredPaymentExists(): Closure
    {
        return static fn (QueryBuilder $payments): QueryBuilder => $payments
            ->select(DB::raw('1'))
            ->from('payments')
            ->whereColumn('payments.order_id', 'orders.id')
            ->where('payments.status', PaymentStatus::Pending->value)
            ->whereIn('payments.provider', SettlementAccount::DEFERRED_PROVIDERS);
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeAwaitingDeferredSettlement(Builder $query): Builder
    {
        return $query->whereExists(self::pendingDeferredPaymentExists());
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeNotAwaitingDeferredSettlement(Builder $query): Builder
    {
        return $query->whereNotExists(self::pendingDeferredPaymentExists());
    }

    /**
     * ADR-0081: whether this order's route waits for a person — a pending
     * payment on a person-settled provider. Same shape as
     * `pendingDeferredPaymentExists()`.
     *
     * @return Closure(QueryBuilder): QueryBuilder
     */
    public static function personSettledPaymentExists(): Closure
    {
        return static fn (QueryBuilder $payments): QueryBuilder => $payments
            ->select(DB::raw('1'))
            ->from('payments')
            ->whereColumn('payments.order_id', 'orders.id')
            ->where('payments.status', PaymentStatus::Pending->value)
            ->whereIn('payments.provider', SettlementAccount::PERSON_SETTLED_PROVIDERS);
    }

    /**
     * ADR-0081's one clock rule: a pending order is on the clock exactly when
     * it has no open person-settled payment and no invoice. Read by both
     * sweeps; never by brand configuration.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeOnTheClock(Builder $query): Builder
    {
        return $query
            ->where('status', OrderStatus::Pending)
            ->whereNotExists(self::personSettledPaymentExists())
            ->whereNotExists(self::invoiceExists());
    }

    /**
     * Whether the order holds an invoice — its route, where it is the only
     * thing that settles it (ADR-0081 point 1; an invoice type, or an invoice
     * chosen at checkout, #619). Same shape as `personSettledPaymentExists()`.
     *
     * @return Closure(QueryBuilder): QueryBuilder
     */
    public static function invoiceExists(): Closure
    {
        return static fn (QueryBuilder $invoices): QueryBuilder => $invoices
            ->select(DB::raw('1'))
            ->from('invoices')
            ->whereColumn('invoices.order_id', 'orders.id');
    }

    public function hasInvoice(): bool
    {
        return Invoice::withoutBrandScope()->where('order_id', $this->getKey())->exists();
    }

    public function pendingPersonSettledPayment(): ?Payment
    {
        return Payment::withoutBrandScope()
            ->where('order_id', $this->getKey())
            ->where('status', PaymentStatus::Pending)
            ->whereIn('provider', SettlementAccount::PERSON_SETTLED_PROVIDERS)
            ->latest('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Whether the pending deferred payment is a bank transfer (#359): the
     * only kind a payer is reminded of or given more time for.
     */
    public function awaitsBankTransfer(): bool
    {
        return $this->pendingDeferredPayment()?->provider === SettlementAccount::PROVIDER_BANK_TRANSFER;
    }

    /**
     * The pending deferred payment this order waits on, newest first, or
     * null. Escapes BrandScope (ADR-0010): sweeps, gauges and console
     * requests run without a resolved brand.
     */
    public function pendingDeferredPayment(): ?Payment
    {
        return Payment::withoutBrandScope()
            ->where('order_id', $this->getKey())
            ->where('status', PaymentStatus::Pending)
            ->whereIn('provider', SettlementAccount::DEFERRED_PROVIDERS)
            ->latest('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Whether every line is known to settle goods, a product or its deposit
     * (#703). A line that names no kind, or a registration, is not goods; an
     * order without lines is not either. Read through the loaded `lines`
     * relation, so the caller decides what is eager-loaded.
     */
    public function holdsOnlyGoods(): bool
    {
        return $this->lines->isNotEmpty() && $this->lines->every(
            fn (OrderLine $line): bool => in_array($line->settles_kind, [CartLineKind::Product->value, OrderLine::KIND_DEPOSIT], true),
        );
    }

    /**
     * @return HasMany<OrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('position');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'billing_party' => BillingPartyData::class,
            'status' => OrderStatus::class,
            'total_net' => 'decimal:2',
            'total_tax' => 'decimal:2',
            'total_gross' => 'decimal:2',
            'tax_treatment' => TaxTreatment::class,
            'paid_at' => 'datetime',
            'settlement_due_on' => 'date',
            'settlement_reminded_at' => 'datetime',
            'settlement_confirmation_sent_at' => 'datetime',
            'first_failed_attempt_at' => 'datetime',
            'fulfillment_type' => FulfillmentType::class,
            'pickup_reminder_sent_at' => 'datetime',
            'abandoned_at' => 'datetime',
        ];
    }

    protected static function newFactory(): OrderFactory
    {
        return OrderFactory::new();
    }
}
