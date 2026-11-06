<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;

/**
 * "Add an entry" through the token API (#687), the console's two fields: the
 * person, and what a new team is called (a team contest needs it; a solo
 * contest falls back to the person's handle).
 */
final class CompetitionEntrantInput extends Data
{
    public function __construct(
        #[Required, Ulid]
        public readonly string $userId,
        #[Nullable, StringType, Max(80)]
        public readonly ?string $name = null,
    ) {}
}
