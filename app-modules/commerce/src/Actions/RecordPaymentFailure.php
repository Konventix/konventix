<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\PaymentAttemptAbandoned;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The webhook-side failure transition (ADR-0039), shared by every PSP
 * adapter. The order stays pending — a failed attempt settles nothing and
 * a new checkout may follow. A payment that already succeeded is never
 * demoted: providers do not guarantee notification order, and a stale
 * failure arriving after the success would otherwise un-pay real money.
 *
 * Reads escape BrandScope explicitly (ADR-0010): this runs on the
 * stateless api surface, where no brand is resolved from the host.
 *
 * **An abandoned attempt is not a failure (D-CHK-02, #649).** The reason
 * code decides which of two events the transition raises, never both:
 *
 * - one of `ABANDON_REASONS` — the payer left the hosted page, the session
 *   ran out, or a newer attempt replaced it — writes `expired` and raises
 *   `PaymentAttemptAbandoned`, which mails nobody and pages nobody;
 * - anything else is a real failure (`async_payment_failed`, Mollie
 *   `failed`) and raises `PaymentFailed` exactly as before, which tells the
 *   payer (at most once per order, D-CHK-03) and the operators — unless the
 *   order already ended as an abandoned checkout, whose late attempts all
 *   count as part of that abandonment.
 *
 * The webhook controllers pass the provider's reason through unchanged and
 * `commerce:reconcile-payments` passes the same codes for the same states,
 * so a lost notification caught up on later lands on the same side.
 */
final class RecordPaymentFailure implements AuthorizesRows, AuthorizingAction
{
    /**
     * A newer hosted attempt for the same order replaced this one
     * (`Settlement\SupersededAttempts`).
     */
    public const string REASON_SUPERSEDED = 'superseded';

    /**
     * The reason codes that mean "the payer did not pay", not "the payment
     * failed" (D-CHK-01, D-CHK-02): Stripe's `checkout_expired`
     * (`checkout.session.expired`), Mollie's `expired` and `canceled`,
     * Unzer's `canceled`, and `superseded`. Contract with
     * `Orders\AbandonedCheckouts`, which reads the same list off stored
     * rows, and with `PaymentAttemptAbandoned`'s consumers.
     *
     * @var list<string>
     */
    public const array ABANDON_REASONS = ['checkout_expired', 'expired', 'canceled', self::REASON_SUPERSEDED];

    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(Payment $payment, string $reasonCode, bool $expired = false): Payment
    {
        return DB::transaction(function () use ($payment, $reasonCode, $expired): Payment {
            $locked = Payment::withoutBrandScope()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== PaymentStatus::Pending) {
                return $locked;
            }

            $abandonReason = self::isAbandonReason($reasonCode);

            // An attempt that ends after its order already ended as an
            // abandoned checkout belongs to that abandonment, whatever the
            // provider says (a Stripe session that vanished, #286): nobody
            // can pay that order any more, and a "payment failed" mail
            // would send its payer to a dead order.
            $abandoned = $abandonReason || $this->orderWasAbandoned($locked);

            $locked->forceFill([
                'status' => $expired || $abandonReason ? PaymentStatus::Expired : PaymentStatus::Failed,
                'failure_reason' => $reasonCode,
                'failed_at' => now(),
            ])->save();

            $this->stampFirstFailedAttempt($locked);

            if ($abandoned) {
                AfterCommit::dispatch(self::abandonedEvent($locked, $reasonCode));

                return $locked->refresh();
            }

            event(new PaymentFailed(
                paymentId: $locked->id,
                orderId: $locked->order_id,
                brandId: $locked->brand_id,
                settlementMethod: $locked->provider,
                reasonCode: $reasonCode,
                failedAt: $locked->failed_at->toIso8601String(),
                settlementAccountId: $locked->settlement_account_id,
            ));

            return $locked->refresh();
        });
    }

    private function orderWasAbandoned(Payment $payment): bool
    {
        return Order::withoutBrandScope()
            ->whereKey($payment->order_id)
            ->where('status', OrderStatus::Abandoned)
            ->exists();
    }

    public static function isAbandonReason(string $reasonCode): bool
    {
        return in_array($reasonCode, self::ABANDON_REASONS, true);
    }

    /**
     * `PaymentAttemptAbandoned` for a row that has just been closed for an
     * abandon reason — shared with `Settlement\SupersededAttempts`, so the
     * two producers fill the contract the same way.
     */
    public static function abandonedEvent(Payment $payment, string $reasonCode): PaymentAttemptAbandoned
    {
        $payerUserId = Order::withoutBrandScope()->whereKey($payment->order_id)->value('payer_user_id');

        return new PaymentAttemptAbandoned(
            paymentId: $payment->id,
            orderId: $payment->order_id,
            brandId: $payment->brand_id,
            provider: $payment->provider,
            reasonCode: $reasonCode,
            payerUserId: is_string($payerUserId) ? $payerUserId : null,
            abandonedAt: ($payment->failed_at ?? now())->toIso8601String(),
            amount: (string) $payment->amount,
            currency: $payment->currency,
            settlementAccountId: $payment->settlement_account_id,
        );
    }

    /**
     * The moment the release valves of #231 count from (operator decision
     * D-0.8.2-4, #249). Before the column they counted from the end of the
     * order's payment window, which for a direct registration order is its
     * `created_at` plus an hour — so an order placed weeks ago whose payer
     * only starts failing today reached both expiry sweeps with the valve
     * already expired, and the first answer a provider could not give
     * cancelled it with no grace at all.
     *
     * Stamped **once** and never moved: the decision names the *first*
     * failed attempt, so a payer who retries five times does not push the
     * valve out five times. `whereNull` in the statement rather than a read
     * and a write makes that idempotent in the database rather than in this
     * method — two failures committing at the same moment cannot both win.
     *
     * `withoutBrandScope()` (ADR-0010): this runs on the stateless api
     * surface and from console sweeps, where no brand is resolved from a
     * host.
     */
    private function stampFirstFailedAttempt(Payment $payment): void
    {
        Order::withoutBrandScope()
            ->whereKey($payment->order_id)
            ->whereNull('first_failed_attempt_at')
            ->update(['first_failed_attempt_at' => $payment->failed_at]);
    }
}
