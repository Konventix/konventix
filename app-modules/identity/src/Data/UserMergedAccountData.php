<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\User;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An account merged into the one on screen. `mergedAt` is the best available
 * marker: merging is the last write a closed account's row gets under
 * ordinary operation.
 */
#[TypeScript]
final class UserMergedAccountData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly ?string $mergedAt,
    ) {}

    public static function ofModel(User $merged): self
    {
        return new self((string) $merged->getKey(), $merged->email, $merged->updated_at?->toIso8601String());
    }
}
