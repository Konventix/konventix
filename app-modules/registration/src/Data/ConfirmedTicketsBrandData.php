<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One brand's confirmed tickets in the period (#514, the breakdown). */
#[TypeScript]
final class ConfirmedTicketsBrandData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly int $confirmed,
    ) {}
}
