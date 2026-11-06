<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Data;

/**
 * The body of `:release` and `:abandon` (#751). `confirmed` must be true while
 * the match is live: its server goes back only on a desk confirmation (the
 * reclaim rule, spec §4.5), as in the console.
 */
final class SessionConfirmData extends Data
{
    public function __construct(
        #[BooleanType]
        public readonly bool $confirmed = false,
    ) {}
}
