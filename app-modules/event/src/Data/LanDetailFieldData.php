<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One bitset question of the LAN details card (D-PUB-01, #757): the form
 * property it fills, its label and the flags to choose from.
 */
#[TypeScript]
final class LanDetailFieldData extends Data
{
    /** @param list<LanDetailOptionData> $options */
    public function __construct(
        /** The `LanDetailsData` property this question fills. */
        public readonly string $property,
        public readonly string $label,
        #[DataCollectionOf(LanDetailOptionData::class)]
        public readonly array $options,
    ) {}
}
