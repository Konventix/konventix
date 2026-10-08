<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Concerns;

use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use RuntimeException;

/**
 * The two `SettlementAdapter` methods both deferred adapters share
 * (ADR-0071 point 2, spec §4.3): marking paid is the settle path every
 * webhook uses, applied to the order's pending row of this provider, and a
 * refund is the organizer's own transfer back — nothing to instruct, no
 * provider reference (#247), exactly as for `manual`.
 *
 * `markOrderPaid()` settles the pending row `StartDeferredSettlement` wrote,
 * so the amount is the order's gross **at the moment the payer chose**, not
 * one the caller computes now. `$amountPaid`/`$currency` are therefore a
 * check, not an input: a booking that names another amount is refused
 * rather than settled as if it matched. The settlement method is the
 * row's provider, which is this adapter's by construction. The console's booking today is
 * `BookManualPayment`, which hands the row to `RecordPaymentSuccess`
 * directly (final review C1/M5, #357); #359's `BookPayment` takes over.
 */
trait SettlesDeferredPaymentByBooking
{
    abstract protected function deferredProvider(): string;

    public function markOrderPaid(
        string $accountId,
        Order $order,
        string $amountPaid,
        string $currency,
        string $settlementMethod,
    ): Order {
        $payment = $order->pendingDeferredPayment();

        if ($payment === null || $payment->provider !== $this->deferredProvider()) {
            return $order;
        }

        $awaited = (string) $payment->amount;
        $matches = is_numeric($amountPaid) && is_numeric($awaited)
            && bccomp($amountPaid, $awaited, 2) === 0
            && $currency === $payment->currency;

        if (! $matches) {
            throw new RuntimeException(sprintf(
                'Order [%s] awaits %s %s by %s; a booking of %s %s cannot settle it.',
                $order->id,
                $payment->amount,
                $payment->currency,
                $payment->provider,
                $amountPaid,
                $currency,
            ));
        }

        // The caller's actor: the console user booking when an Action is
        // running (`ActorContext`), the named system actor when nothing is
        // (a test, a future job).
        $actor = app(ActorContext::class)->current() ?? Actor::system('commerce:deferred-booking');

        app(ActionDispatcher::class)->as($actor)->dispatch(RecordPaymentSuccess::class, $payment);

        return $order->refresh();
    }

    public function refund(
        string $accountId,
        Order $order,
        string $amount,
        string $currency,
    ): ?string {
        return null;
    }
}
