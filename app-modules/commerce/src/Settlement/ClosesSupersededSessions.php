<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Models\Payment;

/**
 * A hosted adapter whose provider can end a session that is still open
 * (D-CHK-02, #649). `SupersededAttempts` asks it for every attempt a newer
 * one replaced, so the payer cannot pay a session the order has moved on
 * from — whichever provider the newer attempt went to.
 *
 * Only Stripe implements it: Mollie's and Unzer's hosted pages offer no such
 * call, and their superseded attempts are only marked (see
 * `PaymentStatus::Superseded` for what a late success then means).
 */
interface ClosesSupersededSessions
{
    /**
     * May throw — the provider refuses a session that already completed or
     * expired. The caller logs and moves on: the attempt is closed here
     * either way.
     */
    public function closeSupersededSession(Payment $payment): void;
}
