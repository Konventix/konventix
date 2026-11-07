<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A card a module adds to the brand edit page without a feature behind it
 * (#434): the Vue component and its props.
 */
#[TypeScript]
final class BrandSettingsCardData extends Data
{
    /**
     * @param  array<string, mixed>  $props
     */
    public function __construct(
        public readonly string $component,
        public readonly array $props,
    ) {}

    /**
     * @param  list<array{component: string, props: array<string, mixed>}>  $cards  `BrandSettingsCardRegistry::for()`
     * @return list<array<string, mixed>>
     */
    public static function ofCards(array $cards): array
    {
        $rows = [];

        foreach ($cards as $card) {
            $rows[] = (new self($card['component'], $card['props']))->toArray();
        }

        return $rows;
    }
}
