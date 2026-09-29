<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A phase band at the start of a board row (board design §5.3). `kind`: signup_open, signup_closed, check_in. */
#[TypeScript]
final class BoardPhaseData extends Data
{
    public function __construct(
        public readonly string $kind,
        public readonly string $startsAt,
        public readonly string $endsAt,
    ) {}
}
