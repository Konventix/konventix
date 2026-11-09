<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A run of minutes in which a server did not answer (D-GOP-24). `ongoing`:
 * it was still down at the last sample.
 */
#[TypeScript]
final class ServerOutageData extends Data
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly int $minutes,
        public readonly bool $ongoing,
    ) {}
}
