<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\PolicyBinding;
use Spatie\LaravelData\Data;

/** Where a policy applies, as the token API answers it (#740). */
final class CompliancePolicyBindingData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $targetKey,
        public readonly ?string $brand,
    ) {}

    public static function ofModel(PolicyBinding $binding, ?string $brandSlug): self
    {
        return new self(
            id: (string) $binding->getKey(),
            kind: $binding->kind->value,
            targetKey: $binding->target_key,
            brand: $brandSlug,
        );
    }
}
