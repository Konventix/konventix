<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The token API's category upsert, keyed by the importer's `reference`.
 */
final class FaqCategoryUpsertData extends Data
{
    public function __construct(
        #[Required, StringType, Max(120)]
        public readonly string $reference,
        #[Required, StringType, Max(120)]
        public readonly string $title,
        #[Nullable, StringType, Max(140), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly ?string $slug = null,
        #[Nullable, StringType, Max(500)]
        public readonly ?string $description = null,
        #[IntegerType, Min(0)]
        public readonly int $position = 0,
        #[BooleanType]
        public readonly bool $published = false,
    ) {}
}
