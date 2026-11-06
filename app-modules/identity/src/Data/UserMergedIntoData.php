<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The surviving account a merged account points to.
 */
#[TypeScript]
final class UserMergedIntoData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $email,
    ) {}
}
