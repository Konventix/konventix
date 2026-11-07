<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data\Imports;

use Spatie\LaravelData\Data;

/** One payment of an {@see ImportedOrderData}. */
final class ImportedOrderPaymentData extends Data
{
    public function __construct(
        public readonly string $provider,
        public readonly string $status,
        public readonly string $amount,
        public readonly ?string $transactionId,
    ) {}
}
