<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Orders of an event whose payment was reversed and that wait for a person again. */
#[TypeScript]
final class CommerceEventReversedData extends Data
{
    public function __construct(
        public readonly string $currency,
        public readonly int $count,
        public readonly string $gross,
    ) {}
}
