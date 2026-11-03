<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\RecordPaymentFailure;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\AfterCommit;
use Throwable;

/**
 * One order, one current hosted attempt (D-CHK-02, #649). Every press of
 * "pay" opens a fresh PSP session, and each of them used to end on its own a
 * little later as an expiry — order F92AZ4B3 on production had four sessions
 * in nine minutes and paged seventeen people four times for them. Once a
 * newer session exists, the older pending attempts of the same order are
 * marked `superseded` here, which raises `PaymentAttemptAbandoned` (reason
 * `superseded`) for each and nothing else.
 *
 * Called by every hosted adapter's `startCheckout()` **after** its new
 * session was created: a provider that refuses the new session leaves the
 * old one exactly as it was, still payable. Only attempts older than the
 * new one are touched (ULIDs order by creation), so two "pay" clicks racing
 * each other cannot supersede each other and leave the order with none.
 * Rows a person books or waits for — a bank transfer, a door payment, a
 * manual booking (ADR-0081) — are never superseded by a card session: the
 * payer may still transfer.
 *
 * What happens at the provider is the old attempt's adapter's business,
 * asked once the rows are committed and outside any lock (a network call):
 * an adapter that implements `ClosesSupersededSessions` ends the session —
 * Stripe does (`StripeApi::expireCheckoutSession()`), so its later
 * `checkout.session.expired` finds a row that is no longer pending and is
 * silent. Mollie and Unzer offer no such call for a hosted page, so their
 * rows are only marked and stay payable — `PaymentStatus::Superseded`
 * documents what that means for a late success. A provider that refuses is
 * logged, never thrown: the payer is on their way to the new session.
 *
 * Each row is re-read under its lock: a webhook may have settled it while
 * the new session was being created, and a settled payment is never
 * demoted.
 */
final class SupersededAttempts
{
    /**
     * @return list<Payment> the attempts this call superseded, oldest first
     */
    public function supersedeOlderThan(Payment $current): array
    {
        /** @var list<Payment> $superseded */
        $superseded = DB::transaction(function () use ($current): array {
            $candidates = Payment::withoutBrandScope()
                ->where('order_id', $current->order_id)
                ->where('id', '<', $current->id)
                ->where('status', PaymentStatus::Pending)
                ->whereNotIn('provider', [...SettlementAccount::PERSON_SETTLED_PROVIDERS, SettlementAccount::PROVIDER_NONE])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $closed = [];

            foreach ($candidates as $payment) {
                if ($payment->status !== PaymentStatus::Pending) {
                    continue;
                }

                $payment->forceFill([
                    'status' => PaymentStatus::Superseded,
                    'failure_reason' => RecordPaymentFailure::REASON_SUPERSEDED,
                    'failed_at' => now(),
                ])->save();

                AfterCommit::dispatch(RecordPaymentFailure::abandonedEvent($payment, RecordPaymentFailure::REASON_SUPERSEDED));

                $closed[] = $payment;
            }

            return $closed;
        });

        foreach ($superseded as $payment) {
            $this->closeAtProvider($payment);
        }

        return $superseded;
    }

    private function closeAtProvider(Payment $payment): void
    {
        try {
            $adapter = app(SettlementAdapterRegistry::class)->forProvider($payment->provider);

            if ($adapter instanceof ClosesSupersededSessions) {
                $adapter->closeSupersededSession($payment);
            }
        } catch (Throwable $exception) {
            Log::warning('A superseded hosted session could not be ended at the provider; it expires on its own (D-CHK-02).', [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'provider' => $payment->provider,
                'external_id' => $payment->external_id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
