<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The body of an internal note or a reply to the reporter (#683). Which of
 * the two is decided by the endpoint, not by a field, so a note can never turn
 * into a mail by a mistyped value.
 */
final class SupportApiMessageInput extends Data
{
    public function __construct(
        #[Required, StringType, Min(1), Max(4000)]
        public readonly string $body,
    ) {}
}
