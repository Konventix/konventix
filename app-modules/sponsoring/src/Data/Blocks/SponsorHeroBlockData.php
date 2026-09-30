<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data\Blocks;

use Konventix\Sponsoring\Rules\SponsorOfCurrentBrand;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the "Sponsor Hero" block (event sponsors design
 * D-SPO-07): one sponsor, an optional headline (the sponsor's name when
 * empty) and an optional Markdown text (the sponsor's description when
 * empty). `sponsorId`'s rules are all written in `rules()` — laravel-data
 * infers none for a key `rules()` names.
 */
#[TypeScript]
final class SponsorHeroBlockData extends Data
{
    public function __construct(
        public readonly string $sponsorId = '',
        #[Nullable, StringType, Max(160)]
        public readonly ?string $headline = null,
        #[Nullable, StringType, Max(2000)]
        public readonly ?string $text = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'sponsorId' => ['required', 'string', 'ulid', new SponsorOfCurrentBrand],
        ];
    }
}
