<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Mollie;

use Konventix\Platform\DryRun\DryRunBlocked;

/** Bound in place of `SdkMollieApi` while a request runs dry (#735); see `DryRunStripeApi`. */
final class DryRunMollieApi implements MollieApi
{
    public function createPayment(array $params, string $apiKey): never
    {
        throw new DryRunBlocked('Mollie');
    }

    public function fetchPayment(string $paymentId, string $apiKey): never
    {
        throw new DryRunBlocked('Mollie');
    }

    public function refundPayment(string $paymentId, array $params, string $apiKey): never
    {
        throw new DryRunBlocked('Mollie');
    }
}
