<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Unzer;

use Konventix\Platform\DryRun\DryRunBlocked;

/** Bound in place of `SdkUnzerApi` while a request runs dry (#735); see `DryRunStripeApi`. */
final class DryRunUnzerApi implements UnzerApi
{
    public function createPaypage(float $amount, string $currency, string $orderId, string $returnUrl, string $privateKey): never
    {
        throw new DryRunBlocked('Unzer');
    }

    public function fetchPayment(string $paymentId, string $privateKey): never
    {
        throw new DryRunBlocked('Unzer');
    }

    public function fetchPaymentByOrderId(string $orderId, string $privateKey): never
    {
        throw new DryRunBlocked('Unzer');
    }

    public function refundPayment(string $paymentId, float $amount, string $privateKey): never
    {
        throw new DryRunBlocked('Unzer');
    }

    public function registerWebhook(string $url, string $privateKey): never
    {
        throw new DryRunBlocked('Unzer');
    }
}
