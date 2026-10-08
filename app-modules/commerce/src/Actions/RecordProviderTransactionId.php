<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Payment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Stamps the money identifier a provider names for a payment: Stripe's
 * payment intent, Unzer's payment id. A refund or a dispute can only be
 * correlated and answered through it, so the webhooks and the
 * reconciliation sweep record it *before* the success transition runs —
 * even while a delayed-notification payment is still unpaid (Stripe).
 *
 * System-only: the value is a provider's claim, learned from a verified
 * notification or a fetch-back, never something a person types. It writes
 * through the caller's instance exactly as the inline `forceFill()->save()`
 * it replaces did (the callers go on to hand the same instance to
 * `RecordPaymentSuccess`).
 */
final class RecordProviderTransactionId implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(Payment $payment, string $transactionId): Payment
    {
        $payment->forceFill(['provider_transaction_id' => $transactionId])->save();

        return $payment;
    }
}
