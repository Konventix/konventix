<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Paid orders of an event in one currency, and what went back (refund credit notes). */
#[TypeScript]
final class CommerceEventPaidData extends Data
{
    public function __construct(
        public readonly string $currency,
        public readonly string $gross,
        public readonly int $count,
        public readonly string $refunded,
    ) {}
}
