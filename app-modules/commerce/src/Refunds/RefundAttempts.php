<?php

declare(strict_types=1);

namespace Konventix\Commerce\Refunds;

use Illuminate\Database\UniqueConstraintViolationException;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\RefundAttempt;

/**
 * The guard for a reduction's refund that no token ledger covers (#749).
 *
 * A reduction from the console has no ledger, so after an unclear outcome
 * nothing stopped someone replaying the event by hand, which asks the provider
 * again. `begin()` records the attempt before the provider is asked and refuses
 * a second one while the first is unresolved; `refused()` takes the row away
 * when the provider definitely said no; `finished()` when the money is
 * recorded (the credit note then stops any replay). A person settles what is
 * left through `ResolveRefundAttempt`.
 *
 * Off unless `commerce.refunds.guard_unkeyed_reductions` is on: then
 * `begin()` does nothing and the rest follow.
 */
final class RefundAttempts
{
    public static function enabled(): bool
    {
        return (bool) config('commerce.refunds.guard_unkeyed_reductions', false);
    }

    /**
     * @throws RefundOutcomeUnclearException when the same attempt is already unresolved
     */
    public function begin(Order $order, string $key): ?RefundAttempt
    {
        if (! self::enabled()) {
            return null;
        }

        try {
            return RefundAttempt::withoutBrandScope()->getConnection()->transaction(function () use ($order, $key): RefundAttempt {
                $existing = RefundAttempt::withoutBrandScope()
                    ->where('brand_id', $order->brand_id)
                    ->where('attempt_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    throw RefundOutcomeUnclearException::heldForReview();
                }

                $attempt = new RefundAttempt(['order_id' => $order->getKey(), 'attempt_key' => $key, 'status' => RefundAttempt::ASKED]);
                $attempt->forceFill(['brand_id' => $order->brand_id])->save();

                return $attempt;
            });
        } catch (UniqueConstraintViolationException) {
            // Two workers at once: the other one got there first.
            throw RefundOutcomeUnclearException::heldForReview();
        }
    }

    /** The provider definitely refused, or was never asked: nothing moved, a retry may ask. */
    public function refused(?RefundAttempt $attempt): void
    {
        $attempt?->delete();
    }

    /** The money is recorded; the credit note is the replay guard from here. */
    public function finished(?RefundAttempt $attempt): void
    {
        $attempt?->delete();
    }
}
