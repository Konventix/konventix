<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\CancelRegistrationForUndoneOrder;
use Konventix\Registration\Actions\RecordPayableLapsed;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * ADR-0057 point 5, the answer to the SPEC's long-proposed "`OrderCancelled`
 * → decide whether the contractual act is cancelled too" row: yes, when the
 * order no longer stands at all.
 *
 * Two events say that at order level, and both are handled here because the
 * reaction is identical — `CancelRegistrationForUndoneOrder`, which releases
 * the quota and emits `RegistrationCancelled`:
 *
 * - `OrderCancelled` with reason `reversal_unpaid`: the repayment deadline of
 *   ADR-0057 point 4 passed and the `commerce:cancel-unpaid-reversals` sweep
 *   cancelled the order.
 * - `OrderCancelled` with reason `payment_window_expired`: nobody paid the
 *   direct `instant` order inside the carts' own payment window and
 *   `commerce:expire-registration-orders` called it off (#131). Without this
 *   arm the sweep would move an order's status and release nothing — a
 *   registration on a brand with no shop feature held its quota for good.
 *   A *confirmed* registration with a pending payment is not cancelled by
 *   it: it follows the one rule for a lapsed payable (`RecordPayableLapsed`,
 *   ADR-0081), exactly as when its cart line expires. A provisional one
 *   still cancels.
 *   The two reasons stay distinct all the way down to the audit column:
 *   `CancelRegistrationForUndoneOrder` maps each to its own reason code.
 * - `OrderRefunded` with `whole: true`: the whole-order refund of ADR-0037,
 *   whose downstream half was left open there. `amountRefunded` alone cannot
 *   say whether a refund was whole, which is why the event carries the flag;
 *   a partial refund leaves the contractual act standing.
 *
 * `cancelled_unpaid` (#442, an operator gave up a transfer or door-payment
 * order) follows the lapsed-window rule exactly: a confirmed registration with
 * a pending payment lapses its payable, a provisional one is cancelled.
 *
 * Any other reason code is an order-level fact this module has not been told
 * to act on, and is ignored.
 *
 * Only a *direct* registration order reaches here. A cart order's own
 * `OrderCancelled` and `OrderRefunded` cannot say which of its lines to
 * cancel — its `settlesId` is the cart's — so its registration lines arrive
 * as `OrderLineCancelled` and `CancelRegistrationOnOrderLineCancelled`
 * handles them, exactly the partition `OrderPaid`/`OrderLineSettled` already
 * draws. That is true of the refund path only since whole-branch review
 * finding 3: `RecordRefund` used to emit `OrderRefunded` alone, so a cart
 * order's refund sent the money back and released nothing while the same
 * button on a direct order released the seat. The guard on `settlesType`
 * therefore needs no dedicated cart branch.
 *
 * The reversal itself never reaches here — `PaymentReversed` only revives the
 * receivable (`RecordReversalOnPaymentReversed`); the seat is kept until the
 * deadline. Registration never reads a reversal row (ADR-0004).
 *
 * `Konventix\Commerce\Events\OrderCancelled`/`OrderRefunded` are the Commerce
 * classes this listener imports, allowed because events are the public
 * contract between modules (ADR-0004). Registered twice in
 * `RegistrationServiceProvider::registerListeners()`, once per event, both
 * bound to this same method — the shape
 * `CancelPendingRegistrationOnCartLineGone` established.
 *
 * Core module (never gated) — no `ShortCircuitsInactiveModule`, same
 * reasoning as `RecordPaymentOnOrderPaid`.
 *
 * Dispatches as `registration:order-undone` (ADR-0015 step 2 §2.4); the dispatcher is
 * resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class CancelRegistrationOnOrderUndone
{
    private const string SETTLES_REGISTRATION = 'registration';

    /**
     * The order-level reason that means "the reversed payment was never
     * repaid" (ADR-0057 point 4).
     */
    private const string REASON_REVERSAL_UNPAID = 'reversal_unpaid';

    /**
     * The order-level reason that means "nobody paid inside the payment
     * window" (#131) — Commerce's `commerce:expire-registration-orders`
     * sweep, the direct-order counterpart of the cart expiry that already
     * reaches this module as `CartLineExpired`.
     */
    private const string REASON_PAYMENT_WINDOW_EXPIRED = 'payment_window_expired';

    /**
     * The order-level reason that means "an operator gave up the unpaid
     * transfer or door-payment order" (#442). Treated exactly like a lapsed
     * payment window.
     */
    private const string REASON_CANCELLED_UNPAID = 'cancelled_unpaid';

    public function handle(OrderCancelled|OrderRefunded $event): void
    {
        if ($event->settlesType !== self::SETTLES_REGISTRATION) {
            return;
        }

        $reasonCode = $this->registrationReasonCode($event);

        if ($reasonCode === null) {
            return;
        }

        if ($event instanceof OrderCancelled && in_array($event->reasonCode, [self::REASON_PAYMENT_WINDOW_EXPIRED, self::REASON_CANCELLED_UNPAID], true)) {
            $registration = Registration::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->whereKey($event->settlesId)
                ->first();

            if ($registration !== null
                && $registration->status === RegistrationStatus::Confirmed
                && $registration->payment_status === PaymentStatus::Pending) {
                $this->dispatcher()->dispatch(RecordPayableLapsed::class, $registration, $event->reasonCode);

                return;
            }

            // An organiser giving up an unpaid order never voids a confirmed
            // registration that is already paid (e.g. an unpaid amendment
            // order on a paid registration): only a not-yet-confirmed one is
            // cancelled below.
            if ($event->reasonCode === self::REASON_CANCELLED_UNPAID
                && $registration !== null
                && $registration->status === RegistrationStatus::Confirmed) {
                return;
            }
        }

        $this->dispatcher()->dispatch(
            CancelRegistrationForUndoneOrder::class,
            brandId: $event->brandId,
            registrationId: $event->settlesId,
            reasonCode: $reasonCode,
            // Null when the sweep cancelled rather than an operator, and
            // always null for a refund — ADR-0057 point 4's actor-less case.
            cancelledByUserId: $event instanceof OrderCancelled ? $event->cancelledByUserId : null,
        );
    }

    /**
     * The reason code to cancel the registration with, or null when this
     * event does not undo the sale at all.
     *
     * Both arms name their event class rather than leaning on `default`, so
     * neither one silently absorbs a third event class if this union ever
     * grows. There is deliberately no `default` arm: phpstan proves the union
     * exhausted by the two above (it rejects a `default` here as unreachable),
     * and a member added to the union without an arm becomes a build error
     * instead of a silent "ignore".
     */
    private function registrationReasonCode(OrderCancelled|OrderRefunded $event): ?string
    {
        return match (true) {
            $event instanceof OrderCancelled => match ($event->reasonCode) {
                self::REASON_REVERSAL_UNPAID => CancelRegistrationForUndoneOrder::REASON_PAYMENT_REVERSED,
                self::REASON_PAYMENT_WINDOW_EXPIRED => CancelRegistrationForUndoneOrder::REASON_PAYMENT_WINDOW_EXPIRED,
                self::REASON_CANCELLED_UNPAID => CancelRegistrationForUndoneOrder::REASON_CANCELLED_UNPAID,
                default => null,
            },
            $event instanceof OrderRefunded => $event->whole
                ? CancelRegistrationForUndoneOrder::REASON_ORDER_REFUNDED
                : null,
        };
    }

    /** The listener's system actor, resolved at call time (`.ai/rules/listeners.md`). */
    private function dispatcher(): ActionDispatcher
    {
        return app(ActionDispatcher::class)->as(Actor::system('registration:order-undone'));
    }
}
