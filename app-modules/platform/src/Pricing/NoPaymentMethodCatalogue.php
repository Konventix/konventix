<?php

declare(strict_types=1);

namespace Konventix\Platform\Pricing;

use Konventix\Platform\Data\PaymentMethodOptionData;

/**
 * The default binding (ADR-0091 point 5): the keys, labelled by themselves,
 * none of them connected. Fails soft, like `NoEndPrices` — the type editor
 * still lets an organiser pick methods, and a brand that has connected none
 * is exactly what this describes.
 */
final class NoPaymentMethodCatalogue implements PaymentMethodCatalogue
{
    /**
     * @return list<PaymentMethodOptionData>
     */
    public function forBrand(string $brandId): array
    {
        return array_map(
            static fn (string $key): PaymentMethodOptionData => new PaymentMethodOptionData(key: $key, label: $key, connected: false),
            PaymentMethodKeys::ALL,
        );
    }
}
