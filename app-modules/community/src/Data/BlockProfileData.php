<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Konventix\Community\Actions\HideProfile;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the console sends to block a profile directly (#737): the handle and
 * the reason the owner is shown. Both required; the reason is capped at the
 * column's length.
 */
#[TypeScript]
final class BlockProfileData extends Data
{
    public function __construct(
        #[Required, StringType, Max(64)]
        public readonly string $username,
        #[Required, StringType, Max(HideProfile::MAX_REASON_LENGTH)]
        public readonly string $reason,
    ) {}
}
