<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\CancelsAnUnpaidOrder;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The operator gives up an unpaid, person-settled order (#442): a bank
 * transfer or a door payment nobody is going to make. Until now such an order
 * held its coupon use `reserved` for ever — releasing the use by hand is
 * refused while the order can still be paid, and nothing else ended the order.
 *
 * **Only a pending order with an open person-settled payment** (transfer,
 * on-site, manual booking — ADR-0081) can be cancelled this way. A paid order
 * is refused (it is refunded, not cancelled), and so is a pending order
 * waiting on a hosted checkout: that one lapses by itself with its payment
 * window (`ExpireCarts`, `ExpireRegistrationOrders`), and the provider has
 * to be asked before it may be cancelled (#231).
 *
 * The outcome is that of a lapsed payment window, with a person's name on it:
 * the order is cancelled, a cancellation credit note is issued where a
 * Rechnung exists, the pending person-settled payment rows expire, a
 * checked-out cart's product lines give their stock back (nothing was
 * shipped) and the cart is marked `Expired`. `OrderCancelled` and, for a cart
 * order, one `OrderLineCancelled` per registration line follow once the
 * transaction has committed, reason `cancelled_unpaid`. Registration treats
 * that reason like a lapsed payment window: a confirmed registration with a
 * pending payment stays and lapses its payable (it can be paid again via
 * "Pay now"), a not-yet-confirmed one is cancelled, and a confirmed paid one
 * is left alone. `ReleaseCouponRedemptionsOnOrderCancelled` releases the
 * reserved uses.
 *
 * The cart is locked before the order, as checkout takes them (#233).
 *
 * **Not `MovesMoney` (#744, operator decision 2026-11-06).** Only an order with
 * no succeeded payment and no hosted checkout reaches the cancellation, no
 * provider is called and nothing is refunded; the cancellation credit note
 * voids the unpaid Rechnung (a document, `creditNoteForCancelled`), it pays
 * nothing back. It does write off the receivable the order was, which is why it
 * stays under the booking capability.
 */
final class CancelUnpaidOrder implements AuthorizesRows, AuthorizingAction
{
    use CancelsAnUnpaidOrder;
    use ChecksConsoleBrand;

    /** Registration lapses or cancels on this reason; Coupons release on it. */
    public const string REASON_CANCELLED_UNPAID = 'cancelled_unpaid';

    public function __construct(
        private readonly IssueCreditNote $issueCreditNote,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * Whether this order is one an operator may cancel here; the console
     * shows its button on the same answer the Action enforces.
     */
    public static function isCancellable(Order $order): bool
    {
        return ! $order->isLegacy()
            && $order->status === OrderStatus::Pending
            && $order->pendingPersonSettledPayment() !== null;
    }

    /**
     * @param  (\Closure(Order): bool)|null  $stillEligible  a bulk run's re-check on the locked row: false when
     *                                                       the order no longer belongs to the run
     */
    public function handle(Order $order, ?string $cancelledByUserId = null, ?\Closure $stillEligible = null): Order
    {
        /** @var list<object> $events */
        $events = [];

        $result = DB::transaction(function () use ($order, $cancelledByUserId, $stillEligible, &$events): Order {
            if ($order->settles_type === 'cart') {
                Cart::withoutBrandScope()->whereKey($order->settles_id)->lockForUpdate()->first();
            }

            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $this->guard($locked);

            if ($stillEligible !== null && ! $stillEligible($locked)) {
                throw OrderRefusedException::because(__('The order is no longer overdue or no longer waiting for payment.'));
            }

            $creditNote = $this->creditNoteForCancelled($locked, $this->issueCreditNote);

            $locked->forceFill(['status' => OrderStatus::Cancelled])->save();

            $this->expirePersonSettledPayments($locked);

            if ($locked->settles_type === 'cart') {
                $this->endCheckedOutCart($locked->settles_id);
            }

            $lines = $locked->settles_type === 'cart'
                ? OrderLine::withoutBrandScope()
                    ->where('order_id', $locked->id)
                    ->whereNotNull('settles_kind')
                    ->whereNotNull('settles_ref')
                    ->orderBy('position')
                    ->get()
                : [];

            // Audited (#744): cancelling voids the receivable, releases coupon uses and lapses
            // registrations, and a token can do it. After the commit (`AfterCommit`), so a rolled-back
            // or dry-run cancellation leaves no entry; the entry names the token or the person.
            CommerceActionRecorded::dispatch('commerce.order.cancelled-unpaid', (string) $locked->getKey(), (string) $locked->brand_id, [
                'reason' => self::REASON_CANCELLED_UNPAID,
                'credit_note_issued' => $creditNote !== null,
                'lines' => count($lines),
            ]);

            $events = $this->cancellationEventsFor($locked, self::REASON_CANCELLED_UNPAID, $cancelledByUserId, $creditNote, $lines);

            $order->setRawAttributes($locked->getAttributes());
            $order->syncOriginal();

            return $order;
        });

        foreach ($events as $event) {
            event($event);
        }

        return $result;
    }

    private function guard(Order $order): void
    {
        if ($order->isLegacy()) {
            throw OrderRefusedException::because(__('The order was settled outside this instance (:source); it cannot be cancelled here.', ['source' => (string) $order->legacy_source]));
        }

        if ($order->status !== OrderStatus::Pending) {
            throw OrderRefusedException::because(__('The order is :status; only a pending order can be cancelled as unpaid.', ['status' => $order->status->value]));
        }

        if ($order->pendingPersonSettledPayment() === null) {
            throw OrderRefusedException::because(__('The order is not waiting for a bank transfer or an on-site payment; a hosted checkout lapses by itself.'));
        }
    }

    /**
     * The cart behind the order gives its product stock back and is marked
     * `Expired`, silently: this is the operator's decision, not the payer's
     * clock, and the registration lines stay as the history of the sale.
     * Variants are locked in primary-key order, as `ExpireCarts` does.
     */
    private function endCheckedOutCart(string $cartId): void
    {
        $cart = Cart::withoutGlobalScopes()
            ->whereKey($cartId)
            ->where('status', CartStatus::CheckedOut)
            ->first();

        if ($cart === null) {
            return;
        }

        $quantities = [];

        foreach (CartLine::withoutBrandScope()->where('cart_id', $cartId)->where('kind', CartLineKind::Product)->whereNull('removed_at')->get() as $line) {
            $quantities[$line->ref_id] = ($quantities[$line->ref_id] ?? 0) + $line->quantity;
        }

        if ($quantities !== []) {
            $variants = ProductVariant::withoutBrandScope()
                ->whereKey(array_keys($quantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($variants as $variant) {
                $variant->releaseStock($quantities[$variant->getKey()]);
            }
        }

        $cart->forceFill(['status' => CartStatus::Expired])->save();
    }
}
