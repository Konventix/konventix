<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * One image of the token API's entry upsert: the name the answer's
 * `![alt](image:<name>)` placeholder refers to, and the file itself.
 */
final class FaqImageData extends Data
{
    public function __construct(
        #[Required, StringType, Regex('/^[A-Za-z0-9._-]{1,100}$/')]
        public readonly string $name,
        #[Required, StringType]
        public readonly string $contentBase64,
        #[Nullable, StringType, Max(255)]
        public readonly ?string $alt = null,
    ) {}
}
