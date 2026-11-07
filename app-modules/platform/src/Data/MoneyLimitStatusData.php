<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the limit says about one movement: the answer of a dry run, and the
 * numbers of a refusal. `remainingCents` is what was left of the limit before
 * this movement (limit minus used). `limited` is false for a person and the system, which
 * no limit applies to; the other figures are then null.
 */
#[TypeScript]
final class MoneyLimitStatusData extends Data
{
    public function __construct(
        public readonly bool $limited,
        public readonly bool $allowed,
        #[LiteralTypeScriptType('number | null')]
        public readonly ?int $limitCents,
        #[LiteralTypeScriptType('number | null')]
        public readonly ?int $usedCents,
        public readonly int $requestedCents,
        #[LiteralTypeScriptType('number | null')]
        public readonly ?int $remainingCents,
        public readonly int $windowHours,
    ) {}

    public static function unlimited(int $requestedCents): self
    {
        return new self(false, true, null, null, $requestedCents, null, 0);
    }
}
