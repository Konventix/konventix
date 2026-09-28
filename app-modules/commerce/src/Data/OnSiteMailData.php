<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The payload of `commerce.order-confirmation-on-site` (spec §5.2): the
 * amount, the reference to give at the desk, and the brand's own optional
 * note. No ticket and no invoice exist yet, so the template names neither.
 */
#[TypeScript]
final class OnSiteMailData extends Data
{
    public function __construct(
        public readonly string $orderNumberShort,
        public readonly ?string $recipientName,
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $reference,
        public readonly ?string $instructions,
        public readonly string $orderUrl,
        public readonly string $ordersUrl,
    ) {}
}
