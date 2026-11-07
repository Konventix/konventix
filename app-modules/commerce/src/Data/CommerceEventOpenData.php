<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Orders of an event still owed by a deferred provider (transfer, on site), per provider and currency. */
#[TypeScript]
final class CommerceEventOpenData extends Data
{
    public function __construct(
        public readonly string $provider,
        public readonly string $providerLabel,
        public readonly string $currency,
        public readonly int $count,
        public readonly string $gross,
    ) {}
}
