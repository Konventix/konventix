<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One brand's money in one currency on the revenue card (step-5 §6): decimal strings for `formatMoney`. */
#[TypeScript]
final class RevenueBrandData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $paid,
        public readonly string $refunded,
        public readonly string $open,
    ) {}
}
