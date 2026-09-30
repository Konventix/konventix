<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data\Blocks;

use Closure;
use Konventix\Sponsoring\Enums\SponsorLogoSize;
use Konventix\Sponsoring\Rules\SponsorOfCurrentBrand;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the "Sponsors" block (event sponsors design §5): the
 * picked sponsors' ULIDs in display order, an optional heading, a logo size.
 * Platform's delete-guard query finds a sponsor in `sponsorIds`
 * (`BlockReferences`, D-SPO-05).
 */
#[TypeScript]
final class SponsorsBlockData extends Data
{
    /**
     * @param  list<string>  $sponsorIds
     */
    public function __construct(
        #[Present, ArrayType, Max(24)]
        #[LiteralTypeScriptType('string[]')]
        public readonly array $sponsorIds = [],
        #[Nullable, StringType, Max(120)]
        public readonly ?string $heading = null,
        public readonly SponsorLogoSize $logoSize = SponsorLogoSize::Small,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            // Written out in full: a key named here replaces the attribute
            // rules. The closure refuses a JSON object ({"a": id}), which
            // would pass `array` and be stored as one, while the editor and
            // every reader expect a list.
            'sponsorIds' => ['present', 'array', 'max:24', static fn (string $attribute, mixed $value, Closure $fail) => is_array($value) && ! array_is_list($value)
                ? $fail(__('The sponsors must be a list.'))
                : null],
            'sponsorIds.*' => ['required', 'string', 'ulid', 'distinct', new SponsorOfCurrentBrand],
        ];
    }
}
