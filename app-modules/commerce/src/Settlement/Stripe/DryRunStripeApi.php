<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Stripe;

use Konventix\Platform\DryRun\DryRunBlocked;

/**
 * Bound in place of `SdkStripeApi` while a request runs dry (#735): every
 * call to Stripe, reads included, is refused, so a refund or a checkout
 * session can never be created by a dry run, whichever Action asks.
 */
final class DryRunStripeApi implements StripeApi
{
    public function createCheckoutSession(array $params): never
    {
        throw new DryRunBlocked('Stripe');
    }

    public function createRefund(array $params): never
    {
        throw new DryRunBlocked('Stripe');
    }

    public function fetchPaymentIntentReversals(string $paymentIntentId): never
    {
        throw new DryRunBlocked('Stripe');
    }

    public function fetchCheckoutSession(string $sessionId): never
    {
        throw new DryRunBlocked('Stripe');
    }

    public function expireCheckoutSession(string $sessionId): never
    {
        throw new DryRunBlocked('Stripe');
    }
}
