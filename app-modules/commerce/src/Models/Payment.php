<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Database\Factories\PaymentFactory;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One settlement attempt against an order (ADR-0039). The order stays the
 * authoritative money record (ADR-0006); this row is the attempt that
 * settles it, created `pending` at checkout start and transitioned only by
 * a verified webhook. Unique per `(provider, external_id)` so a replayed
 * notification converges on the same row instead of settling twice.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $order_id
 * @property string|null $settlement_account_id
 * @property string $provider
 * @property PaymentStatus $status
 * @property string $amount
 * @property string $currency
 * @property string|null $external_id
 * @property string|null $provider_transaction_id
 * @property string|null $failure_reason
 * @property PaymentMethod|null $method
 * @property string|null $reference
 * @property string|null $note
 * @property string|null $booked_by_user_id
 * @property Carbon|null $received_at
 * @property Carbon|null $failed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Payment extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<PaymentFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'order_id',
        'settlement_account_id',
        'provider',
        'status',
        'amount',
        'currency',
        'external_id',
        'provider_transaction_id',
        'failure_reason',
        'method',
        'reference',
        'note',
        'booked_by_user_id',
        'received_at',
        'failed_at',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Money that arrived for an order that cannot take it (ADR-0057
     * point 9, #6): the payment succeeded and its order is `cancelled` (or
     * `abandoned`, D-CHK-01) —
     * a PSP success that landed after `ExpireCarts`' checkout-grace sweep
     * had already called the order off.
     *
     * **Not every order that is not `paid`.** A `refunded` order's payment
     * also stays `succeeded`, but that money went back to the payer on
     * purpose (ADR-0037) and is nothing for an operator to apply; listing
     * it beside genuine late money would bury the cases that need a
     * decision. A `payment_reversed` order is a receivable, not unapplied
     * money, and `pending` means the payment is not succeeded at all.
     *
     * `PaymentUnapplied` announces the moment and is emitted under exactly
     * this condition; this scope finds every case, including the ones that
     * predate the event.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeUnapplied(Builder $query): Builder
    {
        return $query
            ->where('status', PaymentStatus::Succeeded)
            ->whereExists(fn (QueryBuilder $orders): QueryBuilder => $orders
                ->select(DB::raw('1'))
                ->from('orders')
                ->whereColumn('orders.id', 'payments.order_id')
                // An abandoned checkout (D-CHK-01) is called off like a
                // cancelled order; money for it is just as unapplied.
                ->whereIn('orders.status', OrderStatus::calledOffValues()));
    }

    public function isSettled(): bool
    {
        return $this->status === PaymentStatus::Succeeded;
    }

    /**
     * Which provider settled each of these orders, keyed by order id: the
     * latest succeeded payment per order (ADR-0046) — the orders console,
     * the order detail and the bookkeeping export all name the money by
     * this same lookup. Escapes BrandScope explicitly (ADR-0010): every
     * caller runs on the operator admin host.
     *
     * `$base` is an already-scoped builder (the console Query's) to run the
     * lookup on; without it the lookup reads every brand.
     *
     * @param  iterable<string>  $orderIds
     * @param  Builder<self>|null  $base
     * @return Collection<string, string>
     */
    public static function latestProviderByOrder(iterable $orderIds, ?Builder $base = null): Collection
    {
        return ($base ?? self::withoutBrandScope())
            ->whereIn('order_id', $orderIds)
            ->where('status', PaymentStatus::Succeeded)
            ->orderByDesc('received_at')
            ->get()
            ->unique('order_id')
            ->pluck('provider', 'order_id');
    }

    /**
     * The booked method of each of these orders' settling payment, keyed by
     * order id (#359): read from the SAME row `latestProviderByOrder` names
     * (the latest succeeded payment), so provider and method never come
     * from two different payments. A succeeded row on a cancelled order is unapplied money
     * (`scopeUnapplied`), not a settlement, so it never names the order's
     * method. Orders with no method booked are absent from the result.
     *
     * @param  iterable<string>  $orderIds
     * @param  Builder<self>|null  $base  an already-scoped builder, as for `latestProviderByOrder`
     * @return Collection<string, PaymentMethod>
     */
    public static function latestMethodByOrder(iterable $orderIds, ?Builder $base = null): Collection
    {
        return ($base ?? self::withoutBrandScope())
            ->whereIn('order_id', $orderIds)
            ->where('status', PaymentStatus::Succeeded)
            ->whereNotExists(fn (QueryBuilder $orders): QueryBuilder => $orders
                ->select(DB::raw('1'))
                ->from('orders')
                ->whereColumn('orders.id', 'payments.order_id')
                ->whereIn('orders.status', OrderStatus::calledOffValues()))
            ->orderByDesc('received_at')
            ->get()
            ->unique('order_id')
            ->filter(fn (self $payment): bool => $payment->method !== null)
            ->mapWithKeys(fn (self $payment): array => [$payment->order_id => $payment->method]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'method' => PaymentMethod::class,
            'amount' => 'decimal:2',
            'received_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    protected static function newFactory(): PaymentFactory
    {
        return PaymentFactory::new();
    }
}
