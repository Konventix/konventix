<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the prize form (D-CSP-02). The rules live on
 * `CompetitionPrizesInput`, which validates the whole list.
 */
#[TypeScript]
final class CompetitionPrizeInput extends Data
{
    public function __construct(
        public readonly string $placement,
        public readonly string $prize,
        public readonly ?string $description = null,
        public readonly ?string $imageMediaId = null,
        public readonly ?string $sponsorId = null,
    ) {}
}
