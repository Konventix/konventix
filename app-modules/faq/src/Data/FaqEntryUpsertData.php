<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The token API's question upsert, keyed by the importer's `reference`. The
 * answer may embed `![alt](image:<name>)` placeholders for entries of `images`.
 */
final class FaqEntryUpsertData extends Data
{
    /**
     * @param  list<FaqImageData>  $images
     */
    public function __construct(
        #[Required, StringType, Max(120)]
        public readonly string $reference,
        #[Required, StringType, Max(120)]
        public readonly string $categoryReference,
        #[Required, StringType, Max(300)]
        public readonly string $question,
        #[Required, StringType, Max(20000)]
        public readonly string $answer,
        #[Nullable, StringType, Max(140), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly ?string $slug = null,
        #[In('public', 'members')]
        public readonly string $visibility = 'public',
        #[IntegerType, Min(0)]
        public readonly int $position = 0,
        #[BooleanType]
        public readonly bool $published = false,
        #[DataCollectionOf(FaqImageData::class), Max(20)]
        public readonly array $images = [],
    ) {}
}
