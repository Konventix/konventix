<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Who is on call right now, whether an exception row decides that, and the
 * instant it was read on the roster's clock.
 */
#[TypeScript]
final class OnCallStatusData extends Data
{
    /**
     * @param  list<ChainMemberData>  $members
     */
    public function __construct(
        public readonly array $members,
        public readonly bool $overridden,
        public readonly string $asOf,
    ) {}
}
