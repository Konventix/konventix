<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\AsksThePspBeforeCancelling;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\HostedPaymentProbe;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The sweep #131 asks for: a *direct* registration order — the legacy shape an
 * `instant` settlement request took before ADR-0080 handed every such
 * settlement to a cart — never expired. `ExpireCarts` sweeps
 * carts and, since ADR-0047 point 4, checked-out carts whose order went
 * unpaid; nothing swept an order that never had a cart at all, so an
 * unpaid `instant` registration held its quota forever.
 *
 * **The window is the carts' own**, read off `Settlement\PaymentWindow`
 * rather than restated, so the sweep and the pay pages cannot drift: #131
 * asks for "the same window as carts", and the question both ask is the same
 * one — how long a payer gets between being sent to the PSP and the seat
 * coming back. That class is also what tells the payer the deadline exists
 * (whole-branch review finding 2).
 *
 * **Only orders on the clock (ADR-0081, #438).** `Order::onTheClock()` is
 * the one rule: a pending order with no open person-settled payment (a
 * pending `bank_transfer`, `on_site` or `manual` row) and no invoice. An
 * `invoice`-settled order is a receivable with payment terms (ADR-0031);
 * the dunning ladder (`RunDunningSweep`) owns it, and cancelling it an hour
 * after it was issued would undo a debt the payer has days to settle. An
 * order waiting for a person — a transfer, a door payment, a legacy order
 * booked by hand — is settled or cancelled by a person, however long it
 * takes. The brand's settlement accounts are deliberately not consulted:
 * they change after the order was placed, and a brand connecting Stripe
 * must not start cancelling orders that were waiting for a booking. Legacy
 * orders that never got a payment row were given a pending `manual` one by
 * the ADR-0081 backfill migration. A direct order with no payment row at
 * all is on the clock (a payer who reached the hosted page and closed the
 * tab before the provider created a session still holds a seat nobody can
 * buy — the case #131 was filed about); the partial index
 * `orders_pending_registration_sweep_index` supports the query.
 *
 * Cancelling emits `OrderCancelled` with reason
 * `payment_window_expired`, the event Registration already consumes
 * (`CancelRegistrationOnOrderUndone`) to release the quota. No
 * `OrderLineCancelled`: that one exists so a *cart* order can say which of
 * its several registrations it undid, and a direct order settles exactly
 * one thing, which `settlesId` names. No credit note either — an invoiced
 * order is never selected here, so there is no document to correct
 * (ADR-0031).
 *
 * **The provider is asked before an order with an open hosted payment is
 * cancelled (#231)**, exactly as in `ExpireCarts`: money at the PSP is
 * booked through `RecordPaymentSuccess` rather than cancelled, and a
 * provider that cannot answer keeps its order until the next run.
 *
 * A late payment against an order this sweep cancelled anyway behaves
 * exactly as it does after the cart sweep (#6): `RecordPaymentSuccess`
 * refuses to settle a cancelled order and records `PaymentUnapplied`
 * (ADR-0057 point 9) so the operator sees the money and decides.
 *
 * The open person-settled payment is re-checked under the lock: the payer
 * may have chosen a transfer or a door payment since the query.
 *
 * **No `abandoned` here (D-CHK-01, #649), deliberately.** The checkout-grace
 * pass of `ExpireCarts` ends an abandoned cart checkout as
 * `OrderStatus::Abandoned` with reason `checkout_abandoned`; this sweep keeps
 * `cancelled` and `payment_window_expired`. Since ADR-0080 every `instant`
 * settlement is a cart line, so the orders this sweep can still reach are
 * the direct orders placed before it — and the one consumer of its event,
 * Registration's `CancelRegistrationOnOrderUndone`, releases the quota only
 * for the reason codes it knows. A new reason would leave such a
 * registration holding its seat for good; the old status costs nothing.
 *
 * One transaction per order so one bad row never blocks the rest, and
 * every read escapes BrandScope explicitly (ADR-0010): this runs from a
 * console command, where no brand is resolved from a host. The status is
 * re-checked under the row lock — a payment may have succeeded between the
 * query and the lock.
 */
final class ExpireRegistrationOrders implements AuthorizesRows, AuthorizingAction
{
    use AsksThePspBeforeCancelling;

    /**
     * The reason code `OrderCancelled` carries. Registration keys its
     * cancellation listeners on the reason, so this string is contract.
     */
    public const string REASON_PAYMENT_WINDOW_EXPIRED = 'payment_window_expired';

    /**
     * The same window a checked-out cart's order gets (#131: "dieselbe
     * Frist wie Warenkoerbe").
     */
    public const int WINDOW_MINUTES = PaymentWindow::MINUTES;

    private const string SETTLES_REGISTRATION = 'registration';

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    /**
     * A sweep over every brand: nobody asks for it by hand, the scheduler
     * does, as `commerce:expire-registration-orders`.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function __construct(
        private readonly HostedPaymentProbe $probe,
        private readonly RecordPaymentSuccess $recordSuccess,
    ) {}

    /**
     * @return int the number of orders cancelled
     */
    public function handle(?string $brandId = null): int
    {
        $cancelled = 0;

        // Opens the run's provider-call budget (#231): a slow PSP must not
        // turn one scheduled command into hundreds of sequential calls.
        $this->startSweepRun();

        $query = Order::withoutBrandScope()
            ->onTheClock()
            ->where('settles_type', self::SETTLES_REGISTRATION)
            ->where('created_at', '<=', now()->subMinutes(self::WINDOW_MINUTES))
            ->orderBy('id');

        if ($brandId !== null && $brandId !== '') {
            $query->where('brand_id', $brandId);
        }

        foreach ($query->cursor() as $order) {
            // #231, the same question `ExpireCarts` asks: a hosted session
            // may have been paid without its webhook ever arriving, and a
            // sweep that cancels without asking cancels a paid order. Asked
            // outside the transaction — a network call must not be made
            // while a row lock is held.
            if (! $this->providerSaysThisOrderMayBeCancelled($order, 'Registration-order sweep')) {
                continue;
            }

            $handled = DB::transaction(function () use ($order): bool {
                $locked = Order::withoutBrandScope()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->first();

                // The payer may have chosen a person-settled provider between
                // the query and this lock.
                if ($locked === null || $locked->status !== OrderStatus::Pending || $locked->pendingPersonSettledPayment() !== null) {
                    return false;
                }

                // No `CancelOrder` Action covers this transition and `Order`
                // has no `cancelled_at` column — set directly, exactly as
                // `ExpireCarts`'s checkout-grace pass does for the cart case.
                $locked->forceFill(['status' => OrderStatus::Cancelled])->save();

                event(new OrderCancelled(
                    orderId: $locked->id,
                    brandId: $locked->brand_id,
                    settlesType: $locked->settles_type,
                    settlesId: $locked->settles_id,
                    // Nobody acted: this is a deadline passing.
                    cancelledByUserId: null,
                    reasonCode: self::REASON_PAYMENT_WINDOW_EXPIRED,
                    creditNoteId: null,
                    cancelledAt: now()->toIso8601String(),
                ));

                return true;
            });

            if ($handled) {
                $cancelled++;

                // The valve's operator notice, once the cancellation is
                // committed and not before (fix round 3, review F-4).
                $this->reportCancellation($order, 'Registration-order sweep');
            }
        }

        return $cancelled;
    }
}
