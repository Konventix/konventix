<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One order a bulk cancel tried: cancelled, or skipped with the reason (#359). */
#[TypeScript]
final class BulkCancelItemData extends Data
{
    public function __construct(
        public readonly string $orderId,
        public readonly string $reference,
        public readonly bool $cancelled,
        public readonly ?string $reason,
    ) {}
}
