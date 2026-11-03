<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\AsksThePspBeforeCancelling;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CartExpired;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\CartLineRemoved;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Commerce\Settlement\HostedPaymentProbe;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Two sweeps over `expires_at`, both scheduled `commerce:expire-carts`
 * every fifteen minutes across all brands (`withoutBrandScope()`
 * deliberately, one transaction per cart so one bad row never blocks the
 * rest — mirroring `Registration\Actions\ExpireWaitlistOffers` exactly).
 *
 * **The shopping pass** (ADR-0047, Task 9): an `open` cart past its
 * twenty-minute `Cart::LIFETIME_MINUTES` reservation — nobody checked out,
 * so every line's hold is given back.
 *
 * **The checkout-grace pass** (ADR-0047 point 4, Task 11 fix round 1): a
 * `checked_out` cart past its sixty-minute `Cart::CHECKOUT_GRACE_MINUTES`
 * window whose order is still `pending` — a payer who closed the PSP tab,
 * or whose hosted session simply expired, without either the webhook or a
 * return visit ever landing. Both passes release the same way (product
 * stock silently, a registration line's hold via `CartLineExpired`), but
 * this one also cancels the order first: nothing may claim a checked-out
 * cart's stock and registration lines forever just because a payment never
 * arrived. A cart whose order is already `paid` is *never* selected by
 * this pass, however long it has sat `checked_out` — see `handleGraced()` —
 * and neither is one whose order waits for a person (ADR-0081) or is paid by
 * invoice (#619): the order's route took it off the clock.
 *
 * Cancelling here sets `Order.status` directly (there is no `CancelOrder`
 * Action and no `cancelled_at` column to fill). Like every other canceller
 * the sweep then reports it, after commit: `OrderCancelled` and one
 * `OrderLineCancelled` per line that sells something (#438), so whatever
 * hangs on an order (a coupon's redemption) is released on the one shape.
 * Registration is still handled through `CartLineExpired` only; its
 * `OrderLineCancelled` listener maps just `reversal_unpaid`,
 * `order_refunded` and `cancelled_unpaid`, so neither reason below reaches
 * it.
 *
 * **Abandoned or cancelled (D-CHK-01, ADR-0094, #649).** An order that never
 * was more than a payer on a payment page — no money, no document, no
 * booking, every hosted attempt ended for an abandon reason or still open —
 * ends `OrderStatus::Abandoned` with `abandoned_at` stamped, and both events
 * carry reason `checkout_abandoned` (`Orders\AbandonedCheckouts`). Anything
 * else — a real payment failure, a valve that fired because the provider
 * could not be asked or said money was travelling — ends `Cancelled` with
 * `payment_window_expired`, as before. Either way the coupon use, the
 * stock and the registration line are released the same way.
 *
 * **The provider is asked first (#231).** Before an order with an open
 * hosted payment is called off, `HostedPaymentProbe` asks the PSP what
 * became of the session: money at the provider is booked through the
 * ordinary `RecordPaymentSuccess` instead of being cancelled, and a
 * provider that cannot answer this run keeps its order until the next one.
 * On DEV a paid Stripe session whose webhook never arrived was cancelled by
 * this sweep four seconds after the hourly reconciliation had missed it,
 * and the buyer was mailed about it while the money sat at Stripe. One
 * question per candidate order, outside the row lock — a network call must
 * never be made while holding one.
 *
 * A PSP success that lands *after* this sweep has cancelled anyway is still
 * refused by `RecordPaymentSuccess::settleOrder()`'s not-pending guard and
 * recorded as unapplied money (ADR-0057 point 9, #6), which the operator
 * can now refund from the console.
 */
final class ExpireCarts implements AuthorizesRows, AuthorizingAction
{
    use AsksThePspBeforeCancelling;

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    /**
     * A sweep over every brand: nobody asks for it by hand, the scheduler
     * does, as `commerce:expire-carts`.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function __construct(
        private readonly HostedPaymentProbe $probe,
        private readonly RecordPaymentSuccess $recordSuccess,
    ) {}

    public function handle(): int
    {
        // Opens the run's provider-call budget (#231, fix round 1): a slow
        // PSP must not turn one scheduled command into hundreds of
        // sequential HTTP calls.
        $this->startSweepRun();

        return $this->expireOpenCarts() + $this->expireCheckedOutCarts();
    }

    /**
     * The original sweep (Task 9): every `open` cart past `expires_at`.
     */
    private function expireOpenCarts(): int
    {
        $expired = 0;

        /** @var list<Cart> $carts */
        $carts = Cart::withoutBrandScope()
            ->open()
            ->where('expires_at', '<=', now())
            ->get()
            ->all();

        foreach ($carts as $cart) {
            $handled = DB::transaction(function () use ($cart): bool {
                // Re-read under the lock (finding 3): between the query and
                // here the shopper may have added a line, and every cart
                // write pushes `expires_at` forward. Releasing the hold then
                // would take the stock out from under someone who is still
                // shopping.
                $locked = Cart::withoutBrandScope()->whereKey($cart->getKey())->lockForUpdate()->first();

                if ($locked === null || $locked->status !== CartStatus::Open || $locked->expires_at->isFuture()) {
                    return false;
                }

                $this->releaseCartLines($locked);

                $locked->forceFill(['status' => CartStatus::Expired])->save();

                event(new CartExpired(
                    cartId: $locked->getKey(),
                    brandId: $locked->brand_id,
                    payerUserId: $locked->payer_user_id,
                    expiredAt: now()->toIso8601String(),
                ));

                return true;
            });

            if ($handled) {
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * The grace-window sweep (Task 11 fix round 1): every `checked_out`
     * cart past `expires_at` whose order is still `pending`. Pre-filtered
     * at the query level to a `pending` order's cart only, via a raw
     * subquery on `orders` rather than an Eloquent relation (`Cart` keeps
     * `checked_out_order_id` a plain ULID, same-module FK or not, per its
     * own docblock) — a `paid` cart's row is never even fetched, let alone
     * touched, so "left alone forever" holds without relying on this
     * method never running again.
     */
    private function expireCheckedOutCarts(): int
    {
        $expired = 0;

        /** @var list<Cart> $carts */
        $carts = Cart::withoutBrandScope()
            ->where('status', CartStatus::CheckedOut)
            ->where('expires_at', '<=', now())
            ->whereIn('checked_out_order_id', function ($query): void {
                $query->select('id')->from('orders')
                    ->where('status', OrderStatus::Pending->value)
                    // ADR-0081: an order waiting for a person holds its lines
                    // until a person books or cancels it — and so does one
                    // whose route is its invoice (#619): the dunning ladder
                    // chases it, no clock ends it.
                    ->whereNotExists(Order::personSettledPaymentExists())
                    ->whereNotExists(Order::invoiceExists());
            })
            // Oldest first, like the registration sweep (fix round 3, review
            // F-5). Unordered, Postgres tends to return the same rows in the
            // same order every run, so during an outage a backlog larger than
            // the probe budget would starve the same tail run after run —
            // holding its stock and its registration lines long past their
            // own grace without ever being asked about.
            ->orderBy('id')
            ->get()
            ->all();

        foreach ($carts as $cart) {
            $order = $cart->checked_out_order_id === null
                ? null
                : Order::withoutBrandScope()->find($cart->checked_out_order_id);

            // Asked before the transaction, never inside it: this is a
            // network call, and holding a row lock across one would let a
            // provider's latency block whatever else touches the order. A
            // cart without an order has nothing to ask about and is swept as
            // it always was.
            if ($order !== null && ! $this->providerSaysThisOrderMayBeCancelled($order, 'Cart sweep')) {
                continue;
            }

            /** @var list<object>|null $cancellations */
            $cancellations = DB::transaction(function () use ($cart): ?array {
                if ($cart->checked_out_order_id === null) {
                    return null;
                }

                // The cart under its own lock first (finding 3).
                // `PlaceOrderFromCart` reuses a checked-out cart's still
                // pending order and pushes `expires_at` a fresh grace
                // forward on every new attempt, so a payer who pressed "pay
                // again" between the query above and this transaction — the
                // moment a hold expires is exactly when they come back — was
                // cancelled mid-attempt, and this branch now makes a
                // synchronous provider call inside that window. The probe
                // does not save them: the session they are looking at
                // answers `open`/`unpaid`, which is `NotPaid`.
                $locked = Cart::withoutBrandScope()->whereKey($cart->getKey())->lockForUpdate()->first();

                if ($locked === null || $locked->status !== CartStatus::CheckedOut || $locked->expires_at->isFuture()) {
                    return null;
                }

                $order = Order::withoutBrandScope()
                    ->whereKey($locked->checked_out_order_id)
                    ->lockForUpdate()
                    ->first();

                // Re-checked under lock: the pre-filter above is not
                // itself atomic with this transaction, and a payment may
                // have succeeded (or another sweep run may have already
                // cancelled it) between the query and this lock.
                if ($order === null || $order->status !== OrderStatus::Pending || $order->pendingPersonSettledPayment() !== null || $order->hasInvoice()) {
                    return null;
                }

                // No `CancelOrder` Action exists and `Order` has no
                // `cancelled_at` column (see class docblock) — set
                // directly, the same way the sweep's other transitions do.
                // D-CHK-01: an abandoned checkout ends as one; an order whose
                // release valve fired (#231) is a case an operator is told
                // about and stays an ordinary cancellation.
                $abandoned = ! isset($this->valveFired[$order->id]) && AbandonedCheckouts::qualifies($order);

                $order->forceFill($abandoned
                    ? ['status' => OrderStatus::Abandoned, 'abandoned_at' => now()]
                    : ['status' => OrderStatus::Cancelled])->save();

                $this->releaseCartLines($locked);

                $locked->forceFill(['status' => CartStatus::Expired])->save();

                event(new CartExpired(
                    cartId: $locked->getKey(),
                    brandId: $locked->brand_id,
                    payerUserId: $locked->payer_user_id,
                    expiredAt: now()->toIso8601String(),
                ));

                return $this->cancellationEvents($order, $abandoned ? AbandonedCheckouts::REASON : ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED);
            });

            $handled = $cancellations !== null;

            foreach ($cancellations ?? [] as $event) {
                event($event);
            }

            if ($handled) {
                $expired++;

                // The valve's operator notice, once the cancellation is
                // committed and not before (fix round 3, review F-4): the
                // transaction above gives up if a late webhook settled the
                // order under the lock, and nobody may be told about a
                // cancellation that then did not happen.
                if ($order !== null) {
                    $this->reportCancellation($order, 'Cart sweep');
                }
            }
        }

        return $expired;
    }

    /**
     * The order's cancellation as every other canceller reports it: the
     * order, then one event per line that sells something. Built inside the
     * transaction, dispatched by the caller once it has committed.
     *
     * @param  string  $reasonCode  `checkout_abandoned` or `payment_window_expired` (D-CHK-01)
     * @return list<object>
     */
    private function cancellationEvents(Order $order, string $reasonCode): array
    {
        $cancelledAt = now()->toIso8601String();

        $events = [new OrderCancelled(
            orderId: $order->id,
            brandId: $order->brand_id,
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            cancelledByUserId: null,
            reasonCode: $reasonCode,
            creditNoteId: null,
            cancelledAt: $cancelledAt,
        )];

        $lines = OrderLine::withoutBrandScope()
            ->where('order_id', $order->id)
            ->whereNotNull('settles_kind')
            ->whereNotNull('settles_ref')
            ->orderBy('position')
            ->get();

        foreach ($lines as $line) {
            $events[] = new OrderLineCancelled(
                orderId: $order->id,
                brandId: $order->brand_id,
                kind: (string) $line->settles_kind,
                refId: (string) $line->settles_ref,
                orderRequestKey: $order->request_key,
                reasonCode: $reasonCode,
                cancelledByUserId: null,
                cancelledAt: $cancelledAt,
            );
        }

        return $events;
    }

    /**
     * Shared by both passes: a product line's stock is released silently;
     * a registration line emits `CartLineExpired` so Registration can
     * cancel the still-pending registration it was holding.
     *
     * **A line inside #219's undo window emits `CartLineRemoved` instead.**
     * This is the sweep that owns the clock the window rides on: the buyer
     * removed the line, never put it back, and the hold they had to change
     * their mind has now run out — so the removal becomes final here, with
     * the reason that says what actually happened. No second schedule was
     * added for it; the cart's own `expires_at` is the window's deadline
     * and this sweep is what already reads it. The event carries the line's
     * `removed_at`, the moment the buyer pressed the button.
     *
     * **Both reads are ordered (#233).** The lines come back in `position`
     * order, the one `Cart::lines()` declares — this raw query bypasses the
     * relation (`withoutBrandScope()`, the sweep runs with no brand in
     * context) and used to take whatever order the heap happened to hand
     * back, which made the events it emits and the locks it takes depend on
     * physical row placement. The variants are then locked in one pass in
     * primary-key order, not in line order: two carts holding the same two
     * variants at opposite positions would otherwise lock them in opposite
     * orders and block each other.
     */
    private function releaseCartLines(Cart $cart): void
    {
        /** @var list<CartLine> $lines */
        $lines = CartLine::withoutBrandScope()
            ->where('cart_id', $cart->getKey())
            ->orderBy('position')
            ->get()
            ->all();

        $variantIds = array_values(array_unique(array_map(
            static fn (CartLine $line): string => $line->ref_id,
            array_filter($lines, static fn (CartLine $line): bool => $line->kind === CartLineKind::Product),
        )));
        sort($variantIds);

        /** @var array<string, ProductVariant> $variants */
        $variants = [];

        if ($variantIds !== []) {
            $locked = ProductVariant::withoutBrandScope()
                ->whereKey($variantIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($locked as $variant) {
                $variants[$variant->getKey()] = $variant;
            }
        }

        foreach ($lines as $line) {
            if ($line->kind === CartLineKind::Product) {
                ($variants[$line->ref_id] ?? null)?->releaseStock($line->quantity);

                continue;
            }

            if ($line->isRemoved()) {
                event(new CartLineRemoved(
                    cartId: $cart->getKey(),
                    brandId: $cart->brand_id,
                    kind: $line->kind->value,
                    refId: $line->ref_id,
                    requestKey: $line->request_key,
                    removedAt: ($line->removed_at ?? now())->toIso8601String(),
                ));

                continue;
            }

            event(new CartLineExpired(
                cartId: $cart->getKey(),
                brandId: $cart->brand_id,
                kind: $line->kind->value,
                refId: $line->ref_id,
                requestKey: $line->request_key,
                expiredAt: now()->toIso8601String(),
            ));
        }
    }
}
